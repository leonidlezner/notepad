# Glossary

- **Selection**: the set of tree items (folders and notes) currently highlighted. Built with a plain click (one item), Cmd/Ctrl-click (toggle), Shift-click (range) and Escape (clear).
- **Anchor**: the last item clicked without Shift. It is the start of a Shift range and the target for New note and New folder.
- **Top-level items**: the selected items that are not inside another selected folder. Move and delete act on these, because a folder carries its contents.
- **Move**: changing a note's folder or a folder's parent by drag and drop. A move is not an edit: a note's `updated_at` stays the same.
- **Drop target**: a folder row, or the empty space below the tree (the top level).
- **Draft**: unsaved title and body of a note, autosaved in the browser's `localStorage`, with the server version it started from. Offered for restore when the note is opened again. See `docs/adr/0007-client-side-data.md`.
- **View state**: the open note and the selection with its anchor, kept in `sessionStorage` so a reload restores them. Per tab. The expanded folders are stored separately in `localStorage` and are shared between tabs.
- **Conflict**: a note save (`PUT`) whose `updated_at` differs from the server's. The API answers 409 with the server's note; `force: true` overwrites.
- **Owner / ownership**: every folder and note belongs to one user. Queries are scoped to the owner, and another user's item looks like a missing one (404).
- **Anonymous session**: a session without a user, created for the login form's CSRF token. It expires after 60 minutes.
- **Per-user lock**: `SELECT ... FOR UPDATE` on the user's row, taken inside a transaction by operations that read the folder tree and then write (create folder, move, delete).
- **Level-by-level deletion**: deleting folders from the deepest level up, because MySQL stops foreign key cascades after 15 levels.
- **Hooks**: `hooks.renderTree()` and `hooks.loadTree()` in the frontend's `state.js`, set by `main.js`, so low-level modules can trigger work in higher ones without circular imports.
- **Scroll sync**: the editor and the preview scrolling together. The reference is the editor's first visible source line, mapped to a preview block through the `data-line-start` / `data-line-end` attributes of the rendered blocks.
- **Sidebar**: the tree panel. Collapsible with the toolbar toggle; in the compact layout it is an overlay.
- **Compact layout**: the layout below 768px window width: sidebar collapsed (overlay), Editor/Preview only (no split), larger tap targets. See `docs/adr/0008-compact-layout.md`.
- **View mode**: which panes the note area shows: editor only, split (editor and preview) or preview only. Stored per user in `localStorage`; split is the default.
