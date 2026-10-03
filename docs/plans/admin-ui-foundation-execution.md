# Admin foundation sprint execution evidence

> Historical execution record. The implementation is merged; read [Current development state](../development/CURRENT_STATE.md) for current acceptance and continuation status.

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

### #77 follow-up: actual multisite browser verification

After merge #85 (`cbef22d`, source `8f24490`), a second disposable WordPress 6.9.4 installation was converted to a real subdirectory multisite at `localhost:8786`, with Mycelium network-activated. Browser checks of all three network-admin pages found zero external fixture notices and the owned feedback inside its accessible region. The network Dashboard still showed the network/all-admin fixture notices and the WordPress update notice. This adds actual multisite browser evidence to the earlier simulated-context hook checks; it does not certify the remaining redesign or a live site.

## Package A — shared shell (#79)

Implemented on `codex/admin-shared-shell` from reviewed `cbef22d`. One PHP-rendered primary row now wraps the native and Vue surfaces. Knowledge uses a contextual row instead of a second sidebar; Activity retains Sessions, Findings and Events while package E prepares their full presentation. Original slugs and hash routes remain. Package C will replace the interim About-this-site destination with underlying records.

Adapter reparenting removes the original callback using its exact class-string identity. Availability honors the original sibling guard and the connection setting, rather than autoloadable source alone. The existing light/dark preference initializes the shared header on all pages. Native content keeps its readable WordPress light surface pending B/D; Vue retains its own theme.

The hidden production Chat seam has no composer or provider calls. Its development-only fixture exercises hidden, floating, pinned, expanded and compact states, a return-to-panel control and close-focus restoration. Pinned desktop measurement: 320px companion with 878px center in a 1200px shell; collapsed-sidebar fixture: 320px companion and 578px center. At 320px, page width remains 320px and the interactive pinned request falls back to floating. CSS also constrains a retained pinned mode below the minimum width.

Verification on the final reviewed source diff:

- `vendor/bin/phpunit --do-not-cache-result --filter 'CockpitShellTest|AdapterAdminPageTest'`: 39 Unit tests / 85 assertions (the adapter suite uses its separate configuration).
- Separate `AdapterAdminPageTest` invocation with `phpunit-adapter.xml.dist`: 11 tests / 24 assertions, passed.
- `pnpm --dir kl-admin test`: 17 passed, zero failures/skips. Saved-theme and narrow-mode helpers receive behavioral coverage.
- `pnpm --dir kl-admin build`, `notices:verify` (48 packages), and `verify:build` (2 assets): passed. Existing Rollup annotation and chunk-size warnings remain.
- Touched PHP lint, shell JavaScript syntax and `git diff --check`: passed.
- Real WordPress 6.9.4 / PHP 8.2 single-site and actual multisite: one MCP callback and one rendered heading; all three registered surfaces suppress external notices and retain owned feedback. Browser requests with disposable MCP-disabled and sibling-active fixtures expose zero MCP links; the sibling warning stays visible.
- Browser at 320px: native and Knowledge shells remain within the viewport; wrapped contextual headings are non-sticky. Theme persists when navigating Knowledge to Connections; dark Knowledge headings remain readable. Sessions/Events navigation and back/forward preserve Activity as the active primary area.
- Astra/high independent review found five issues; all were corrected and focused re-review reported no unresolved findings. Browser checks additionally caught a content-box overflow, corrected before the final review. The review label "ready for founder review" is not a new merge gate: J's sprint authority includes these tested merges.

Full integration, contract and package checks remain the final combined-candidate gate. No live-site deployment, tag or release was performed.

## Package C — Knowledge records (#81)

Implemented on `codex/admin-knowledge` from reviewed shell merge `58aadf8` by the scoped Terra/high role, with independent Astra/high reviews and root browser verification. No Knowledge storage schema, capability or write-version contract changed.

Preservation mapping for this slice:

| Inventory | Working destination and evidence |
|---|---|
| D01–D16 | Documents retains real search/status/type/tag filters, sorting, server pagination, cross-page selection and existing per-record bulk results. Compact colored Type/Tags/Status/Source/Updated rows add a labelled inline quick view and title/full-view links. All 12 creation choices and original defaults remain; creation failures stay in the dialog. Focused frontend and REST contract tests cover requests/results; browser verified actual create, duplicate slug, 20-item pages and unknown future type. |
| R01–R08, R21–R22 | Full document detail retains content editing, expected_version, status, tags, lock/fork rules and every canonical/arbitrary metadata field. About this site selects actual essence/identity/state records; All records includes 18 known types and does not hide future values. Browser verified a stale save conflict with retained draft, locked-source fork, metadata with zero/false/null/escaped markup, and more than 100 tag choices. |
| R09–R15 | Revision author/currentness and paginated revisions/sessions/findings use real totals. History reads preserve unsaved content and its original version. Quick-view history links select exact detail tabs. Finding descriptions, full session IDs, category, diagnostic source and resolution note use actual model fields. Resolution confirmation survives failed refresh with GET-only retry. The complete filtered Activity destinations are handed to E. |
| R16–R19 | Publish/update keeps linked WordPress identity, fields and guarded version contract. Confirmed post ID survives follow-up read failure; publication refresh preserves history page parameters. Browser exercised failed publication, successful retry to local draft post, and failed refresh after confirmation. |
| R20 | Existing inert Export is visibly unavailable and tracked separately in #86. No false download claim. |
| T01–T09 | Tags retain title/slug/color/description, stable numeric IDs, created time and cross-entity assignment counts. Management has real search/pagination and routes to tagged documents; all choices are fetched for selectors. Last-page deletion returns to a valid page. Existing bulk API remains unchanged. Frontend tag pagination/deletion regressions and existing REST contracts verify the paths. |
| C01–C10 (Knowledge portion) | Existing Vue/Pinia/router/REST integration remains. Shared top navigation, theme, responsive table containment, structured errors and all existing document routes remain; no new framework/dependency. WordPress JSON errors retain status/code/data while showing their readable message. |

Focused gates: Knowledge documents REST contract tests **50 tests / 280 assertions**; broader initial Knowledge admin/documents selection **70 / 381**; final frontend suite **30 passed, zero failed/skipped**; build, notices verification (**48 packages**), clean rebuild (**two committed assets**) and diff checks pass. Existing Rollup dependency annotation warnings remain nonfatal. Full combined suites and package checks run after D/E.

Independent review identified and closed stale editor resets, quick-view request ordering, related-history page reconciliation, last-tag-page recovery, publication feedback, revision-page failure truthfulness and inline history access. A second pass closed publication/history refresh and confirmed-resolution feedback defects; the final small model-field rendering correction was independently reviewed. Root inspected real WordPress 6.9.4 / PHP 8.2 using synthetic records, 23 revisions, 26 related sessions, 105 additional tags and an unknown type. At 320px the page stays 320px wide; the complete table scrolls within its own region. Synthetic failure flags were removed. No live website was changed.

## Package B — ability explorer and permission editing (#80)

A new native admin projection uses the registered WordPress ability catalog and existing PermissionStore. Search, module/operation filters, pagination and on-demand schemas cover every published registered ability; entries outside Mycelium policy are explicitly read-only. Module rules and per-ability Inherit/Blocked controls never create a force-allow override. Registry publication, site policy, MCP execution and OAuth/agent restrictions remain separate concepts.

Explicit UI changes are merged into current complete server-side module state. Existing blocks survive same-module changes, legacy normalization, currently unregistered abilities, and all-operation-off/on transitions. PermissionStore's existing contract is unchanged. Saves enforce nonces and matching site/network capability, use the correct native dispatch URL and verify normalized readback. Drafts are scoped to installation/network/user; review/cancel/discard and failed-save retention work. Native Escape, duplicate submission and page/filter navigation are guarded while a save is pending. MCP links respect actual availability, and legacy ability/hidden Chat mount IDs remain.

Terra/high implemented; independent Astra/high review found and closed network dispatch, draft isolation, concurrent edit loss, normalized-readback and Escape defects. Root's real browser exposed a hidden `action` input clobbering the form URL; that also has a focused regression and verified fix. Final focused PHP selection (`AbilityExplorerTest|CockpitShellTest|PermissionStoreTest|PermissionReportingReconciliationTest|SkillsAgentsModulesTest`) passed **94 tests / 274 assertions**. Native JS tests passed **5 / 5**; lint, syntax and diff checks passed.

Disposable WordPress 6.9.4 / PHP 8.2 browser verification covered the real 249-ability catalog, filtered draft/review/cancel/save, successful single-site and Network Admin dispatch and stored-option readback, same-module unseen block preservation across all-off/on, and a multisite site-admin read-only view. A four-second synthetic save delay proved Escape leaves the dialog open with controls disabled until confirmation; the delay flag was removed. The 320px page remains 320px wide with readable wrapped controls. No live site or enforcement/OAuth runtime was changed. D consumes this shared catalog for separate MCP access policy; combined full gates/package remain pending.

## Package E — Activity, Overview and Diagnostics (#83)

Terra/high implemented this slice from the reviewed Knowledge merge `e10d98f`; Astra/high independently reviewed its source and executable behavior. The final closure has no blocking findings. The parent inspected the actual disposable WordPress browser and database; this is not a live-site certification.

| Preservation IDs | Working destination and verification |
|---|---|
| S01–S06 | Sessions retains all agent/date filters, real totals and 20-row pages. Inline quick view and a selected full view share complete SessionDetails, including IDs, agent/model, timestamps, recorded/derived duration, summary, protocols, modified documents, findings and next step. Related-document entry resets stale list filters; selected detail remains available outside the current list. Unknown duration stays unavailable instead of becoming zero. |
| O01–O10 | Findings keeps all status/category/severity choices, default Open, selection, page selection, single Resolve with optional note, Defer, three bulk dispositions, complete expanded evidence, totals and paging. A document/session relationship starts with All statuses and can be narrowed. Successful members of partial bulk results are removed from selection; failed members remain. Confirmed writes followed by failed reads offer GET-only retry. Invalid relationships fail closed even after changing filters. Teardown invalidates old mutation continuations and pending reads. |
| A01–A18 | Events preserves independent executions, boundary events and combined timeline. Existing filters, all category/caller/type/sort choices, server totals, request parameters and independent paging remain. Inline details retain all execution and boundary evidence fields, hashes, deliberately truncated IP, error and detail JSON. API/store-only advanced filters remain supported without pretending they were visible legacy controls. |
| B01–B16 | Overview shows actionable navigation, real document/session/finding counts and recent human-useful records. Settings → Diagnostics retains every original aggregate and recent feed, adds document-type totals plus existing performance/boundary statistics, and separates failed sections from true zero counts. A failed dashboard request leaves successful performance/boundary evidence visible with retry. |
| C01–C10 (Activity portion) | Original hash routes, Vue/Pinia/Router, theme, WordPress nonce/REST wrapper and totals remain. Diagnostics is additive. Existing write contracts and capabilities are retained. Layout stays inside a 320px viewport; wide evidence tables scroll within their region. |

The only backend addition is a positive-integer `document_id` filter on the existing Findings GET endpoint, joining actual session document relationships before count and pagination. It combines with `session_id`, rejects malformed IDs, and retains `manage_options`. No schema migration, new public ability or dependency was introduced. Pre-existing session-model normalization of historical object-shaped document references remains an inherited limitation; the UI does not invent associations removed by that model.

Final focused checks: frontend **46 passed, zero failed/skipped**; reviewer additionally exercised **16 mounted-router scenarios**; relationship PHP unit tests and actual WordPress REST/database probes passed (**19 live relationship checks**). Production notices cover **48 packages**; clean build reproduces **two committed assets**. Syntax and diff checks pass. The final Resolve dialog measured **288px at x=16 in a 320px viewport**, with both actions inside the viewport. Browser checks also covered 26 related sessions over two pages, invalid relationship/filter transitions, full execution/boundary fields, complete session detail, selectable related-findings status, partial bulk results and a confirmed resolution followed by a failed refresh. Synthetic fault flags were cleared.

Independent review closed request ordering, stale relationship scope, partial results, truthful refresh feedback, missing session fields/durations and unmounted mutation continuations. Its optional suggestion to broaden checked-in valid-remount fixtures is nonblocking: the final reviewer exercised those paths independently. Combined suites, contracts and package verification remain the final integration gate.

## #90 — preserve concurrent permission restrictions

A later adversarial probe of the merged permission UI exposed a database race: a complete replacement constructed from a prior read could erase an intervening denial. The fix adds a local conditional-save path for this admin caller, leaving the existing whole-state store method intact. It captures the database row identity, table, site/network identity and exact serialized value, then writes only if that revision still matches. It never retries a stale write. Site initialization uses an insert-only statement; ambiguous or absent network rows fail closed. WordPress caches are invalidated and the caller reads back the persisted normalized state before claiming success.

The path preserves WordPress's site/network sanitization order and specific/generic success hooks, with no success notification on SQL failure or conflict. Typed observer failures distinguish a write from post-save failure. Existing unknown/unseen blocks, legacy boolean representations and scope boundaries remain. Conflict feedback retains the browser draft for review or discard.

Terra/high implemented the store/caller corrections; root closed the final sanitizer/hook issues. Independent Astra/high closure reports no unresolved findings. Focused PHP tests pass **69 tests / 239 assertions, zero failures/skips** on PHP 8.5. Real WordPress 6.9.4 / PHP 8.2 / MariaDB tests pass **22 checks across single-site and actual multisite**: exact snapshots, cache/gate refresh, stale/intervening denials, first-insert races, sanitizer restriction, caller truthfulness, hook order/arguments and no success hooks after an SQL failure. The root browser observed a competing write, actionable conflict feedback and retained draft, then discarded it. All probes restored original synthetic settings. No live site changed.

Read-only reviewers examined the complete relevant source and probes; database execution was root evidence, not independently rerun by reviewers. Combined contracts/full suites/package gates remain required before founder handoff.

## Package D — MCP access, connections and data protection (#82)

The legacy adapter inventory now maps to Mycelium's shared primary/contextual navigation: Abilities → MCP access / Data protection, Connections → Clients / Connection activity / Diagnostics, and Settings → Network / License. The existing whole-catalog POST path and old URLs remain compatible; the new paginated editor uses a separate explicit-change handler.

| MCP inventory area | Working destination and evidence |
|---|---|
| Navigation, catalog, classification, saving | MCP access provides live-registry search/module-or-category/operation filters, real pages and on-demand descriptions/schemas. Review lists exact changes with their prior values. Per-site/user drafts survive filtering and failed redirects; successful receipts bind to the submitted transaction. Non-durable drafts block unsafe departure and failed discard stays explicit. An exact database conditional update preserves unseen and unregistered denials and verifies no-op/readback. |
| License | Settings → License remains explicitly informational/deferred. Stale activation paths and absent licensing class stay nonfatal. No working activation claim. |
| Response filtering, keywords | Data protection preserves permanent secret filtering, configurable contact/payment rules, custom add/remove, individual default restoration and full defaults restoration. A compact searched/paged table identifies Default/Custom/Removed state. All six native Safety handlers verify postconditions and do not emit success events on failed writes. |
| Ability exceptions | Existing exceptions come first; the searchable live ability picker adds specific contact/payment exceptions. Payment weakening keeps an explicit confirmation. Exceptions never grant execution rights or exempt secrets. |
| Trusted proxy | Settings → Network retains enable, Cloudflare/custom mode and IP/CIDR validation. Failed input retains mode, text and an explicitly unchecked switch, and returns to Settings. |
| OAuth connections / revoke | Clients distinguishes requested scopes from latest non-revoked token grants and registered-only/expired states without inferring live refresh usability. Labels derive from all actual scope definitions and selected umbrella categories; raw IDs remain inspectable. Named revocation retains the transactional client/access/refresh/code cascade. |
| OAuth activity / header diagnostic | Connection activity names all eight retained audit event types and states its 25-event buffer limit. Diagnostics reports passive historical header observations, including unknown/missing/mixed/detected meaning, without a fabricated on-demand test. |

Terra/high implementation and successive independent Astra/high reviews closed persistence postconditions, current-state races, receipt replay, storage failure/discard behavior, network draft isolation, accurate scope labels and valid-submit unload handling. Final closure reports no remaining concrete findings. Root's actual browser confirmed a reviewed MCP save returns saved/read-back feedback without an unload prompt and clears pending edits; this directly verifies the final correction.

Disposable WordPress 6.9.4 / PHP 8.2 / MariaDB evidence: **5 conditional MCP persistence checks**, **12 positive/negative Safety handler checks**, and actual named revocation changed the target's active registration/access-token/refresh-token/authorization-code counts from **[1,1,1,1] to [0,0,0,0]**, leaving another client unchanged. Settings validation retained invalid CIDR text, custom mode and unchecked enable; actual Network Admin disables every MCP editor control and review, and exposes no Safety mutation form. Registered-only and expired clients, translated audit events, passive unknown diagnostics, rule add/search/remove and cross-page drafts were inspected in the browser. At 320px, MCP access, review actions and Data protection stay within the viewport; full evidence remains reachable.

Focused Adapter tests, core AbilityExplorer tests, native draft tests, PHP/JS syntax and diff checks pass. The final native MCP suite contains **8 tests**, and the wider scope/projection review selection passed **50 tests / 148 assertions**. A full integrated regression run supplies final totals. Temporary invalid settings submissions do not alter stored proxy configuration. No real client, live site, tag or release was changed.

## Final integration — development build 0.2.0-dev.7

The combined candidate includes planning #84, notices #85, shell #87, Knowledge #88, permissions #89, Activity #91, conditional permission saves #92 and MCP #93. The final integration is based on merge `71ba13f79bbc9ada08b0e583d5dc2e7f3b590a88`. The plugin header and asset version move to **0.2.0-dev.7**, so an existing dev.6 installation requests the new JavaScript/CSS. The inherited adapter compatibility version remains 1.4.9. No dependency or storage schema changed in this sprint.

Integration review caught two navigation regressions: MCP contextual links did not obey subsystem availability, and Settings did not consistently lead to Knowledge Diagnostics. The final correction shares Diagnostics/Network/License between native and Vue Settings screens, preserves the actual site/network admin base, and leaves Diagnostics available when only MCP is disabled. Native Explorer/Permissions no longer expose unavailable MCP destinations. Existing Overview and Activity Diagnostics shortcuts remain. DOM attributes carry only the additive server-generated native URLs; prior `abilitiesKL` keys stay unchanged.

Independent Astra/high closure returned **ready for founder review**, with no remaining concrete findings. It ran six focused navigation tests (52 assertions), fresh-process sibling/site/network checks, both test-isolation selections, 59 frontend tests and four compiled Vue/router cases covering site/network and MCP availability, shortcuts and Back/Forward. Its production-mode build matched both committed assets byte-for-byte. The reviewer remained read-only; Root supplied actual browser, full-suite and package evidence. Worker launch metadata recorded Astra/high for review and Terra/high for implementation through the existing prompt-prefixed adapter; no native custom-role or ultra-mode claim is made.

Root browser verification in disposable WordPress 6.9.4/PHP 8.2 confirms enabled/disabled MCP navigation, Settings round-trips across native/Vue screens, Activity's Diagnostics shortcut and Back/Forward active state. Actual Network Admin retains its native base and MCP read-only posture. At 320px, all Settings links stay inside the viewport and wrap. The existing sibling guard still pauses Knowledge boot as well as MCP: its warning and original fallback remain; a functioning Knowledge UI in that blocked coexistence state is not claimed. The temporary viewport override was reset.

Two full-suite failures were test-fixture integration defects: JobExecutionGuardTest used a superseded local cache recorder, and SafetyTabTest leaked injected option failures into later tests. The fixes use the shared recorder and clean up injected globals without weakening assertions or changing production guards. Both were independently inspected. The initial minimal PHP 8.2 image lacked Git/Python and therefore could not run six worker checks and three schema checks; a disposable tools-equipped rerun subsequently completed both full suites with no skips. These tools are not added to the plugin or ZIP.

Final amended-source verification on 19 September 2026:

| Check | Result |
|---|---|
| `vendor/bin/phpunit --testsuite Unit --do-not-cache-result` — PHP 8.5.0 | 1,149 tests / 5,805 assertions; passed, no skips |
| Same Unit suite with `--order-by=random --random-order-seed=772011` | 1,149 / 5,805; passed, no skips |
| Same Unit suite with `--order-by=random --random-order-seed=20260711` | 1,149 / 5,802; passed, no skips |
| `vendor/bin/phpunit -c phpunit-adapter.xml.dist --do-not-cache-result` — PHP 8.5.0 | 1,342 / 3,502; passed, no skips |
| Full Unit and Adapter suites in disposable equipped PHP 8.2 | 1,149 / 5,805 and 1,342 / 3,502; passed, no skips |
| `python3 contracts/bin/run-all.py` | All applicable static preservation checks passed; conditional missing legacy option is informational; static fixtures contain no schema/meta payloads, so those gates have nothing to validate here |
| `python3 contracts/tests/redgreen.py` | 42 cases; zero unexpected results |
| `pnpm --dir kl-admin test` | 59 passed; zero failures/skips |
| `pnpm --dir kl-admin notices:verify` | 48 production packages verified |
| `pnpm --dir kl-admin verify:build` | Two committed assets reproduced from source |
| PHP lint / `git diff --check` | 610 tracked PHP files; zero lint failures; diff clean |
| `bin/validate-composer.sh` / `composer audit --locked` | Manifest valid; no security advisories on unchanged lockfile |

The Unit suite also exercises emitted schemas/meta and moved-source contracts; the static harness alone is not evidence of runtime registration. Existing Rollup annotation/chunk-size warnings and a nonfatal Composer cache-permission warning remain. PHP 8.3/8.4 and GitHub Actions were not run: Actions remains disabled under the existing zero-billing policy. Actual site/plugin combinations and founder visual acceptance remain the manual-upload gate.

The tables above map all 107 Knowledge preservation IDs and the MCP inventory to working destinations, verification or explicit inherited limitations. Export is visibly unavailable under #86; License remains informational; a functional Chat is a separate sprint. Chat's layout seam was verified earlier without shipping a dummy composer.

The clean merged commit, deterministic ZIP comparison, archive verification, disposable packaged-WordPress smoke results and ZIP SHA-256 are recorded in parent issue #78 after artifact creation. They must not be inferred from source tests. The [founder checklist](admin-ui-foundation-founder-checklist.md) accompanies that handoff. J will upload the ZIP manually to wickedevolutions.com; no live-site installation, tag or publication is part of this execution.
