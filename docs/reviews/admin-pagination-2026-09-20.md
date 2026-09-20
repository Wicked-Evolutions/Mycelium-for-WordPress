# Admin pagination follow-up — 20 September 2026

Implements J's browser annotation under [#95](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/95): offer 10, 20, 50, 100, 150 and 300 rows per page across existing paginated administration views. Candidate version: `0.2.0-dev.10`.

## Implementation and coverage

One native PHP helper and the existing shared Vue Pagination component provide a result range, a labeled size dropdown, Previous/Next and a compact page count. The dropdown remains available for empty and single-page results. A different size starts at page one and retains the current filters.

| Surface | Coverage |
|---|---|
| Native Abilities | Explorer and Permissions / Ability refinements |
| Native MCP | MCP access and Data Protection keyword rules |
| Knowledge | Documents, About this site / All records, Tags, Agent resources |
| Activity | Work history, Findings, ability executions, boundary events, combined timeline |
| Full document | Independent revisions, linked sessions and linked findings |

The existing read ceilings are raised to 300 where needed. Defaults, WordPress authorization, public ability schemas, write operations, OAuth, database schema and dependencies remain unchanged. The Tags REST schema retains its previously declared maximum of 500; this UI exposes at most 300.

Native size navigation follows the existing link/draft guards. Vue size requests publish rows and confirmed pagination together; older responses cannot replace newer results. Failed revision requests retain the last confirmed history and retry the requested size. Related histories publish only after any corrective read succeeds, preserving document content, metadata and editor state.

## Verification

| Check | Result |
|---|---|
| `vendor/bin/phpunit --testsuite Unit`, PHP 8.5.0 | 1,167 tests / 6,088 assertions passed |
| `vendor/bin/phpunit -c phpunit-adapter.xml.dist`, PHP 8.5.0 | 1,354 tests / 3,584 assertions passed |
| Same full PHP suites in disposable PHP 8.2.32 container | Same counts passed |
| `pnpm --dir kl-admin test` | 77 passed; no failures/skips |
| `python3 contracts/bin/run-all.py` | Passed |
| `python3 contracts/tests/redgreen.py` | 42 cases; zero unexpected results |
| `pnpm --dir kl-admin notices:verify` | Passed |
| `pnpm --dir kl-admin verify:build` | Both generated runtime assets reproduced |
| Changed PHP syntax and `git diff --check` | Passed |

Executable regressions exercise all six native choices, invalid-size fallback, correct query offsets at 150/300, filter URLs, empty/single-page controls, guarded navigation, reversed response completion, failed size changes and failed corrective history reads. These are bounded data reads; no new write permissions are introduced.

The principal checked the actual local WordPress 6.9.4 / PHP 8.2 admin at `127.0.0.1:8795` in a separate browser tab:

- Permissions: all six sizes produce the expected rows from 249 abilities; Next/Previous works at 10, search remains selected, and an unsaved override survives page/size changes. The test draft was discarded without saving permissions.
- MCP access: selecting 300 shows the full 249-result page. Protection rules: 10/page, page two, then 300/page retains the Contact information filter and resets to the first page of 40 rules.
- Documents and Tags: Next and size changes show correct ranges and reset to page one; filtered and empty results retain the dropdown.
- Agent resources, Work history, Findings and all three event modes: larger sizes load successfully, including empty event lists.
- Full document: revisions, linked sessions and linked findings accept separate sizes and retain their detail/actions.
- Visual checks: native and Vue controls in light/dark themes; compact Vue controls at a 520-pixel viewport. The temporary viewport was reset and dark appearance restored.

Most local Knowledge collections contain fewer than 100 synthetic records. SQL-limit/offset tests establish the larger read bounds; these checks are not a large-site performance benchmark.

## Team and acceptance

The repository's prompt-prefixed role adapter invoked Terra/high for the bounded Vue implementation and Astra/high for independent source review (`native_custom_role=false`). Review found stale Tags responses and failure-state inconsistencies; these were fixed and independently rechecked. The final verdict is **ready for founder review**, limited to source/failure consistency. Browser and package evidence are principal-owned, not independently claimed by the source reviewer.

The verified commit, deterministic ZIP hashes, package smoke outcome and merge are recorded in the associated PR. GitHub Actions is disabled in the repository; local checks are not hosted CI. Keep #95 and #78 open for J's manual live visual/functional acceptance. This follow-up does not authorize a production deployment or public release.
