# Admin foundation sprint execution evidence

## Authority and starting point

J authorized implementation, testing, independent review, PR merges and a verified test ZIP on 18 September 2026. The founder will upload that ZIP to wickedevolutions.com. Live installation, live test approval, tagging and publication remain outside this execution authority.

Planning PR #84 merged as `b64a4c6bd0055c334d008901c4b841f151e5c231`. The original dirty checkout is untouched. Product slices use isolated worktrees from reviewed main. GitHub Actions remains disabled under the zero-billing policy; absent checks are not a pass.

## Baseline before product changes

Source: `b64a4c6` (product source unchanged from `4e99166`). Local PHP 8.5.0, Node/pnpm installed; dependency lockfiles unchanged. The first offline frontend install lacked cached packages; a normal frozen-lockfile install succeeded. The installed Docker service was started for disposable WordPress tests.

| Command | Result |
|---|---|
| `vendor/bin/phpunit --testsuite Unit` | PASS: 1,073 tests, 5,499 assertions |
| `vendor/bin/phpunit -c phpunit-adapter.xml.dist` | PASS: 1,317 tests, 3,428 assertions |
| `python3 contracts/bin/run-all.py` | PASS; static inventory has no meta objects, so meta-placement check reports its existing named skip |
| `python3 contracts/tests/redgreen.py` | PASS: 42 cases, zero unexpected outcomes |
| `pnpm --dir kl-admin test` | PASS: 15 tests |
| `pnpm --dir kl-admin notices:verify` | PASS: 48 production packages |
| `pnpm --dir kl-admin verify:build` | PASS: both committed assets match a clean build |

Frontend build reports existing Rollup pure-comment and large-bundle warnings. These do not indicate a new failure. No live WordPress writes occurred.

## Team invocation evidence

The configured Terra/high implementer returned the exact `TERRA_IMPLEMENTER_AVAILABLE` availability response through `scripts/codex-worker.sh --agent mycelium_wp_implementer`. The adapter reports prompt-prefixed selection, not native custom-role selection. The Astra/high review lane already passed its availability probe and independently reviewed PR #84; that evidence is in the planning verification record. All workers use the existing ChatGPT authentication/billing guard.

Implementation and final candidate evidence will be appended to this file as the sprint progresses. This baseline alone does not certify completion.

## Disposable WordPress baseline

Local-only Docker project `mycelium-admin-sprint`, bound to `127.0.0.1:8785`, uses the repository's pinned WordPress 6.9.4/PHP 8.2 and MariaDB 11.4 images. It contains only synthetic fixtures. Automatic updates are frozen in that disposable installation to keep the test version stable. No live-site credentials or customer records were copied.

The browser reproduced two MCP page headings on baseline, confirming #79's callback duplication. Synthetic fixtures cover all 18 document types, 105 tags, 24 document revisions, more than one page of documents/sessions/findings/execution/boundary events, locked records, fork lineage and arbitrary nested metadata. Forking an unlocked record was correctly rejected; the fixture uses the existing locked-source fork contract.

A baseline ZIP at `b64a4c6` built and verified successfully (449 files, 1,794,399 bytes); it is a temporary local baseline, not the founder candidate.

Debug-enabled baseline WordPress emitted existing Abilities API notices for legacy `compiled`/`replaces` properties and category registration during activation. Those notices are baseline observations; frontend errors and candidate regressions still require separate verification.

## #77 — notice isolation

Implemented explicit registered-screen ownership, early suppression of unrelated global notice hooks, and an accessible owned feedback region. The original booted sibling guard supplies its warning without re-evaluating compatibility constants. Captured settings feedback and queued notices use WordPress's `inline` class so core JavaScript keeps them inside the region.

Independent Astra/high review found two P2 issues in the first candidate (lost sibling warning and query-only ownership); both were corrected. Browser verification found WordPress moving notices out of the region; that was corrected. Real `WP_Screen` verification exposed the network `-network` ID suffix, which was added to both implementation and the regression fixture. Focused independent re-review found no remaining findings and returned ready for founder review; J's existing sprint authority permits the reviewed merge.

| Check | Candidate outcome |
|---|---|
| `vendor/bin/phpunit --do-not-cache-result --filter 'CockpitShellTest\|SiblingGuardTest'` | PASS: 46 tests, 120 assertions |
| Full Unit suite after shared-stub changes | PASS: 1,092 tests, 5,541 assertions |
| Full Adapter suite | PASS: 1,317 tests, 3,428 assertions |
| Touched PHP lint and `git diff --check` | PASS |
| Real WordPress menu hooks / `WP_Screen` in site and simulated network context | All three owned pages matched; unrelated notice output suppressed in both contexts |
| Browser on owned pages | External fixture notices absent; first-party feedback retained inside its accessible region after core JavaScript |
| Browser on WordPress Dashboard | Both synthetic external notices and WordPress update notice remain visible |

The reviewer's read-only sandbox blocked PHPUnit's temporary file for one isolated guard test; it passed in a fresh PHP invocation there and in the parent's full suite. This is an environment limit, not an omitted regression. The real network hook check uses a simulated network screen on the disposable installation; it is not a full multisite browser certification. MCP's two callbacks are the baseline #79 defect, still pending the next slice. No live site changed.
