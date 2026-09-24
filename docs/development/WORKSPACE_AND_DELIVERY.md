# Workspace and delivery procedure

The principal owns a known starting state and a recoverable handoff. Use the
existing Codex task, GitHub issue/PR and package evidence; do not create another
coordination database. A task, merged change, test installation, completed
sprint and published release are different states.

## Start or resume

Identify the active task and read the minimum relevant issue, acceptance and
handoff evidence. A new conversation may continue existing development.

Run the read-only workspace check from the intended checkout:

```sh
python3 bin/development-status.py --mode resume --fresh
```

For a genuinely new development baseline, use `--mode new`. This checks the
live origin default branch without changing refs and returns status 2 unless
the checkout is clean, exactly at that baseline, has the expected guidance
files and has sufficient local history. A missing remote commit means refresh
the repository's remote refs safely and inspect again; it is not permission
to reset a checkout. An offline/failed check cannot certify currentness.

For existing work, `resume` reports drift and local changes without rejecting
them. Confirm ownership and the intended continuation. Preserve unexpected
changes before any move or branch change. Behind-main or ahead-only history can
be deliberate; neither proves that an active task is obsolete.

The saved project directory should eventually be a clean current `main`
reference. Do not move an active task or switch its checkout merely to achieve
that layout. Preserve and reconcile its changes, arrange a supported Handoff
when appropriate, and verify the task's continuation before repurposing its
former directory.

Prefer Codex-managed task worktrees. Start new work from a freshly verified
base; select a named existing task branch when continuing it. Concurrent
writers need isolated worktrees and disjoint ownership; shared integration
files have one owner. Record workspace/commit and ownership in the normal task
handoff. Old or clean folders are not automatically safe to remove.

Keep public issue progress neutral: identify each inventory item, its action,
evidence and blocker without publishing machine-local paths, private task
identifiers, backup locations or restoration records. Keep that detailed
recovery evidence local.

## Optional startup hook

`development-status.py --hook` accepts the documented SessionStart JSON on
stdin and emits advisory developer context. It uses local Git facts only,
does not contact origin, and never identifies session startup as a new task.
The explicit `--fresh` command above remains necessary before selecting a
new baseline. Hook presence does not prove effective invocation.

The project-scoped definition in `.codex/hooks.json` resolves the Git top-level
directory before it invokes `bin/development-status.py`. It clears inherited
Git routing variables for that discovery, so an inherited `GIT_DIR` or
`GIT_WORK_TREE` cannot make it choose another checkout's script. It supports a
repository root or subdirectory as the process working directory, including
paths with spaces. The definition is intentionally POSIX-shell-only.

Use the supported hook-definition review/trust flow. That trust covers the hook command definition; it does not pin future script contents. Review the checked-out script before trusting or running it. Project-scoped desktop delivery still needs actual-harness verification before it is treated as effective. Do not claim a desktop slash-command path without desktop evidence.

A user-level fallback remains appropriate for older-base worktrees that do not
contain the project definition and until project-scoped desktop coverage is
proven. Scope that fallback to this repository's canonical Git common directory
and invoke a fixed, reviewed copy outside repository-controlled paths. Do not
invoke a script from an arbitrary hook `cwd` before checking scope. If both
definitions apply, advisory context can be duplicated; this is additive and is
not evidence that either definition was invoked or trusted.

Verify an actual invocation and delivered context, including an unrelated
repository producing no context, before claiming a given definition effective.
The worker adapter normally uses `--ignore-user-config`, so user-level hooks
do not cover that lane: give workers the verified starting state and require
the explicit check when their assignment needs it. Hooks are advisory
guardrails, not a complete enforcement or permission boundary.

Do not add a Stop or SessionEnd hook that treats every conversational turn as
finished work, starts continuation loops, commits changes or removes folders.
An interrupted or paused task can legitimately keep its owned changes.

## Finish or pause

Run `python3 bin/development-status.py --mode finish`. It reports local state
and the handoff requirements; exit 0 means the inspection ran, not that the
task passed its acceptance criteria. Its default remote information is local
tracking data; use `--fresh` when live comparison is needed.

The principal records in the existing task/issue/PR:

- Acceptance state, commit/PR, applicable review type/outcome and verification evidence.
- Remaining findings, owned local changes and continuation instructions.
- Workspace disposition: continue, deliberately pause, retain for a stated
  reason, or eligible for retirement after preservation/ownership checks.
- Package, installation and publication facts separately, with evidence and
  dates. Founder-reported installation is identified as such until the actual
  installed build is independently inspected.

Do not mark a sprint complete because a PR merged or a test ZIP was installed.
Do not delete a workspace solely because its committed HEAD is on main; check
uncommitted/untracked/ignored material, active ownership and retained packages.
Preserve unique work durably and verify recovery before approved cleanup.

## Package and delivery

Use the existing build and verification scripts. They bind the package to a
clean source commit and version; retain its checksum in the existing PR or
release record. A dirty-build override is for non-release tests only.

State each fact separately: merged commit; built package/hash; target site and
installed build; founder acceptance; published release. Unknown stays unknown.
An installed development ZIP does not authorize release, publication or further
site changes. Release and production authority remain with J.

## Verification of this procedure

Run `python3 tests/tools/test_development_status.py`. Fixture repositories cover
fresh, stale, missing-guidance, changed, unknown-remote and hook-scope cases.
Also exercise the installed hook in the actual harness before claiming it is
effective. No plugin runtime suites are needed for these read-only workflow
checks alone. Keep tests and status inspection proportionate to the change.
