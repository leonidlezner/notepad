# Edit folder names inline in the tree

Type: change
Priority: normal

## Summary
Renaming and creating a folder use the browser's `prompt()`. Replace both with an input field shown directly on the folder's row in the tree. The F2 shortcut is removed.

## Current behavior
- `renameSelected()` (`actions.js`) shows `prompt('Folder name:', name)` for a single selected folder; a note's rename focuses the title field. Triggers: toolbar `#btn-rename`, context menu `ctx-rename`, F2 (`main.js`).
- `createFolder()` shows `prompt('Folder name:')`, then POSTs `/api/folders/` with the target parent (`targetFolderId()`), expands the parent chain, selects the new folder.
- Failures set the status "Could not rename the folder" / "Could not create the folder".

## Desired behavior
### Rename
- The toolbar Rename button and the context-menu Rename entry replace the folder row's label with a text input: focused, full name selected, `maxlength=255`.
- Enter commits, Escape cancels (no request), blur commits.
- An empty or unchanged name sends no request and restores the label.
- On commit: `PATCH /api/folders/<id>/`; on success the folder keeps its selection and is scrolled into view if the new sort position moved it; on failure the row shows the old name again and the status bar shows "Could not rename the folder".
- Rename is still offered only for exactly one selected folder (button state and context menu unchanged). A note's title is not edited in the tree.

### Create
- New folder (`#btn-new-folder` in the create menu) adds a temporary folder row with an empty input (placeholder "Folder name") at the top of the target folder's children (or at the top level). The target parent chain is expanded first; the row is scrolled into view.
- Enter creates the folder (`POST /api/folders/`, same body as today). Escape or an empty name removes the row without a request. Blur creates if there is text, otherwise cancels.
- After success the new folder is selected, as today.
- On failure the placeholder is removed and the status bar shows "Could not create the folder".

### Shared
- One input mechanism for both; the edit target lives in `state` (for example `state.editing = { mode: 'rename' | 'create', id?, parent?, value }`), so the tree can be re-rendered during the edit without losing the typed text.
- While editing: the row is not `draggable`; clicks, double-clicks and keys inside the input do not select the row, toggle the folder or reach the tree handlers; the global key handlers (Escape clears the selection, Menu key, Shift+F10, Ctrl/Cmd+S) do not act on keys typed in the tree input (extend the existing "in a field" guard to `#tree input`).
- Starting a second edit (another rename, or New folder) commits the open one first if it has text, otherwise cancels it.
- Clicking a toolbar button blurs the input first, which commits.
- Compact layout: the input fills the label width; row height stays at 40px.
- No `prompt()` remains for folders.
- F2 is removed completely: the handler in `main.js`, the "(F2)" in the Rename button title, and the docs. Rename remains reachable through the toolbar button and the context menu.

## Scope
In: `tree.js` (rendering the input row), a small module for the edit logic (for example `inline-edit.js`), `actions.js` (`renameSelected`, `createFolder`), `main.js` (F2 removal, key guards), `templates/index.php` (title text), `style.css`, tests, docs.
Out: renaming notes in the tree (title field stays), inline creation of notes, double-click to rename, any API or server change, validation changes (no uniqueness rule is added).

## Edge cases and decisions
- A tree reload (`tree:reload`) or any `renderTree` during an edit keeps the input and its text; if the edited folder no longer exists after a reload, the edit is dropped silently.
- If the folder being renamed is deleted elsewhere or by the user (toolbar Delete while the input is focused commits via blur first), the commit gets a 404 and shows the rename error status.
- A rename commit while the server is unreachable: row reverts, status shows the error (existing "Server not reachable" behavior of `api.js` applies).
- Whitespace is trimmed before the checks.
- Pressing Enter commits once; the blur that follows the re-render must not send a second request.
- A placeholder row never persists across reloads and is not part of `state.visible` selection ranges (it cannot be selected).
- No ADR, no new glossary term.

## Acceptance criteria
API level: none.
UI level (Playwright, `tests/Ui/`):
1. Rename from the toolbar button and from the context menu show a focused input with the full name selected on the folder row; no dialog appears; Enter renames; the label shows the new name.
2. Escape and an unchanged or empty name make no request and restore the label; blur commits a changed name.
3. A failed PATCH (for example the folder deleted in the DB) restores the old name and shows "Could not rename the folder".
4. New folder shows a placeholder row with an empty input at the top of the target folder (collapsed target gets expanded), or at the top level; Enter creates it, selects it and shows it in its sorted place; Escape, empty and (empty) blur remove the placeholder without a request; blur with text creates.
5. A failed POST removes the placeholder and shows "Could not create the folder".
6. While editing: the row is not draggable; clicking in the input does not select or toggle; typing Escape does not clear the tree selection beyond cancelling the edit; F2 does nothing.
7. Starting New folder while a rename is open commits the rename first (with text) or cancels it (unchanged).
8. The input survives a tree re-render (for example `tree:reload`) with its typed text.
9. At 600px width the input is usable and the row is at least 40px high.
10. Existing tests that answered a folder-name `prompt` now use the inline input (a shared helper in `tests/Ui/`); the other suites pass unchanged.

## Pointers
- `public/static/notes/js/actions.js` (`renameSelected`, `createFolder`), `tree.js` (`makeRow`, `renderTree`), `state.js`, `main.js` (F2 and Escape handlers), `context-menu.js`, `toolbar.js` (`initCreateMenu` item `btn-new-folder`), `selection.js`.
- `templates/index.php`: `#btn-rename` title.
- Tests using `promptAnswer` for folders: `TreeUiTest`, `CreateMenuTest`, `SidebarToggleUiTest`, `ServerUnreachableUiTest`, `TreeContextMenuTest`, and others found with `grep promptAnswer tests/Ui`.
- Docs: `docs/frontend.md` (Rename and New folder bullets, remove F2), `docs/project-overview.md` line "the F2 shortcut" in the not-covered list (remove it).

## Open questions
None.
