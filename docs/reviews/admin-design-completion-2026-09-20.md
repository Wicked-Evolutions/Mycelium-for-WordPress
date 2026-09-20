# Admin design completion — issue #95

J's current instruction is to finish the agreed design, including the native Abilities, Permissions, MCP access, Data Protection and Network screens, correct Settings, and restore the missing Agents view. The previous commit `9762e36a964d46103a45db599fa4a9ceb823167f` was a partial pass, not a completed design. Its draft PR is [#96](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/pull/96).

## Reference and scope

- Current visual guide: [published Mycelium prototype](https://mycelium-admin-unified.wickedevolutions.chatgpt.site/), captured in the in-app browser on 20 September. The published artifact remains unchanged.
- Preserve J's later compact Knowledge columns, colored type badges, inline quick views, complete full views and metadata. The published Concept 03 Knowledge example predates these; do not remove the later behavior to match its simpler sample.
- Dashboard and AI Connections names are J's amendments. Functional Chat remains the separately planned phase; preserve its docking seam, without a fake composer.
- Settings should open an actual settings entry page, with the existing appearance preference and understandable configuration destinations. Diagnostics is a named subsection, not the Settings landing screen.
- Agent resources uses existing stored agent/skill/configuration documents and their existing edit/lock/version behavior. This is a navigation/presentation addition, not a new agent runtime or schema.

## Ownership and verification

Two scoped Terra/high implementation lanes use the repository's prompt-prefixed role adapter: (1) AbilityExplorer and its assets/tests, including shared native contextual links; (2) existing MCP admin templates/assets/tests. The principal owns shell integration, Vue Settings/Agent resources/remaining presentation, documentation, actual browser comparison and combined verification. Concurrent writers have disjoint files; no additional framework, dependency, endpoint or state schema is planned. A separate Astra/high reviewer checks the combined diff, contract preservation and proportionality.

## Screen completion checklist

| Surface | Required result | Status |
|---|---|---|
| Shared shell | Coherent tokens/theme and selected navigation across Vue/PHP; native white fallback removed; real WordPress sidebar | Implemented; desktop/narrow and light/dark checked |
| Dashboard | Continue working, Recent work, Needs attention, Administration; concise real content | Implemented; actual synthetic session/finding and Agent resources link checked |
| Knowledge | Compact library, colored types, tags/status/source/updated; quick/full view and metadata; About this site/Tags/All records | Existing later refinements retained; scoped full-view/back links corrected |
| Abilities | Compact table with true site/MCP states; filters/paging; right inspector and schemas | Implemented; desktop right inspector, narrow stacked inspector, close/focus and filtered control links checked |
| Permissions | Module defaults table and exceptions; preserved draft/review/discard/guarded save | Implemented; draft survives navigation between defaults and refinements; review/discard checked without saving policy |
| MCP access | Preserved legacy/bulk editor reached from Explorer; no extra contextual nav tab | Implemented; two selected abilities, block draft, exact review and discard checked without saving policy |
| Data Protection | Permanent secrets, configurable filtering, internal rules/exceptions tabs; preserved precise guarded controls | Implemented; both themes, rule categories, exception controls and payment confirmation remain available |
| AI Connections | Compact client list/right inspector; requested/granted scopes, token limitations/revoke; activity/diagnostics | Implemented; local synthetic registered/current/expired clients; actual callback address and close/focus checked |
| Activity | Work history / Findings / Ability events, inline details, filters/paging/complete evidence | Existing views retained; Work history is the primary entry; source-mode controls remain in Ability events |
| Settings | Settings landing, Network, Agent resources, Diagnostics, All records, License; coherent active links | Implemented; actual appearance setting synchronizes with toolbar; Network review/discard and Diagnostics disclosures checked |
| Agent resources | Real agent/skill/configuration records with inspection and existing detail/edit actions | Implemented; bundled agents and skills loaded; locked agent content, full metadata, history tabs and back destination checked |

## Initial observed gaps

Captured the five local URLs supplied by J. Abilities and MCP pages still display the inherited white WordPress tables and long form sections; Permissions shows a multi-column checkbox grid. Native secondary navigation uses filled tabs, includes an extra MCP access item, and Settings omits Agent resources/All records. Settings opens technical Diagnostics. The MCP access and Network routes highlight AI Connections in WordPress even when another primary area is selected.

The reference has a fixed-width visualization frame (736px outer iframe at desktop), with about 690px app content after its sample WordPress rail. Comparisons must account for that frame and match the available center width/theme/state, not confuse its surrounding canvas with application spacing. Browser screenshot evidence is captured in this task; the browser API does not currently expose an image file export path. Do not invent local screenshot paths or treat source inspection/tests as rendered visual acceptance.

## Implementation decisions

- The same shell tokens style native PHP and Vue; no second sidebar, new dependency, schema, API, state framework or docking manager was added. The existing chat layout seam and development fixture remain; the production utility says “Chat planned.”
- Explorer inspects the registered abilities and separate site/MCP states. Its inspector opens the existing Permissions or MCP access editor filtered to the selected ability. MCP bulk writes retain the existing guarded editor rather than introducing another save path. Module defaults and individual refinements have internal tabs so the real module catalog does not push refinements beneath a long page. Draft persistence carries edits between these tabs.
- Network uses the existing trusted-proxy state, source choices, validation and POST handler. A small native dialog previews the draft before submission; discard resets controls. Permanent secret filtering and payment-warning confirmation remain intact.
- Agent resources queries the existing scalar `doc_type` API for agent, skill and config records. It uses existing full document detail, locks, version checks and editable-copy actions. Requests reject late responses, and a copied record retains its validated Settings/Knowledge entry context.
- The client list's existing database projection now includes `redirect_uris`, a stored non-secret field needed by the inspector. No credential columns were added. Browser testing with actual local registration records caught the earlier missing-field display.
- Version `0.2.0-dev.8` identifies this development candidate and changes asset URLs for browsers upgrading from dev.7. It is not a public release or tag.
- The published guide labels Activity's human record list “Work history.” That label and “Ability events” now distinguish sessions from technical execution evidence; internal routes and all original modes remain.

## Independent review

The separate Astra/high source review identified four regressions: lost consent-age warnings, loss of the Exceptions destination after saving, copied documents losing their resource context, and reserved inspector width without an inspector. All four were corrected and independently rechecked. Focused reviewer checks: 36 adapter tests/107 assertions and 51 frontend tests, zero failures/skips. A final delta review checked the callback-address projection, focus behavior and version declarations; it found a client-name hover contrast defect, corrected to the theme's readable accent-text token.

The CLI role adapter lacks browser tools, so it did not claim a visual pass. A separate collaboration invocation of Astra/high, with the same reviewer role text and no implementation authorship, supplied the browser comparison. This is a recorded substitute for the missing CLI browser capability, not native exact custom-role dispatch. It found no P1/P2 visual or navigation defects in the six inspected screen families and returned **ready for founder review**. Its exact states and limits are recorded in `design-qa.md`.

## Combined checks

| Command | Result |
|---|---|
| `vendor/bin/phpunit --testsuite Unit` | 1,161 passed; 5,985 assertions on both PHP 8.2 and 8.5 |
| `vendor/bin/phpunit -c phpunit-adapter.xml.dist` | 1,352 passed; 3,549 assertions on both PHP 8.2 and 8.5 |
| `python3 contracts/bin/run-all.py` | All harness checks passed; frozen fixtures unchanged |
| `python3 contracts/tests/redgreen.py` | 42 cases; 0 unexpected results |
| `pnpm --dir kl-admin test` | 66 passed; 0 failed/skipped |
| `pnpm --dir kl-admin build` | Passed; existing third-party annotation warnings only |
| `pnpm --dir kl-admin verify:build` | Both tracked assets match a clean source build |
| `pnpm --dir kl-admin notices:verify` | Notices for 48 production packages verified |
| Changed PHP lint, native JS syntax, `git diff --check` | Passed |

Runtime checks use disposable WordPress 6.9.4/PHP 8.2/MariaDB 11.4 at localhost:8795, with synthetic records and discarded local token credentials. The guide's fixed frame and actual WordPress rail differ: matched comparisons used about 692px center width (868px reference host; 707px actual viewport), with additional actual desktop checks at 1280×900. Earlier full-document checks include 390×844 and the WordPress menu collapsed. Screenshot evidence is inline in the task; no image-file paths are claimed.

Founder ZIP creation, deterministic verification and package smoke are recorded on PR #96 after committing the final candidate. GitHub Actions is disabled for the repository; no hosted CI pass is claimed and its setting was not changed. Source tests do not replace package checks or J's visual/live acceptance. Issues #95 and #78 stay open through founder acceptance. No live WordPress changes, remote OAuth reauthorization, public plugin release or tag are part of this correction.
