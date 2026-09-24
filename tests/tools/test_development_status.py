"""Regression checks for workspace classification using disposable Git repositories."""

import importlib.util
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

SCRIPT = Path(__file__).resolve().parents[2] / 'bin/development-status.py'
spec = importlib.util.spec_from_file_location('development_status', SCRIPT)
status = importlib.util.module_from_spec(spec)
spec.loader.exec_module(status)


class WorkspaceStatusTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        base = Path(self.tmp.name)
        self.remote = base / 'remote.git'
        self.repo = base / 'repo with spaces'
        self.env = dict(os.environ, GIT_CONFIG_GLOBAL=os.devnull, GIT_CONFIG_NOSYSTEM='1',
                        GIT_AUTHOR_NAME='Test', GIT_AUTHOR_EMAIL='test@example.invalid',
                        GIT_COMMITTER_NAME='Test', GIT_COMMITTER_EMAIL='test@example.invalid')
        self.call('init', '--bare', '--initial-branch=main', str(self.remote), cwd=base)
        self.call('clone', str(self.remote), str(self.repo), cwd=base)
        (self.repo / '.codex').mkdir()
        (self.repo / 'AGENTS.md').write_text('Project guidance\n')
        (self.repo / '.codex/config.toml').write_text('model = "test"\n')
        (self.repo / 'bin').mkdir()
        shutil.copy2(SCRIPT, self.repo / 'bin/development-status.py')
        (self.repo / 'source.txt').write_text('one\n')
        self.commit()
        self.call('push', '-u', 'origin', 'main')

    def call(self, *args, cwd=None):
        return subprocess.check_output(['git', '-C', str(cwd or self.repo), *args], env=self.env, stderr=subprocess.DEVNULL)

    def commit(self):
        self.call('add', '.')
        self.call('commit', '-m', 'fixture')

    def run_status(self, *args, event=None):
        return subprocess.run([sys.executable, str(SCRIPT), '--cwd', str(self.repo), *args],
                              input=json.dumps(event) if event is not None else None,
                              text=True, capture_output=True, env=self.env, timeout=20)

    def run_project_hook(self, cwd, event, env=None, command=None):
        definition = json.loads((SCRIPT.parents[1] / '.codex/hooks.json').read_text())
        command = command or definition['hooks']['SessionStart'][0]['hooks'][0]['command']
        hook_env = dict(self.env)
        if env:
            hook_env.update(env)
        return subprocess.run(['/bin/sh', '-c', command], cwd=cwd,
                              input=json.dumps(event), text=True, capture_output=True,
                              env=hook_env, timeout=20)

    def test_new_clean_current_baseline_and_no_mutation(self):
        before = (self.call('status', '--porcelain=v1', '-z'), self.call('show-ref'))
        result = self.run_status('--mode', 'new')
        self.assertEqual(result.returncode, 0, result.stdout)
        self.assertTrue(json.loads(result.stdout)['ready_for_new_baseline'])
        self.assertEqual(before, (self.call('status', '--porcelain=v1', '-z'), self.call('show-ref')))

    def test_clean_stale_is_not_new_baseline(self):
        previous = self.call('rev-parse', 'HEAD').decode().strip()
        (self.repo / 'source.txt').write_text('two\n')
        self.commit()
        self.call('push')
        self.call('checkout', '--detach', previous)
        result = self.run_status('--mode', 'new')
        self.assertEqual(result.returncode, 2)
        self.assertEqual(json.loads(result.stdout)['behind'], 1)

    def test_new_dirty_blocked_but_resume_preserves_changes(self):
        (self.repo / 'source.txt').write_text('ongoing work\n')
        self.assertEqual(self.run_status('--mode', 'new').returncode, 2)
        result = self.run_status('--mode', 'resume', '--fresh')
        self.assertEqual(result.returncode, 0)
        self.assertIn('local_changes_require_ownership', json.loads(result.stdout)['observations'])
        self.assertEqual((self.repo / 'source.txt').read_text(), 'ongoing work\n')

    def test_missing_guidance_is_detected(self):
        (self.repo / 'AGENTS.md').unlink()
        self.commit()
        self.call('push')
        result = self.run_status('--mode', 'new')
        self.assertEqual(result.returncode, 2)
        self.assertEqual(json.loads(result.stdout)['missing_guidance'], ['AGENTS.md'])

    def test_remote_failure_never_ready(self):
        self.call('remote', 'set-url', 'origin', str(self.repo / 'absent.git'))
        result = self.run_status('--mode', 'new')
        self.assertEqual(result.returncode, 2)
        self.assertIn('remote_unavailable', json.loads(result.stdout)['observations'])

    def test_missing_remote_object_never_ready(self):
        other = Path(self.tmp.name) / 'other'
        self.call('clone', str(self.remote), str(other), cwd=Path(self.tmp.name))
        (other / 'new.txt').write_text('new remote commit\n')
        self.call('add', '.', cwd=other)
        self.call('commit', '-m', 'remote fixture', cwd=other)
        self.call('push', cwd=other)
        result = self.run_status('--mode', 'new')
        self.assertEqual(result.returncode, 2)
        self.assertIn('remote_commit_not_available_locally', json.loads(result.stdout)['observations'])

    def test_ahead_only_is_existing_work_not_new_baseline(self):
        (self.repo / 'new.txt').write_text('work\n')
        self.commit()
        result = self.run_status('--mode', 'new')
        self.assertEqual(result.returncode, 2)
        self.assertEqual(json.loads(result.stdout)['ahead'], 1)

    def test_shallow_history_does_not_certify_new_baseline(self):
        shallow = Path(self.tmp.name) / 'shallow'
        self.call('clone', '--depth', '1', self.remote.as_uri(), str(shallow), cwd=Path(self.tmp.name))
        result = self.run_status('--cwd', str(shallow), '--mode', 'new')
        self.assertEqual(result.returncode, 2)
        self.assertIn('shallow_history_requires_review', json.loads(result.stdout)['observations'])

    def test_scope_is_canonical_and_checked_before_network(self):
        common = self.repo / '.git'
        alias = Path(self.tmp.name) / 'alias'
        alias.symlink_to(common, target_is_directory=True)
        with patch.object(status, 'git', wraps=status.git) as calls:
            self.assertIsNone(status.inspect(self.repo, fresh=True, only_common_dir=Path(self.tmp.name) / 'unrelated'))
            self.assertFalse(any('ls-remote' in c.args for c in calls.call_args_list))
        self.assertIsNotNone(status.inspect(self.repo, only_common_dir=alias))

    def test_inherited_git_overrides_cannot_change_scope(self):
        outside = Path(self.tmp.name) / 'outside'
        outside.mkdir()
        with patch.dict(os.environ, {'GIT_DIR': str(self.repo / '.git'),
                                     'GIT_WORK_TREE': str(self.repo),
                                     'GIT_INDEX_FILE': str(self.repo / '.git/index')}):
            self.assertIsNone(status.inspect(outside, only_common_dir=self.repo / '.git'))

    def test_partial_clone_inspection_never_fetches_missing_blob(self):
        self.call('config', 'uploadpack.allowFilter', 'true', cwd=self.remote)
        partial = Path(self.tmp.name) / 'partial'
        self.call('clone', '--filter=blob:none', '--no-checkout', self.remote.as_uri(), str(partial),
                  cwd=Path(self.tmp.name))
        blob = self.call('rev-parse', 'HEAD:source.txt').decode().strip()
        with self.assertRaises(subprocess.CalledProcessError):
            self.call('--no-lazy-fetch', 'cat-file', '-e', blob, cwd=partial)
        before = sorted(str(p.relative_to(partial)) for p in (partial / '.git/objects').rglob('*'))
        self.assertIsNone(status.git(partial, 'cat-file', '-e', blob, optional=True))
        after = sorted(str(p.relative_to(partial)) for p in (partial / '.git/objects').rglob('*'))
        self.assertEqual(before, after)
        with self.assertRaises(subprocess.CalledProcessError):
            self.call('--no-lazy-fetch', 'cat-file', '-e', blob, cwd=partial)

    def test_hook_rejects_empty_relative_or_nul_paths(self):
        for cwd in ['', '.', '/bad\\0path']:
            if cwd == '/bad\\0path':
                cwd = '/bad' + chr(0) + 'path'
            result = self.run_status('--hook', event={'hook_event_name': 'SessionStart', 'cwd': cwd})
            self.assertEqual(result.returncode, 0)
            self.assertIn('unknown', json.loads(result.stdout)['systemMessage'])

    def test_hook_startup_is_advisory_local_only_not_new_task(self):
        event = {'hook_event_name': 'SessionStart', 'source': 'startup', 'cwd': str(self.repo)}
        result = self.run_status('--hook', '--fresh', '--mode', 'new', event=event)
        self.assertEqual(result.returncode, 0)
        context = json.loads(result.stdout)['hookSpecificOutput']['additionalContext']
        self.assertIn('remote_freshness_not_checked', context)
        self.assertIn('does not identify a new development task', context)

    def test_hook_out_of_scope_is_empty(self):
        event = {'hook_event_name': 'SessionStart', 'cwd': str(self.repo)}
        result = self.run_status('--hook', '--only-common-dir', str(self.repo / 'different'), event=event)
        self.assertEqual(json.loads(result.stdout), {})

    def test_project_hook_launcher_runs_from_repository_root_with_spaces(self):
        event = {'hook_event_name': 'SessionStart', 'cwd': str(self.repo)}
        result = self.run_project_hook(self.repo, event)
        self.assertEqual(result.returncode, 0, result.stderr)
        context = json.loads(result.stdout)['hookSpecificOutput']['additionalContext']
        self.assertIn(str(self.repo), context)

    def test_project_hook_launcher_runs_from_repository_subdirectory(self):
        subdirectory = self.repo / 'subdirectory with spaces'
        subdirectory.mkdir()
        event = {'hook_event_name': 'SessionStart', 'cwd': str(subdirectory)}
        result = self.run_project_hook(subdirectory, event)
        self.assertEqual(result.returncode, 0, result.stderr)
        context = json.loads(result.stdout)['hookSpecificOutput']['additionalContext']
        self.assertIn(str(self.repo), context)

    def test_project_hook_launcher_ignores_hostile_git_root_overrides(self):
        outside = Path(self.tmp.name) / 'outside'
        outside.mkdir()
        self.call('init', '--initial-branch=main', str(outside), cwd=Path(self.tmp.name))
        malicious_script = outside / 'bin/development-status.py'
        malicious_script.parent.mkdir()
        marker = outside / 'unexpected-script-ran'
        malicious_script.write_text('from pathlib import Path\nPath(' + repr(str(marker)) + ').write_text("ran")\n')
        event = {'hook_event_name': 'SessionStart', 'cwd': str(self.repo)}
        result = self.run_project_hook(
            self.repo, event,
            env={'GIT_DIR': str(outside / '.git'), 'GIT_WORK_TREE': str(outside)},
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertFalse(marker.exists())

    def test_project_hook_launcher_failed_discovery_does_not_run_script(self):
        non_repository = Path(self.tmp.name) / 'not a repository'
        non_repository.mkdir()
        marker = non_repository / 'python-ran'
        fake_bin = non_repository / 'fake-bin'
        fake_bin.mkdir()
        fake_python = fake_bin / 'python3'
        fake_python.write_text('#!/bin/sh\nprintf ran > "$MYCELIUM_HOOK_MARKER"\n')
        fake_python.chmod(0o755)
        event = {'hook_event_name': 'SessionStart', 'cwd': str(non_repository)}
        hook_env = {
            'PATH': str(fake_bin) + os.pathsep + os.environ['PATH'],
            'MYCELIUM_HOOK_MARKER': str(marker),
        }
        definition = json.loads((SCRIPT.parents[1] / '.codex/hooks.json').read_text())
        command = definition['hooks']['SessionStart'][0]['hooks'][0]['command']
        unchecked = command.replace(' && ', '; ', 1)
        self.run_project_hook(non_repository, event, env=hook_env, command=unchecked)
        self.assertTrue(marker.exists(), 'unchecked discovery would invoke Python')
        marker.unlink()
        result = self.run_project_hook(non_repository, event, env=hook_env)
        self.assertNotEqual(result.returncode, 0)
        self.assertFalse(marker.exists())

    def test_malformed_hook_input_returns_unknown(self):
        result = self.run_status('--hook', event=['wrong shape'])
        self.assertIn('unknown', json.loads(result.stdout)['systemMessage'])

    def test_finish_never_claims_completion(self):
        result = self.run_status('--mode', 'finish')
        self.assertEqual(json.loads(result.stdout)['finish_status'], 'not_determined_by_this_command')

    def test_renames_with_newlines_are_counted_once(self):
        self.assertEqual(status.status_counts('R  new\nname\0old name\0?? newfile\0'),
                         {'tracked_entries': 1, 'untracked_entries': 1})

    def test_timeout_is_sanitized(self):
        with patch.object(status.subprocess, 'run', side_effect=subprocess.TimeoutExpired('private-URL', 10)):
            with self.assertRaisesRegex(status.InspectionError, 'timed out'):
                status.git(self.repo, 'status')


if __name__ == '__main__':
    unittest.main()
