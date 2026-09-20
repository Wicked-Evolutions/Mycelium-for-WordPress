# Admin design correction: first implementation slice

Issue: [#95](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/95). This is a reviewable first slice, not completion of the issue or sprint.

**final result: blocked**

## Evidence and comparison limits

- Source visual truth: `docs/design/admin-ui-2026-09-18/prototype.html` and `chat-pinned-desktop.png`, preserved from base commit `6e42fe69d11fd09428a6a2f2604b9c5f2fb102e2`.
- Source image: 1058 × 1103 pixels. The active preview occupies roughly the upper-left half of the canvas. Its CSS viewport and capture density are not recorded. It shows the course document with pinned Chat.
- Implementation: disposable WordPress 6.9.4 / PHP 8.2, with this worktree mounted at `http://127.0.0.1:8795`. Desktop browser viewport 1280 × 720; narrow check 390 × 844. Synthetic documents only. The production companion remains hidden; no functional Chat is represented.
- Implementation screenshot path: unavailable. The supported browser tool returned inline screenshots in the Codex conversation rather than export paths. Desktop Dashboard, full document, metadata, properties/publishing, native screen checks and narrow light/dark states were captured there.
- Full-view comparison input: the saved reference PNG and actual dark document screenshot were emitted together in one browser-tool result. This supports a structural comparison only: the source is scaled and pinned; the implementation has a wider center and hidden Chat. **These are not equivalent states or normalized captures.**
- Focused region comparison: no equivalent, normalized crops are available. Typography, badge colors, icon style and exact spacing cannot receive a fidelity pass from the coarse comparison.
- The interactive reference was blocked by Browser Use URL policy. It was not served through another origin, browser or renderer to bypass that block. Missing reference states remain unverified.

## Findings

- **P1 — Visual acceptance remains unverified.** Same-viewport/theme/state reference captures for Dashboard, document properties/publication and narrow/light states are missing. Obtain usable reference captures or J's explicit review of classified differences before extending the pattern or claiming acceptance.
- **P2 — The remaining product screens still use their existing layouts.** Abilities, Permissions, MCP Data Protection, AI Connections, Knowledge listing/quick view, Activity and Settings have not received their issue95 visual redesign. Native screens deliberately retain readable paired light colors in both shell appearances. Their compact tables, inspectors and exact contextual navigation remain subsequent work.
- **P2 — Detailed visual differences are not yet accepted.** The document's hierarchy now follows the reference, but native Dashicons, existing type/status palettes, action styling, and responsive spacing still need the equivalent-state comparison. The source's functional-looking Chat/Ask controls are intentionally absent; the issue explicitly defers functional Chat.

## Required fidelity surfaces

| Surface | Evidence / assessment |
|---|---|
| Fonts and typography | System sans stack; document heading and prose hierarchy translated from the reference. Monospace retained for source/JSON. Exact glyph weight/wrapping is unverified because capture scale and center width differ. |
| Spacing and layout rhythm | Horizontal shell, compact contextual navigation, two-column Dashboard and plain document article now exist in actual WordPress. WordPress gutters are removed only on resolved Mycelium screens. Desktop/collapsed and narrow controls were exercised. Exact reference rhythm and pinned-state comparison remain outstanding. |
| Colors and tokens | Neutral dark/light Vue surfaces and restrained accent applied. Corrected white-on-white/dark-on-dark native inheritance. Existing badge palettes still differ from parts of the reference and need explicit visual review. |
| Image quality and assets | These screens have no photographic assets. Existing WordPress Dashicons are used instead of adding an icon package; this differs from the prototype's Lucide family and is not claimed as pixel fidelity. |
| Copy and content | Dashboard/AI Connections naming follows J's amendments. Existing APIs supply genuine counts and previews; older actionable findings remain reachable. Synthetic sample values differ in dates, IDs and publication state. Publication copy distinguishes saving a draft from publishing. |

## Iterations and repairs

1. Initial browser pass: root Dashboard showed an unmounted placeholder, the hidden Knowledge route returned 403, and the Dashboard missed the intended administration links. Corrected routing/registration and composition; the revised actual Dashboard and document route rendered successfully.
2. Document pass: inspector heading overlapped WordPress's toolbar and native input styling made dark fields white. Corrected overlay inset and field styles; revised desktop and 390px captures show reachable heading, fields, close and footer controls. Escape restores focus to the invoking button.
3. Independent review: MCP shortcut lacked adapter assets; dark shell inheritance broke native contrast; recent-only findings obscured older urgent work; explicit legacy Explorer URL selected the wrong renderer. Corrected all four, added mounted six-record and legacy-link regressions, and retested the actual shortcut destinations. Independent follow-up found no remaining actionable findings in those fixes.

## Interactions tested

- Five WordPress shortcuts; root Dashboard redirect; bare AI Connections → Clients; legacy root Explorer link; correct primary/WordPress selection.
- Settings → All records and browser Back, retaining correct contextual selection.
- Library quick view unfolds beneath the row, retains metadata and full/history destinations.
- Full document Content, Metadata, Revisions, Sessions and Findings; nested zero/false/null values retained.
- Edit then Cancel preserves content; locked original disables edit/publication and retains Fork.
- Tags/status drawer opens, closes with Escape and restores focus. Existing tag/status mutation handlers are unchanged; tag/status writes were not exercised in the browser this pass.
- Publishing sidebar created a synthetic local WordPress draft, post ID 6; updated document displays its existing-post action. No live site publication occurred.
- Desktop light/dark, WordPress menu expanded/collapsed, narrow document/inspector layout; no horizontal overflow at 390px. Browser error log was empty at the final legacy-route check.

## Remaining gate

Compare equivalent source and implementation states, resolve or explicitly accept differences, then propagate the pattern to the remaining issue95 coverage table. Future pinned Chat fixture verification, full live multisite/denied-user checks and final commit-attributed package testing remain for the combined candidate. No merge, founder ZIP, live installation or release is represented by this first pass.
