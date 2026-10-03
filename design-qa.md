# Mycelium admin design correction — founder review candidate

> Historical founder-review candidate. The implementation is merged; current acceptance and continuation status are in [Current development state](docs/development/CURRENT_STATE.md).

Issue [#95](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/95), PR [#96](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/pull/96), development version `0.2.0-dev.8`.

**Result: ready for founder review.** The previous first slice was incomplete. Native screens, a proper Settings landing and Agent resources are now implemented. This report is not J’s acceptance or a public release.

## Reference and evidence

- Current rendered guide: [published Mycelium prototype](https://mycelium-admin-unified.wickedevolutions.chatgpt.site/), left unchanged. The earlier URL-policy limitation no longer prevents comparison with this published page.
- Later Knowledge refinements remain authoritative: [Concept 05 source](docs/design/admin-ui-2026-09-18/prototype.html). Compact colored Type/Tags/Status/Source/Updated columns, inline quick views and full metadata/history remain beyond the older published sample.
- Actual runtime: disposable WordPress 6.9.4, PHP 8.2, MariaDB 11.4, localhost:8795, synthetic documents, sessions, findings and OAuth clients; worktree mounted read-only into WordPress.
- Parent comparisons: desktop 1280×900; about 692px matched center width using an 868px reference host and 707px actual viewport; light/dark. The reference has a fixed 736px outer iframe, so browser widths alone are not equivalent. Earlier document checks include 390×844 and the collapsed WordPress menu.
- Screenshots are inline in the Codex task. The browser API returned no image-file paths; no local screenshot files or pixel-diff score are claimed.

## Independent verdicts

**Functional preservation: ready for founder review.** Separate Astra/high source review found four regressions and confirmed their correction: consent-age warnings, Exceptions post-save navigation, editable-copy context and reserved width without an inspector. Final source review also checked callback-address projection and focus behavior. Its final client-hover contrast finding is corrected to the readable accent-text token.

**Visual fidelity: ready for founder review, bounded pass.** A separate Astra/high reviewer with browser access reported no P1/P2 visual, readability, ordering or navigation defects. It viewed these actual states:

- Abilities: light desktop list; dark Activate Plugin inspector with policy and schemas.
- Permissions: dark desktop Module defaults.
- Data Protection: dark desktop and 707px narrow contact rules.
- Settings General and Network: dark 707px; proxy off, Cloudflare preset.
- Agent resources: dark 707px Agents list and Concierge full Content/Metadata; light Metadata.

Reference screenshots inspected: Permissions, Abilities/List content inspector, Data Protection, Network and Agent resources. The reviewer found the inline right inspectors readable and usable, with real policy/resource controls fitting the hierarchy. This independent collaboration invocation applied the configured reviewer’s role text because the CLI adapter lacked browser tools; it was not native exact custom-role dispatch. It made no code changes or policy saves and closed only its own tabs.

## Parent interaction checks

| Surface | Observed result |
|---|---|
| Shell / Dashboard | Five WordPress shortcuts; horizontal navigation; Continue working / Recent work / Needs attention / Administration; genuine session/finding records and Agent resources entry. |
| Abilities | Real Site/MCP states, filters and counts, complete schemas, filtered editor links; desktop/narrow inspectors; Close returns focus. |
| Permissions | A staged Content Write restriction survives switching from module defaults to refinements; review lists it correctly; discard restores saved state. No browser policy save. |
| MCP access | Selected two abilities, staged bulk Block MCP, reviewed exactly those changes, discarded them. Conditional-save/error/conflict tests pass. |
| Protection / Network | Secrets remain always on. Both configurable groups, keyword disclosure, rule filters, custom keywords, exceptions and payment warning remain. Network preview/cancel tested without saving; reset and invalid drafts have executable tests. |
| Connections | Full-width unselected list; right inspector for real synthetic registered/current/expired clients; requested/granted scopes, expiry caveat and actual callback URI; close/Escape restores focus. |
| Knowledge | Compact columns, colored types and long title; inline course quick view with content and complete nested metadata including zero/false/null. Full view retains all five sections and edit/property/WordPress actions. Properties drawer and focus return; All records → full document keeps its scoped back destination. |
| Activity | Work history first; inline session ID, timestamps, model, duration, summary, modified documents and next step. Findings retain filters/actions; execution log retains ability/boundary/combined modes. Empty evidence is honest. |
| Settings / Resources | Appearance synchronizes with toolbar; Diagnostics is a separate view with retained disclosures; real agents/skills and locked detail/metadata/history. Scalar queries, paging, retry, stale responses and copy context have regression coverage. |

Actual WordPress menu-hook/notice checks pass for all six owned slugs, including the hidden Knowledge hook; unauthorized renderers emit no protected output. An older disposable probe assumed the previous parent hook and was corrected before rerunning. The design-network volume did not contain WordPress, so full multisite installation was not tested; its empty temporary volume was removed. Site/network restrictions remain covered by unit suites.

## Deliberate differences and limits

- Real rows, counts, dates and metadata differ from sample data. No fake metrics, consent state or agent runtime.
- Dashboard/AI Connections follow J’s naming. Settings General exposes the existing appearance preference; Agent resources groups existing agent/skill/config records.
- WordPress Dashicons avoid another dependency. Later Knowledge badge colors remain. Exact glyph/pixel equivalence is not claimed.
- Native inspectors use a real desktop right column and stack narrowly. Knowledge quick views stay beneath rows; document properties/publication use the existing drawer.
- MCP bulk access remains in its guarded editor reached from Explorer; Permissions uses internal defaults/refinements tabs. No new top-level category or parallel save mechanism.
- Functional Chat remains a later phase. Production says “Chat planned.” Its docking seam and development fixture remain. Browser security policy blocked the local fixture file during final review; no alternate URL/browser workaround was used. Automated layout-state tests pass; a newly rendered Chat-fixture check is not claimed.

## Checks and handoff

Full suites on **PHP 8.2 and 8.5** pass: 1,161 unit tests / 5,985 assertions; 1,352 adapter tests / 3,549 assertions. Frontend: 66 passed, zero failed/skipped. Contracts pass; 42 red/green cases behave as expected. Notices, generated-asset reproducibility, PHP/JS syntax and diff checks pass. See [completion evidence](docs/reviews/admin-design-completion-2026-09-20.md).

GitHub Actions is disabled (`enabled:false`); no hosted green run is claimed and that setting was not changed. Exact commit/ZIP hash, deterministic comparison and WordPress MCP/OAuth package-smoke outcome are recorded on PR #96 before handoff. J retains manual upload, live visual/functional acceptance and later publication. Issues #95 and #78 stay open until acceptance.
