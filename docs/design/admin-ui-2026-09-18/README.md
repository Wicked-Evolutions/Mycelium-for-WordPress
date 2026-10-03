# Mycelium admin design reference — 18 September 2026

> Historical design reference. The implementation is merged; current acceptance and continuation status are in [Current development state](../../development/CURRENT_STATE.md).

This is the reference package for the [admin foundation sprint](../../plans/admin-ui-foundation-sprint.md), distilled from J's design review. It does not certify complete functional parity or authorize production deployment.

## Current direction

- Keep WordPress's own left menu. Mycelium uses horizontal primary navigation and a contextual second row.
- Primary areas: Overview, Knowledge, Abilities, Connections, Activity. Settings and Chat are utilities on the right.
- Knowledge: Documents, About this site, Tags. Keep a real All records browser for technical and runtime records; underlying site documents remain fully accessible.
- Abilities: Explorer, Permissions, MCP data protection. Connections: Clients, Connection activity, Diagnostics. Settings retains Network and the existing informational license/product state; later agent-resource editors must not replace existing record access prematurely.
- Compact document rows retain colored Type labels, tags, status, source and updated time. A labelled expander/non-control row area opens a quick view below the row; the title/Open full document opens the full view. Buttons, links and checkboxes must not also toggle the row.
- Both quick and full views expose content, metadata, revisions, related sessions and findings as applicable. Sessions, findings and activity keep expandable details, complete evidence and pagination.
- Overview helps the operator continue work and see items requiring attention. Technical counts and diagnostics remain reachable with their original definitions. A failed request is not zero.
- Unrelated WordPress/plugin notices are suppressed only on Mycelium screens. Owned warnings/errors stay visible; notices elsewhere and update mechanisms stay unchanged.

## Chat placement

Chat is one companion panel across the intended admin workspace. Pinned means a real right column that reduces and reflows the center; floating means an explicit temporary overlay; hidden reserves no width. Expanding Chat has a return-to-panel control. Draft/context/agent selection survive show/hide and navigation in the prototype. Browsing does not silently attach a different document. Asking about a document leaves an open editor intact.

The prototype defaults to 320px, with 280px and 380px design alternatives. Reserve at least 440px for the center; fall back to floating or a compact separate view when needed. Production layout must use the available viewport and keep the composer reachable. Pinned Chat must not cover form controls. The central content responds to its own remaining width, not merely browser width.

This sprint reserves and verifies the shell layout seam. It does not expose a nonfunctional Chat composer as a released feature. Actual conversation history, context attachment, approvals and model invocation belong to a subsequent scoped Chat phase. The existing backend primitives do not by themselves provide the continuous conversation shown by a familiar chat UI.

## Files and authority

- [Prototype fragment](prototype.html): preserved Concept 05 for Codex visual review. It is a self-contained synthetic interaction model intended for the Codex visualization host, not a production frontend or source to paste into `kl-admin`. Its host-only design controls are optional. No API/provider requests are made.
- [Pinned desktop image](chat-pinned-desktop.png): synthetic preview, not customer content.
- [Knowledge preservation inventory](knowledge-preservation.md): 107 source requirements, v4 coverage addendum, all record types and identified defects. Source links pin current audited main `4e99166`.
- [MCP functionality inventory](mcp-functionality.md): working behavior, forms, security distinctions and source defects. Early-prototype comments are historical; the current design uses **MCP access: Allowed / Blocked**.

J's instructions and the current sprint issues control scope. Source inventories control what must survive. The visual prototype controls presentation/interaction intent, but its sample sizes, fake records, local save/restore behavior and incomplete panels are not backend contracts. Preserve actual status/source/version semantics even where the sample differs.

New source must continue to use the existing Vue 3/Element Plus/Pinia/Router build for Knowledge and existing PHP/MCP services. This package adds no framework, package dependency, database schema or runtime code.
