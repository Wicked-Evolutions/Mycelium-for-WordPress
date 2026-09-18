> Archived design evidence, copied 2026-09-18. See [the sprint plan](../../plans/admin-ui-foundation-sprint.md) for current scope and [the design brief](README.md) for the latest Chat placement. Historical prototype gaps are not approved feature removals.

# MCP Adapter source functionality audit

Date: 2026-09-17. Source: clean detached worktree `/Users/wicked/dev/worktrees/mycelium-issue-60`, HEAD `4e99166b4af805d808793354d93cba285e47c2fc`. Read `AGENTS.md`; inspected status, branch, HEAD and worktrees. This is a read-only code audit and design input. No production forms, settings, clients, tokens or deployments were changed. No application tests were run for this research-only task. The principal session owns authenticated browser evidence and screenshots in the companion report.

## Central distinction

The adapter's Enabled checkbox controls permission to **execute through MCP**, not discovery visibility. Disabled abilities remain visible to AI clients and return an `ability_disabled` error. The current prototype's Exposed / Hidden labels therefore misstate the implemented setting. Use **MCP access: Allowed / Blocked**, separate from Mycelium site/module permissions and registry publication/discovery status.

Evidence: [UI description](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Admin/Tabs/AbilitiesTab.php#L236), [execution gate](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Handlers/Tools/ToolsHandler.php#L336), [metadata annotation](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Domain/Utils/McpAnnotationMapper.php#L141). The same adapter setting is enforced in tool calls, resource reads, prompt execution and the execute-ability meta-tool. WordPress capabilities and the other applicable Mycelium/OAuth gates still narrow access; an Allowed adapter setting is not a guarantee that any particular user or client can run it.

## Current feature map

| Area | Current implementation | Design implication |
|---|---|---|
| Navigation | Three top tabs: Abilities, Safety, Connected Bridges. Abilities adds a second Abilities/License tab row. Default is Abilities. | Consolidate into Mycelium navigation; avoid duplicate Abilities headings and nested tab bars. |
| Catalog | Reads registered MCP-public abilities, groups by Read/Write/Delete, displays checkbox, raw slug, description and category. No search, pagination, sort, category filter, select-all or contextual bulk action in this admin page. | One searchable, filterable catalog with readable labels; details drawer for description, identifiers, schemas and access explanation. |
| Ability saving | One whole-form submission. Every currently public ability is saved enabled if its name is submitted, disabled otherwise. Persistent option: `mcp_adapter_ability_settings`. Save is verified by rereading storage. Failure shows a specific error. | Stage changes, show exact review, save/cancel. Pagination/filtering must not submit only visible rows into this existing whole-catalog handler: omitted abilities become blocked. |
| Classification | Explicit permission annotation takes precedence; otherwise readonly becomes read, destructive becomes delete, nonreadonly/nondestructive becomes write; absent annotations default read. | Derive operation from source metadata rather than ability names. |
| License | Mycelium currently lacks the license-manager class. License renders an informational deferred notice; stale actions no-op. | Secondary informational product status; do not portray activation as functional today. |
| Response filtering | Master control governs contact/personal and payment identifier filtering. Secrets remain filtered unconditionally. | Use plain labels, such as Data protection, with permanently locked Secrets and understandable configurable groups. |
| Keywords | Secrets list is read-only. Payment/default removal asks confirmation; contact/default removal does not. Add custom keyword to either configurable group, remove custom, individually restore removed defaults. Restore defaults clears custom additions and removed-default lists for both configurable groups. | Searchable compact rules list with protection type and Default/Custom/Removed status. Preserve proportional confirmation for weakening. |
| Ability exemptions | Two entire catalog tables, contact and payment, each row posting immediately. Payment exemption asks confirmation; contact does not. Secrets cannot be exempted. | Show existing exceptions first. Add exception opens a searchable ability picker and protection-category fields. Avoid printing the catalog twice. |
| Trusted proxy | Enable switch, Cloudflare preset or custom IP/CIDR list. Controls rate limiter client-IP detection. | Advanced Network section; validate fields and expose meaningful saved state. |
| OAuth connections | First 100 nonrevoked registered clients. Shows latest nonrevoked token's user/scopes/last-used/expiry, last consent age and warning near reconsent deadline. Registration itself does not prove authorization completed. | Compact connection rows with carefully derived Registered / Authorized / Expired / Needs reauthorization states. Human scope labels; raw strings available in detail. |
| Revoke | Confirmation then transactional cascade invalidates access tokens, refresh tokens, authorization codes and client registration. Explicit failure path. | Revoke access with client-specific impact; do not add a fake pause or editable grant controls as implemented capabilities. |
| OAuth activity | Latest 25 allowlisted events in an option-backed ring buffer, displayed newest first. Not exhaustive history or an ability-execution audit trail. | Readable recent connection activity, translated event names with technical details available. |
| Header diagnostic | Passive observations of recent requests, with detected/missing/mixed/unknown status and hosting guide on warning. No on-demand test action. | Connection health status with observed context; do not claim a test ran when displaying historic evidence. |

### Source anchors

- [Tab definitions](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Admin/AdapterAdminPage.php#L229)
- [Whole-catalog save](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Admin/Tabs/AbilitiesTab.php#L83)
- [Operation classification](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Admin/PermissionManager.php#L70)
- [Fail-closed enabled state](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Admin/PermissionManager.php#L107)
- [Verified persistence](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Admin/PermissionManager.php#L221)
- [Deferred license](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Admin/Tabs/AbilitiesTab.php#L298)
- [Filtering master control](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Admin/Tabs/SafetyTab.php#L127)
- [Keyword management](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Admin/Tabs/SafetyTab.php#L180)
- [Per-ability exemptions](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Admin/Tabs/SafetyTab.php#L317)
- [Trusted proxy control](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Admin/Tabs/SafetyTab.php#L401)
- [Restore-defaults scope](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Settings/SafetySettingsRepository.php#L356)
- [Connection listing](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Admin/Tabs/ConnectedBridgesTab.php#L66)
- [Token summary query](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Admin/Tabs/ConnectedBridgesTab.php#L415)
- [Transactional revocation](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Auth/OAuth/ClientRegistry.php#L330)
- [25-entry activity buffer](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Admin/Bridges/BoundaryAuditBuffer.php#L33)
- [Header observation projection](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Admin/Bridges/AuthHeaderProbe.php#L78)

## Behavior traps and design constraints

1. **Source-level master-toggle defect:** an unchecked checkbox is omitted by an ordinary HTML form, but [the handler](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Admin/Tabs/SafetyTab.php#L457) defaults an absent `mcp_master_enabled` to true. The form has no hidden false value. Turning off filtering through the current form therefore appears ineffective. This is source evidence, not a live-write test.
2. **Misleading success presentation:** all Safety handlers [redirect with updated=1](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Admin/Tabs/SafetyTab.php#L88), including validation refusals, and the renderer uses a green success notice. The design must distinguish saved, unchanged and rejected changes.
3. **Latest-token summary is incomplete:** the connection query filters revoked tokens but not expiry, then selects the latest created row. User/scopes are a summary, not a complete client/user grant inventory. Also, `ClientRegistry::list_active()` means nonrevoked registrations, not proven active authorized sessions.
4. **Scope umbrellas have limited coverage:** `abilities:read/write/delete` do not imply sensitive settings/users/filesystem/etc. or Fluent suite permissions. Human summaries must preserve explicit-grant semantics. [ScopeRegistry](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Auth/OAuth/ScopeRegistry.php#L39).
5. **Redaction is not a universal privacy guarantee:** the response boundary applies structured field-key matching and specific secret/payment patterns. Email-family names get additional matching; arbitrary free text does not receive universal PII scrubbing. Do not label the control All personal data protected. [ResponseRedactor](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Infrastructure/Redaction/ResponseRedactor.php#L10).
6. **Network capability mismatch:** the outer page permits network admins via `manage_network_options`, while Abilities and Safety save handlers specifically require `manage_options`. Account for network contexts when implementation begins.
7. **Discovery counts differ from the whole native registry:** the discover-abilities meta-tool lists MCP-public tool-type abilities, with category/search/annotation filters and pagination. Its total is not the total of every native ability. [DiscoverAbilitiesAbility](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Abilities/DiscoverAbilitiesAbility.php#L169).

## Duplicate render investigation

The principal session reported live DOM evidence of two fully visible `.wrap` children, each containing a 1,514-checkbox Abilities form: 763 read, 583 write, 168 delete. It also reported no search/filter/select controls and no programmatically named checkbox among 3,028 checkboxes. Those are browser observations supplied by the principal, not separately reproduced by this source-audit worker. The companion report should carry screenshots and the final observed counts.

There is a specific source-backed explanation for duplicate rendering within Mycelium itself:

1. [AdapterAdminPage::add_menu_page](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/McpAdapter/Admin/AdapterAdminPage.php#L64) registers the page callback as `[self::class, 'render_page']`. Its class string has no leading backslash.
2. [CockpitShell](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/Admin/CockpitShell.php#L63) stores the equivalent class string with a leading backslash. It runs at admin-menu priority 11, removes the top-level menu entry, then [adds the submenu with that callback](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/src/Admin/CockpitShell.php#L139).
3. WordPress `remove_menu_page()` removes the menu array entry only; it does not remove the page action callback or the `admin_page_hooks` record. [Official implementation](https://developer.wordpress.org/reference/functions/remove_menu_page/).
4. Because that record remains, `get_plugin_page_hookname()` resolves this slug to `toplevel_page_mcp-adapter` for the reparented submenu too. `add_submenu_page()` registers its callback on that hook. [Official hook-name implementation](https://developer.wordpress.org/reference/functions/get_plugin_page_hookname/), [official submenu implementation](https://developer.wordpress.org/reference/functions/add_submenu_page/).
5. WordPress builds static callback IDs by concatenating the literal class string and method. Leading-backslash and non-leading-backslash spellings therefore create different callback IDs even though PHP resolves the same class. Both can run when that page action fires. [Official callback identity implementation](https://developer.wordpress.org/reference/functions/_wp_filter_build_unique_id/).

This mechanism matches the observed duplication and does not require two plugin copies to be active. It is a strong causal hypothesis from current source and official WordPress implementation; the live PHP callback registry and deployed code revision have not been inspected. It predicts duplication across adapter tabs, subject to runtime code and any early exit.

Existing [CockpitShellTest](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/tests/Unit/CockpitShellTest.php#L123) checks menu arrays, preserved slug and callback identity, not actual WordPress page-hook execution count, so it does not establish absence of this failure.

The live header's reported v1.4.9 does not identify standalone versus bundled operation. Current Mycelium [defines that exact compatibility version](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/includes/mcp-adapter.php#L126) for the moved adapter subsystem. The standalone sibling guard exists to stand down Mycelium's bundled boot when the standalone sibling is detected; [boot contract](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/4e99166b4af805d808793354d93cba285e47c2fc/includes/mcp-adapter.php#L94).

No fix was made during this research/design task. A later focused implementation should verify one callback and one rendered surface per adapter page on real WordPress, alongside consistent confirmation/save feedback and label accessibility.

## Recommended prototype scope

Retain Abilities and Permissions. Let Connections cover authorized applications, endpoint/setup guidance, scope inspection, revocation, recent activity and passive diagnostics. Add Data protection for filtering rules and ability exceptions; place Network in advanced settings. Keep MCP execution access in the shared ability inspector instead of creating another competing catalog. Use staged changes and explicit review for bulk mutations and protection weakening, with clearly simulated data in the prototype.

Prioritize readable names, search, category/module and operation filters, compact rows, paginated or virtualized result sets, programmatic control labels, actionable empty/error states, and unsaved-change feedback. Keep developer-specific identifiers accessible in detail without making them the primary reading surface.
