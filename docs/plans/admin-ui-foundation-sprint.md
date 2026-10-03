# Sprint plan: unified Mycelium administration foundation

> Historical planning record (18 September 2026). The implementation is merged;
> current acceptance and continuation status are in [Current development state](../development/CURRENT_STATE.md).

Status: execution authorized by J on 18 September 2026, including implementation, tests, independent review, PR merges and a verified founder test ZIP. J will upload the ZIP to wickedevolutions.com. Live-site testing and publication remain at that later gate; the team must not install on a live site, tag or publish now.

Tracking: [sprint issue #78](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/78), [milestone](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/milestone/1), and [planning verification](admin-ui-foundation-verification.md), and [execution evidence](admin-ui-foundation-execution.md).

## Outcome

Give an administrator a coherent, usable Mycelium workspace for existing Knowledge, abilities/permissions and MCP administration. Preserve working behavior, repair the specific defects the audit found, and leave a clear integration point for the later Chat experience.

Source baseline: `origin/main` at `4e99166b4af805d808793354d93cba285e47c2fc`, freshly checked against GitHub. The user checkout at `0844286` contains unrelated uncommitted work and is not a development baseline. Start each implementation branch from the then-current reviewed main; recheck the baseline if it advances.

Current GitHub work: no open PRs when planning began; reuse [#77 notice isolation](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/77). The other existing open issues (#28, #59, #60, #70, #71) concern separate runtime/integration decisions and are not prerequisites for the admin foundation.

## Team: retain the roles, control the cost

| Responsibility | Model / effort | Use |
|---|---|---|
| Principal orchestrator | GPT-6 Astra / high | Scope, sequencing, integration, founder handoff; xhigh only for a named hard decision |
| Independent reviewer | GPT-6 Astra / high | One independent pass per behavioral PR; adversarial depth for permissions, security, persistence and contracts |
| Scoped implementer | GPT-5.6 Terra / high | Normal Vue/PHP implementation within assigned files |
| Test engineer | GPT-5.6 Terra / high | Substantial regression work or integrated verification, not automatically every task |
| Research / source exploration | GPT-5.6 Luna / medium | Narrow questions with specified inputs and outputs |
| Optional small writer | GPT-5.6 Luna / medium | Explicitly scoped copy/docs/isolated CSS via a supported model-selected invocation; not a read-only role repurposed as writer |

No ultra default, new role hierarchy or new orchestration framework. Keep `max_threads=4` and `max_depth=1`. Normally use one implementer and one reviewer; at most two implementation lanes with disjoint ownership. Scope canaries to changed/new/failing required lanes and reuse successful evidence during the task. Do not repeatedly load the full historical vault into each worker.

The repository model mapping is changed in the planning PR. Canonical role IDs and responsibilities remain unchanged. The July Obsidian distribution register is historical evidence, not proof of the new model being active. Append new mapping/runtime/PR evidence there in the normal separately authorized vault-maintenance step; do not rewrite July receipts. Configured, invoked, effective and merged states remain distinct.

## Implementation approach

Use the existing architecture. Extend the current `CockpitShell` and scoped admin assets; extract a tiny shared renderer only if real duplicated markup warrants it. Keep the Knowledge app's Vue 3, Element Plus, Pinia and Router. Keep its existing REST controllers, API client and stores. Keep MCP services and WordPress form handlers; present them in the unified navigation. Do not turn this into a Vue rewrite of OAuth or a new generic admin REST framework.

The new abilities/permissions screen projects `ModuleRegistry` and `PermissionStore`. Add only the required nonce/capability-guarded read/save seam. The store patches at module granularity: within a submitted module, omitted flags become unchecked and omitted overrides are removed. A UI change set must therefore be merged into current complete server-side module flags and overrides before invoking the unchanged store contract. The current whole-catalog MCP save is also unsafe for a filtered/paginated submission: implement a narrowly scoped explicit-change save path, with regression coverage, before introducing that behavior. Preserve old handler compatibility until deliberately retired.

No new data model, database migration, dependencies, event bus, generalized design system or feature-flag platform. Reuse existing components and a small shared token/layout vocabulary. Do not paste the synthetic prototype into product code.

## Work packages and order

Each package gets an issue with the links, exact paths, acceptance criteria and checks below. Each PR should be independently understandable and revertible. Split a package further only when an actual reviewable diff would otherwise mix separate risks.

| Wave | Package | Primary owner | Depends on |
|---|---|---|---|
| 0 | Baseline and team/reference handoff | Principal; Terra for focused verification | Authorized by J; baseline recorded before implementation |
| 1 | Existing #77: notice isolation | Terra implementer | Existing acceptance criteria; coordinate `CockpitShell` ownership |
| 1 | A: shared navigation and shell | Terra implementer | #77 lands first; reuse its screen boundary |
| 2 | B: abilities and permission administration | Terra implementer | A's stable shell/navigation contract |
| 2 | C: Knowledge documents and record access | Terra implementer | A; may run beside B with disjoint files |
| 3 | D: MCP administration and targeted fixes | Terra implementer | A, then B catalog/admin contract handoff |
| 3 | E: Activity, findings and diagnostics | Terra implementer | C's shared document/relationship contracts; may run beside D |
| 4 | Integrated regression and founder review | Test engineer + one Astra reviewer | All accepted slices; no deployment implied |

Implementation issues: [A / #79 — shell](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/79), [B / #80 — permissions](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/80), [C / #81 — Knowledge](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/81), [D / #82 — MCP](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/82), [E / #83 — Activity and diagnostics](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/83). Existing #77 retains its original acceptance criteria.

The shell/router/shared API files have one owner. #77 and A are sequential; no concurrent edits to `CockpitShell.php`. B and D are sequential where they share the catalog or MCP settings seam. C and E do not edit shared stores concurrently. Each issue freezes ownership before writers start. Separate worktrees protect concurrent branches but do not make conflicting ownership safe.

### A — shared navigation and shell

Own `src/Admin/CockpitShell.php`, the shell-facing portions of `src/McpAdapter/Admin/AdapterAdminPage.php`, `includes/knowledge.php`, `kl-admin/src/App.vue`, `components/AppNav.vue`, `router.js`, relevant scoped assets and focused tests.

Deliver one WordPress sidebar, primary Mycelium row and contextual submenus across PHP and Vue pages. Preserve all current admin slugs, hash/deep routes, legacy redirects, back/forward and conditional module availability. Menu visibility must reflect capability; hiding an item does not replace authorization.

Confirm and fix the duplicate MCP render mechanism: equivalent static callbacks with different class-string spelling must not render the same page twice after reparenting. Verify callback execution count in WordPress, not merely the menu array.

Define the Chat companion slot and central-width responsive contract. Verify pinned/hidden/floating/compact states in a development fixture using synthetic content; do not ship an active dummy composer. Preserve the current Chat URL/placeholder until a separately scoped functional phase replaces it. No provider calls or transcript storage changes.

### B — abilities and permissions

Own a small new admin renderer/handler under `src/Admin/`, shared shell integration after A, and relevant tests. Read `src/Core/PermissionStore.php` and `ModuleRegistry`; edit their enforcement logic only for a demonstrated separately reviewed defect. No changes to TurnEngine, OAuth or customer identity.

Provide readable/searchable/filterable/paginated ability exploration, identifiers and schemas on demand, derived module Read/Write/Delete rules and per-ability inherit/block overrides. Do not invent a force-allow override. Show native registry publication, site permission, MCP execution access and OAuth/agent scope as distinct concepts; an Allowed setting is not a guarantee of execution. Absent conditional plugins remain absent cleanly.

Accept explicit UI changes only. The handler reads current server-side state, merges those changes into the complete flags and override set for each affected module, applies explicit block/inherit transitions, then invokes the unchanged `patch_permissions()` contract. Never pass a sparse per-ability/operation change set directly to that module-replacement API. Regression cases must preserve unseen operation flags and blocked sibling abilities **inside the same submitted module**, as well as unsubmitted modules; explicitly selecting Inherit removes only the intended override. This adapter and its tests are prerequisites for filtered/paginated saves. Review shows exact before/after values, cancel/discard is real, and server failure leaves pending edits intact. Nonces and server-side capability checks apply to every mutation. Site and network context must match the existing option scope; a network-admin page alone must not silently grant site-write authority.

### C — Knowledge documents, details, tags and complete records

Own `Documents.vue`, `DocumentDetail.vue`, `Tags.vue`, their existing stores and shared document components. Route additions go through A's owner. Existing Knowledge REST contracts are reused; any actual missing contract becomes a separate bounded change with its own evidence.

Implement the compact Type/Tags/Status/Source/Updated listing, labelled inline quick view and full view. Preserve search, filters, sorting, totals, pagination, cross-page selection and bulk results. Keep all 12 currently creatable types and discoverability of all 18 model types via a real All records browser; unknown future values remain visible. About this site links to the real underlying records. Moving agent/config/job/grant records out of the default library does not remove their existing authorized access or introduce elevated write powers.

Preserve all fields and arbitrary metadata, actual fork/lock semantics, full editing, tags, status, revision author/currentness/restore, linked sessions/findings and WordPress publish/update identity and feedback. Preserve API `expected_version`, per-record bulk conflict results, nullable fields, `tag_ids`, real totals and source values. Source/status/lock/version and publication are separate. A stale save is a conflict to resolve, not an automatic retry over newer data.

Audit defects assigned here: locked controls, revision `changed_by`/`is_current`, revision/history/tag pagination, publish error shown as success, document-level finding resolution, tag title/name mismatch. Export is currently inert: retain its purpose as an explicit disabled/unavailable control and a named later task unless implementing it is separately scoped; do not pretend a download works.

### D — MCP administration, connections and protection

Own the presentation and precise required handler changes in `src/McpAdapter/Admin/` plus scoped assets and tests. Keep existing settings repositories, redactor, OAuth registry and revoke service as functional owners. Shared ability explorer writes/ownership are handed over explicitly after B.

Integrate MCP access into the shared ability experience, Connections into client/activity/diagnostics screens, Data protection into Abilities and trusted-proxy settings into Settings → Network. Preserve direct legacy URLs and the informational license state. Avoid duplicate catalogs and uncontrolled nested navigation.

Retain keyword/default/custom/removed states, both exemption groups, restore-defaults scope, always-on secret filtering, payment/contact shared master behavior and the exact client revoke cascade. Restore/revoke/weakening controls explain their impact and use the current guarded services. Show latest-token scope/expiry as a limited summary; registration alone is not authorization. Recent connection activity is a 25-event buffer, not complete history. Header diagnostics are passive evidence, not a test that ran.

Fix the omitted-checkbox master-toggle bug and false-success validation feedback with focused tests. Before searchable/paginated MCP saving, add an explicit-change patch path and prove unseen access settings survive. Resolve the site/network UI/handler mismatch without widening authority; if a context is unsupported, show a truthful read-only/unavailable state instead of a broken Save. Preserve redaction exceptions and no secrets in markup/logs.

### E — Activity, findings, Overview and diagnostics

Own `Sessions.vue`, `Observations.vue`, `Activity.vue`, `Dashboard.vue` and their stores. Reuse C's relationship components/contracts. Map all existing dashboard aggregates and feeds to either Overview or real Diagnostics before moving them; keep original count definitions and privacy-safe fields.

Preserve Sessions fields and expanded summaries; Findings filters, descriptions, severity/category/status, resolution notes and bulk actions; Activity's execution, boundary and combined modes, full evidence, filters/sorts and independent server pagination. These Sessions are work summaries, not Chat conversations.

Fix session time filter → REST `since`, Findings “All” → explicit `all`, ignored bulk partial failures and dashboard/timeline errors masked as empty/zero. Relationship links actually select/filter the right document/session/finding. Raw metadata remains inspectable with escaping and redaction; truncated IP/hash fields retain their meaning. No invented reopen/lifecycle write contract based on sample-only controls.

## Compatibility and preservation gate

[Knowledge preservation](../design/admin-ui-2026-09-18/knowledge-preservation.md) is the source inventory: all 107 rows must have a new destination and verification evidence, or a named existing defect with an explicit disposition. A missing prototype control is not permission to remove working functionality. Track evidence in the relevant issue checklist rather than inventing a new tracking system.

[MCP functionality](../design/admin-ui-2026-09-18/mcp-functionality.md) is the corresponding retained-behavior list. In particular, preserve capability/nonce checks, OAuth scopes/revocation, secret filtering, trusted-proxy semantics and the difference between discovery and execution access.

No changes to ability slugs, public schemas, Knowledge table names/routes, OAuth grants/tokens or the `scope -> approval -> execute` ordering. `contracts/fixtures/` remains the do-not-break boundary. Hidden technical data must still have a usable route; no placeholder substitutes for a real metadata/record view.

## Verification and baseline

Before product work, record the clean commit, available PHP/WordPress/Node/pnpm environment and current targeted failures. Existing historical green test counts are context, not new evidence. Reproduce the audited UI defects before fixing them. Do not alter dependencies or enable paid CI merely to run the sprint.

Per PR, run the smallest relevant regression first and affected existing tests. Meaningful behavior tests cover request parameters, permission denials, explicit-change saves, conflict/partial failure and routing. Avoid implementation-mirroring snapshots or a new browser-test framework solely for this sprint; use the available browser harness for rendered QA.

| Change | Required evidence |
|---|---|
| Planning/model config only | TOML parse, worker-focused tests, changed reviewer availability, independent proportionality review, diff/link checks |
| Shell / #77 | CockpitShell/adapter admin tests; owned/non-owned screen, single/network and exactly-once callback evidence; browser keyboard/layout/notice QA |
| Knowledge UI | Existing JS contracts/tests, affected Knowledge PHP REST tests, `notices:verify`, regenerated committed admin assets and `verify:build`; real form/filter/paging/conflict journeys |
| Permissions / MCP mutation seam | PermissionStore/reporting tests and affected adapter tests, denied capabilities/nonces, unseen settings preservation, explicit review, service read-back and rollback checks |
| Final integrated product | Full Unit + Adapter + preserved-contract/red-green suites, frontend tests/notices/build verification, PHP lint/schema checks applicable to the diff, deterministic ZIP verification and disposable WordPress smoke |

Final commands, run on the integrated implementation candidate rather than this planning-only PR:

```bash
vendor/bin/phpunit --testsuite Unit
vendor/bin/phpunit -c phpunit-adapter.xml.dist
python3 contracts/bin/run-all.py
python3 contracts/tests/redgreen.py
pnpm --dir kl-admin test
pnpm --dir kl-admin notices:verify
pnpm --dir kl-admin verify:build
bin/build-plugin-zip.sh build/mycelium.zip
bin/verify-plugin-zip.sh build/mycelium.zip
bin/wordpress-package-smoke.sh build/mycelium.zip
```

Build twice and compare SHA-256 when preparing the founder-test candidate. Include committed `admin/kl` build output only through the repository's existing frontend build process. Run Composer validation/audit only when dependencies or PHP packaging integrity are touched. Record warnings, skipped/inaccessible checks and any PHP-version matrix not locally available.

Actions is disabled under the zero-billing policy (rechecked 2026-09-18). Attach commit-attributed local results to each PR and final issue; missing GitHub checks do not mean green. One Astra reviewer may cover both correctness and adversarial criteria in #77; duplicate agents are not required for duplicate labels. Unresolved security/compatibility findings block merge.

Browser journeys include: one shell per owned page, notices unchanged elsewhere, deep links/back/forward, document quick/full views and metadata, create/edit/fork/restore/publish, paginated bulk partial failure, site-rule and MCP saves without unseen changes, protection feedback, passive connection diagnostics and client revoke on a disposable fixture. Check keyboard/focus/labels/contrast plus 320px and desktop widths, expanded/collapsed WordPress menu and the reserved pinned Chat column. Exercise absent Fluent/MCP module and permission-denied states.

## Rollout and rollback

Keep existing page slugs/routes and services working during each slice. Develop in isolated worktrees; use disposable WordPress for mutation tests. J has authorized sprint PR merges; merge each slice after passing its verification and independent review. No schema/data conversion means a focused commit can be reverted, dependent slices reverted in reverse order and committed assets rebuilt from the matching source. Reversion does not undo operator changes; avoid data-changing migrations and maintain a pre-install backup for any later staging test.

A failed request may have partially completed: read back state before retrying. Never replay uncertain publish/revoke/bulk writes blindly. Deliver the verified ZIP to J only. Do not change helenawillow.com or wickedevolutions.com, install on a live site, publicly distribute the ZIP, deploy, tag, or release under the current sprint authority. Before any later approved staging install, record the actual deployed build hash; the shared `0.2.0-dev.6` label is insufficient.

## Done means

- All existing working views/actions/metadata have a mapped, usable destination and evidence; identified fixes have passing regressions or explicit agreed deferral.
- Admin foundation and permission/MCP flows are usable without shell/MCP access to configure the UI itself.
- No unreviewed contract, security, data or navigation regression; all applicable checks and review findings are accounted for.
- J receives the integrated design/behavior demo, exact commit, local gate results, package evidence and known limitations for their manual ZIP upload and live-test gate before any publication.
- Chat's future placement is supported by the shell without claiming a live conversational product.

## Deferred to a separate Chat phase

Durable conversation history and replay semantics; document-context payloads and authority; agent/model/provider settings UI; prompt sending/streaming; approvals and review of generated changes; session lifecycle, budget and uncertain-completion recovery. The current prototype is the placement reference, not a specification that these backend contracts already exist.

## References

- [Current design package](../design/admin-ui-2026-09-18/README.md)
- [Team runbook](../development/AI_TEAM_OPERATING_MODEL.md)
- [Notice isolation #77](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/77)
- [Original team setup #46](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/46)
- [Official Codex project config](https://learn.chatgpt.com/docs/config-file/config-reference) and [custom agent fields](https://learn.chatgpt.com/docs/agent-configuration/subagents#custom-agent-file-schema)

The model selection above is a task-specific allocation, not a claim about measured token prices or guaranteed savings. The existing Terra/Luna mappings already do most of the cost control; the revision supplies the missing principal default and updates the reviewer.
