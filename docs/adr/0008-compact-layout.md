# 8. Compact layout and the collapsible sidebar

Status: accepted

## Context
The app is also used on phones. The tree next to the note area leaves too little room below about 768px.

## Decision
- One breakpoint: a window narrower than 768px uses the **compact layout**. The value lives in two places that must match: the `@media` rule in `style.css` and `layout.js` (`matchMedia`).
- The **sidebar** (the tree) has a toolbar toggle (`#btn-sidebar`) at all widths. Wide: the choice is stored per user in `localStorage` (`notebook:<userId>:sidebar`, a corrupt value means open) and the sidebar pushes the content. Compact: the sidebar is collapsed after every load and opens as an overlay with a backdrop; this is never stored.
- The overlay closes on a backdrop click, Escape, the toggle and when a note is opened (also a new one). Folder clicks, expanding, creating folders, rename, delete and drag and drop keep it open.
- A collapsed tree is `inert`. Opening the overlay moves focus into the tree, closing it returns focus to the toggle.
- Compact offers Editor and Preview, never split. It has its own preference (`notebook:<userId>:view-mode-compact`, default editor), separate from the wide `view-mode`, so choices on a phone don't change the desktop view. The Split and sync-scroll buttons are hidden.
- Compact raises tap targets to 40px and makes the toolbar scroll horizontally, with the toggle pinned left.

## Consequences
Crossing the breakpoint is a pure layout change: the editor, dirty state and drafts are untouched. Logout wipes the stored sidebar choice with the rest of the storage (ADR 0003).
