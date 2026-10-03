# Sticky admin navigation — 20 September 2026

> Historical implementation and verification record. The implementation is merged; current package and acceptance status are in [Current development state](../development/CURRENT_STATE.md).

Follow-up to J's browser annotation under [#95](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/95#issuecomment-5750903460): keep both the Mycelium primary menu and contextual submenu visible while the main page scrolls beneath them. The reported screen is AI Connections / Clients; the shared behavior also applies to native Abilities/Permissions/MCP and Vue Knowledge/Activity/Settings. Dashboard has no contextual submenu.

J subsequently instructed **“Wait with the zip.”** Packaging, installation and release are deferred. This work is limited to implementation and verification in the existing local development environment. #95 and #78 remain open for founder acceptance.

## Baseline

On the disposable WordPress 6.9.4/PHP 8.2 site at `127.0.0.1:8795`, both navigation rows were static. At scroll position 1440 in Abilities, the primary header was at y=-1408 and the contextual row at y=-1353. Knowledge used the same static primary header plus a static Vue contextual row. The WordPress toolbar remained fixed at y=0–32 on desktop.

## Implementation

The shared primary header and native/Vue contextual rows use ordinary `position: sticky`. Small `ResizeObserver` measurements supply the actual wrapping row heights. The native helper owns the primary/native rows; the Vue component owns its own contextual row through route changes. WordPress toolbar offsets follow its existing desktop/tablet/phone breakpoints. Native inspectors include their padding in the available viewport height and stay below both rows. Anchored/focused elements receive scoped scroll clearance.

Menu contents, document scrolling, companion grid, data paths, permissions and backend behavior are unchanged. Version `0.2.0-dev.11` invalidates caches for the changed assets; this does not represent a built ZIP or release. The existing frontend contract test's DOM stub now supplies `querySelector`; its behavioral assertions are unchanged.

## Verification

- PHP 8.5.0: `vendor/bin/phpunit --testsuite Unit` — 1,167 tests / 6,088 assertions passed.
- PHP 8.5.0: `vendor/bin/phpunit -c phpunit-adapter.xml.dist` — 1,354 tests / 3,584 assertions passed.
- `python3 contracts/bin/run-all.py` — passed; the pre-existing static-inventory meta-placement check reports its documented skip.
- `python3 contracts/tests/redgreen.py` — 42 cases, zero unexpected results.

- `pnpm --dir kl-admin test` — 77 passed, zero failures/skips. The initial run exposed an incomplete existing DOM stub; the stub was corrected before this final result.
- `pnpm --dir kl-admin notices:verify` — verified 48 production packages.
- `pnpm --dir kl-admin build` and `pnpm --dir kl-admin verify:build` — successful; both committed generated assets reproduced. Two existing dependency comment-annotation warnings remain.
- `node --check src/Admin/assets/cockpit-shell.js`, `php -l mycelium.php`, `git diff --check` — passed.

The principal used a separate Codex browser tab on the local WordPress site, with actual document scrolling and synthetic records. Browser zoom means configured viewport dimensions differ from the effective CSS sizes below; measurements use `innerWidth`/`innerHeight`, not the requested sizes.

| Browser check | Observed result |
|---|---|
| Native Abilities, 1066×750 CSS pixels, dark | At scroll y=1228, primary row remains at y≈32–87 and submenu at y≈87–126. Content scrolls underneath. |
| Ability inspector at the same viewport | Stays below navigation at y≈142; its border-box ends at y≈734, inside the viewport. An initial padding-related overflow was corrected and rechecked. |
| WordPress rail expanded/collapsed | Both navigation rows retain their stack; the normal rail toggle still works. |
| Knowledge/Documents, desktop | Primary and Vue submenu stay at y≈32–87 and y≈87–129 while rows scroll. |
| Tablet, 733×750 | WordPress toolbar stays fixed at 46px; wrapped primary row is measured at ≈89px, with submenu directly beneath it. |
| Phone, 520×750, light | WordPress toolbar scrolls away; Mycelium primary sticks at y=0, submenu at y≈89. |
| Wrapped Settings/All records, 390×750 | Primary grows to ≈122px and contextual row to ≈115px. Both remain visible and ordered at scroll y=883; hash navigation remains usable. |
| AI Connections/Clients, 1280×900, light | Primary/submenu remain visible during scroll; client inspector, close link and lower action remain reachable and inside the viewport. No revoke action executed. |
| Keyboard navigation | From the scrolled Documents screen, Shift+Tab from Search focuses New document at y≈174, below the submenu ending at y=129. |

Screenshots were inspected inline in the task. Local browser appearance/WordPress rail state were restored and viewport overrides reset. A localhost-only MU helper makes this disposable development site's edited Mycelium assets use modification-time query parameters; it is outside the repository/package. The live community site was not modified.

The existing file-URL Chat layout fixture could not be opened because browser URL policy blocked it; no workaround was used. Its pinned grid is unchanged and was covered by independent source review, but no fresh browser verdict is claimed for that fixture. Current Chat remains disabled. No package/installation tests were run because J explicitly deferred the ZIP; PHP 8.2–8.4 and the live WordPress 7.1.1 site were not rerun for this layout change.

## Team and review

The existing prompt-prefixed role adapter invoked Terra/high for implementation and Astra/high for independent review (`native_custom_role=false`). Terra stopped when the principal's separately owned review document appeared; the principal completed integration, the height-ownership correction, inspector sizing, cache version and validation. No user approval was needed for that disjoint documentation file.

Independent source verdict: **ready for founder review**, no blocking findings. The reviewer checked the entire source diff, surrounding shell rendering, toolbar offsets, wrapped-row observation, Vue lifecycle, inspector sizing, stacking, theme opacity and unchanged data/permission contracts. It independently passed all 77 frontend tests, notices, JavaScript syntax and a read-only production asset reproduction. Its verdict does not claim browser or founder approval; browser evidence above is principal-owned.

PR/merge identifiers are recorded on GitHub. #95 and #78 stay open for J's live acceptance. No ZIP, production deployment or public release accompanies this follow-up.
