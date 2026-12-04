# Collapsible sidebar and compact layout for narrow windows

Type: change
Priority: Normal (not stated as urgent; no blocker)

## Summary
The sidebar (`<nav id="tree">`) is always visible and takes fixed space, so the app is hard to use on a phone or in a narrow window. Make the sidebar collapsible with a toolbar toggle, and add a "compact layout" below 768px where the sidebar is an overlay and the view mode is forced to "Editor only".

## Current behavior
- `templates/index.php`: `#tree` is always shown next to `#editor`; no way to hide it.
- The toolbar has no sidebar control. View mode (`view-mode.js`) is split/editor/preview, stored per user as `notebook:<userId>:view-mode`.
- The viewport meta tag already exists in `index.php` (`width=device-width, initial-scale=1`). Nothing in `style.css` adapts to narrow widths; tap targets are desktop sized.

## Desired behavior
Sidebar toggle
- New toolbar button at the far left (panel-left icon, `aria-label`, `aria-pressed` and `aria-expanded`, `aria-controls="tree"`), visible at all widths.

Breakpoint
- One breakpoint: 768px window width. JS uses `matchMedia`, CSS uses the same value. Below it is the "compact layout".

Wide (>= 768px)
- The user's collapsed/open choice is persisted in localStorage as `notebook:<userId>:sidebar`. Default is open. Logout wipes it via Clear-Site-Data (accepted).
- The sidebar pushes the content (no overlay).

Compact (< 768px)
- Sidebar is collapsed on every load; never persisted.
- The toggle opens the sidebar as an overlay over the editor (full width).
- The overlay closes on: backdrop click, Escape, the toggle, and when a note is opened (including a newly created note).
- The overlay stays open for: folder clicks, expand/collapse, create folder, rename, delete, drag and drop.
- The view mode is forced to "Editor only". The stored view-mode preference is not changed and is restored when the window is widened. The view-mode buttons and sync-scroll are disabled, with "Editor only" shown as pressed (not hidden).
- Tap targets of tree rows and toolbar buttons are raised to about 40px.
- The toolbar scrolls horizontally, with the sidebar toggle pinned at the left. The username may be hidden.

Accessibility
- A collapsed sidebar is `inert`. Focus moves into the overlay on open and back to the toggle on close.

Live resize
- Crossing the breakpoint with a note open loses nothing: the editor instance is reused and CodeMirror is re-measured. Going wide restores the saved sidebar state and the stored view mode.

## Scope
In: toggle button, breakpoint logic, overlay and backdrop, forced Editor-only in compact layout, tap-target sizes, horizontal toolbar scroll, localStorage key, a11y behavior, tests, docs.
Out: a larger toolbar redesign, showing the preview on phones, any API or server change, persisting the compact overlay state.

## Edge cases and decisions
- Reload in compact layout: sidebar always collapsed, even if it was open before. Reload in wide layout: the saved state is applied.
- Dirty note while resizing: unsaved text, the dirty dot and the draft survive resizing in both directions; no save or reload is triggered.
- Drag and drop while the overlay is open: it works and the overlay stays open after the drop. A drop must not open or close it.
- Opening a note via a tree click closes the overlay only in compact layout; in wide layout the sidebar is never closed automatically.
- Widening while the overlay is open: the overlay and backdrop go away and the saved wide state applies. Narrowing: the sidebar collapses.
- Keyboard shortcuts such as F2 and Ctrl/Cmd+S keep working. Escape closes the overlay only when it is open, and must not clash with other Escape uses such as rename and dialogs.
- No stored `sidebar` value or a corrupt one means open. A localStorage failure must not break the app (same pattern as `view-mode.js`).
- Per-user privacy: the key includes the user id.
- The editor-only forcing must not write to `notebook:<userId>:view-mode`.

## Acceptance criteria
There are no API changes. API tests only need to stay green: `vendor/bin/phpunit --no-coverage`.

UI (Playwright, `tests/Ui/`, at 1280px and 600px width, plus live resize):
1. At 1280px the toggle is the first toolbar button, with `aria-controls="tree"` and `aria-expanded="true"`. Clicking it hides the sidebar: `#tree` is `inert` and not visible, and the content widens. Clicking again shows it.
2. At 1280px the collapsed state survives a reload and is stored under `notebook:<userId>:sidebar`. A second user has an independent state.
3. At 600px the sidebar is collapsed after load, even if the wide state was "open". The toggle opens it as an overlay above the editor with a backdrop, and the editor does not move.
4. At 600px the overlay closes on backdrop click, on Escape, on the toggle, and when a note is clicked or newly created. It stays open after a folder click, expand, create folder, rename, delete and a drag-and-drop move. Focus goes into the overlay on open and back to the toggle on close.
5. At 600px the editor-only pane is shown, the three view-mode buttons and sync-scroll are disabled, and the Editor-only button has `aria-pressed="true"`. The stored `view-mode` value is unchanged.
6. Tap targets at 600px (tree rows, toolbar buttons) are at least 40px high. The toolbar is horizontally scrollable and the toggle stays visible at the left when scrolled.
7. Live resize 1280 -> 600 -> 1280 with a note open and unsaved edits: the editor text, the cursor and the dirty dot are preserved, there is no console error, and CodeMirror fills the pane. At 1280 again the stored view mode (for example split) and the saved sidebar state return.
8. Reload at 600px with a note open (the restore-view feature) opens the note with the sidebar collapsed.
9. The viewport meta tag is present.

## Pointers
- `templates/index.php`: toolbar, `#tree`, `main`, viewport meta.
- `public/static/notes/style.css`: `#toolbar`, `#tree`, layout; no `@media` yet.
- `public/static/notes/js/view-mode.js`: the `mode` variable and `show()`; add an "effective mode" (forced editor when compact) without touching storage. `setMode` persists.
- `public/static/notes/js/state.js` (`el`, `userId`, `hooks`), `main.js` (init), `tree.js`, `dragdrop.js`, `actions.js`, `scroll-sync.js`, `editor.js` (CodeMirror re-measure).
- Docs to update in the same change: `docs/project-overview.md`, a new ADR in `docs/adr/` (breakpoint and layout decision), `GLOSSARY.md` terms "Sidebar" and "Compact layout".
- Delivery: branch `feature/mobile-sidebar` (already created); TDD, failing UI tests first (use the tester subagent); no commit or merge unless asked.
- Frontend rules from `AGENTS.md`: native ES modules, no inline scripts or styles (CSP), acyclic imports (use `hooks`).

## Open questions
None.
