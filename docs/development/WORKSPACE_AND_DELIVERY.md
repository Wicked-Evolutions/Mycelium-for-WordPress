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

The supported setup is a Mycelium-only user-level `SessionStart` command. It
invokes a fixed, reviewed `development-status.py` copy outside
repository-controlled paths with `--only-common-dir` set to the canonical Git
common directory. That scoped guard applies to every linked Mycelium worktree;
separate clones and unrelated projects remain silent.

Match startup, resume, clear, and compact only. Do not run it per prompt or from
Stop/SessionEnd. It runs local, read-only Python and Git and makes no network
calls. It does not launch a model or agent. In a matching checkout, it adds a
small report to ordinary model context. The report can add input tokens when a
model request includes it; the hook itself makes no model call.

The host installation and its matching definition are explicit and local. Use
the supported hook-definition review/trust flow; that trust covers the command
definition, not future script contents. Keep the installed fixed copy
synchronized with the reviewed repository script, and compare their hashes after
updates. If the canonical Git common directory moves, update the local guard.
The repository does not depend on project-hook automatic discovery.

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

## Sprint closeout and local material

Before work starts, disclose the planned location for temporary task files. Use
one task-scoped scratch directory outside the repository where practical. On
closeout, report what was actually written or removed and remove only verified,
owned scratch material on both success and failure. Exact local paths belong
only in the private handoff, never external issue or pull-request summaries.
Tests that use the system temporary directory must remove the exact files they
create, including after a failed assertion.

State what remains in the task handoff, why it remains, who owns it, and the
condition for its cleanup. Keep retained packages, patches, or recovery records
in the existing local retention location with their source identity and hash.
That local retention record supports recovery but is not an independent backup.

Leave the saved `main` checkout clean and retain only intentional worktrees.
Before retiring a worktree, verify recoverability, current owner or chat
status, ignored artifacts, and the absence of a Studio link or active process.
Do not treat clean Git status or merged ancestry as sufficient evidence. For
the next task, refresh and check ignored PHP and frontend dependencies against
their committed lockfiles before relying on local verification.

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
