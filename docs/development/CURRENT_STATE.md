# Current development state

Run `python3 bin/development-status.py --mode resume --fresh` in the intended checkout to verify the current `main` baseline. Read the active [GitHub issue or PR](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues). Use the [workspace procedure](WORKSPACE_AND_DELIVERY.md) and [operating model](AI_TEAM_OPERATING_MODEL.md#execution-ownership) to confirm who owns implementation and cleanup for the task.

The released baseline is Mycelium for WordPress [v0.2.2](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/releases/tag/v0.2.2) at merge commit `e4d0537` ([#133](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/pull/133)). Hosted CI passed all 11 jobs on that `main` commit. Documentation on `main` can advance independently of the release. [CI run 49081902808](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/actions/runs/49081902808)

- Founder visual and functional acceptance remains open in [#78](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/78) and [#95](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/95).
- The inactive observer remains preserved under [#120](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/120).
- The built-in, scoped OAuth consent fix shipped in v0.2.2. The later Muse connectivity investigation remains deferred and its cause is unconfirmed. [#128](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/128)

## Historical reconciliation — 3 October 2026

The entries below preserve the snapshot associated with [#103](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/103). Read branch, CI, package, issue, and Studio claims as observations from that date. Verify conditions in the active checkout and task before using any recorded procedure.

### Baseline observed on 3 October

- `main` is clean at `fb391ed5dc9808211a55a1d40c646e1cccbf4cb6` and matches
  the reviewed remote baseline. It is the source reference, not an active
  feature workspace.
- The unified admin foundation and its correction work are merged.
  [#78](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/78)
  and [#95](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/95)
  remain open for founder visual and functional acceptance.
- The current WordPress skill catalog contains 15 committed skills through
  [#102](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/pull/102).
  A skill must be selected for a task; its presence does not prove a runtime,
  model, or workflow configuration is effective.
- GitHub Actions remains disabled. No product implementation pull requests were
  open when this reconciliation baseline was checked; reconciliation
  documentation may have its own review pull request.
- The current Studio local development site runs WordPress 7.1.2, MariaDB
  11.4.12, and Mycelium schema 0.8.0. It
  currently links to the clean main source. Its HTTP response is `200` and
  reports PHP 8.2.33; WP-CLI reports PHP 8.4.25. These are distinct
  interpreters. The serving-PHP uncertainty is resolved, but this is not a
  formal WordPress 7.1.2 compatibility claim.

### Package evidence at reconciliation

The latest founder test package is `mycelium-0.2.0-dev.11-245d938.zip`, built
from clean source `245d9388e5977e9f877549f80fd06320c766d805`. Its SHA-256 is
`e02b2393221d1b432c2779da08057ffa80e8e6e79cb73d580c85f50d663a81b9`.
The plugin runtime and frontend files in that package are identical to current
main; later changes through #102 concern development workflow and skills.

The earlier package hold in the sticky-navigation review is superseded by the
later [#99 packaging record](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/pull/99#issuecomment-5751108486).
The package is test evidence, not a release, publication, deployment, or
founder acceptance.

### Workspaces and investigations at reconciliation

| Item | Current disposition | Next action |
| --- | --- | --- |
| Clean `main` reference | Keep clean and current. | Use as the verified base for new work. |
| Reconciliation branch | Documentation candidate is ready for review and merge authorization. | Do not begin product work from it. |
| Skills workspace | Reconciled in place to clean main after all 85 original files matched preserved evidence; its directory remains a continuation/reference home. | Do not reuse its old baseline as a feature base. |
| Recovery workspace | Already clean and fast-forwarded to clean main; its directory remains a reference home. | Do not reuse it as a feature base. |
| Abilities origins/OAuth investigation | Paused, clean, and still relevant at `69db490`. Registration precedence, callback ownership/live behavior, and token-expiry cause remain unanswered. | Resume in a new focused branch from current main, then record the answer and retire the investigation workspace. |
| Earlier Prototype Mycelium design workspace | Retired on 25 September. | Historical recovery evidence only. |

The stale source-free admin-design registration was pruned after its 107
directories and 150 dependency symlinks were accounted for; it contained no
regular source files. The Understand-Anything code graph experiment is
discontinued for Mycelium. Its 18 generated graph/dashboard files were removed
after exact archival matching; it is not a product feature or development
dependency.

### Reconciliation findings

The recovery record is preserved in [#101](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/101).
Older development files remain useful evidence but are not current directions.
The selected dated admin plans and reviews now point here. Read a dated record for its stated decision,
baseline, test result, or design rationale, then use this file and the active
issue for the present state.

Archived source reviews are resolved or deliberately superseded. The W06
runtime and W10 Knowledge sets have evolved into current source and tests. W11
lock/write truthfulness and disabled-target scope guards have current
successors; its mandatory MCP session-token proposal is deliberately superseded
by an optional verified extension under [#43](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/pull/43).
W08 is a composite of those concerns and later package/security work. All four
archives remain provenance, not active merge lanes. See the
[reconciliation review](../reviews/development-reconciliation-2026-10-03.md).

The following work is planned separately and does not close automatically:

- [#28](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/28)
  fallback behavior; [#59](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/59)
  ZIP ability; [#70](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/70)
  alpha policy; [#71](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/71)
  admin messaging hardening; and [#86](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/86)
  export.
- [#60](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/60)
  has implementation evidence, but its acceptance and live evidence are stale
  and require separate reconciliation.
- Functional Chat and Dashboard expansion are later product phases.

### Studio procedure recorded at reconciliation

For each task, name one writer and a focused branch from freshly verified main.
Install or update dependencies only in that active worktree. Before linking a
candidate into Studio, confirm Studio's current source link and use the
available site-backup action. Studio exposes no verified relink operation. The
first candidate therefore needs a guarded local-filesystem symlink replacement,
followed by source-identity, browser-behavior, and restoration verification
before feature testing. Do not make that change as part of routine discovery.

Build committed Vue assets when frontend source changes. Before recording
acceptance, verify the installed source identity, browser-serving PHP version,
WordPress and database versions, then run the task-relevant checks. The
disposable WordPress 6.9.4/PHP 8.2 package-smoke environment remains distinct
from Studio. No Studio relink was performed or verified in this pass; its clean
main link works. Return a completed task to clean main only through the same
verified procedure, and retain a backup before any risky database change.

### Task startup procedure recorded at reconciliation

1. Run `python3 bin/development-status.py --mode resume --fresh` in the
   intended checkout and read the active issue, acceptance criteria, and this
   record.
2. Create or select a focused task branch from verified main. Record its owner,
   scope, intended files, checks, and stop conditions before writers begin.
3. Keep acceptance evidence separate from merge, package, installation,
   deployment, and release facts.
4. At pause or completion, run `python3 bin/development-status.py --mode finish`
   and update the task/issue with the workspace disposition and exact evidence.

See [the workspace and delivery procedure](WORKSPACE_AND_DELIVERY.md) for the
full operating rules and the dated admin documents for their historical
evidence.
