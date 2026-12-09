# Context menu for tree rows (Rename, Delete)

Type: change
Priority: normal

## Summary
Add a context menu to the tree rows with the actions Rename and Delete. The toolbar buttons Rename and Delete stay. The menu logic is shared with the create menu (`+`).

## Current behavior
- Rename (`#btn-rename`) is enabled only when exactly one folder is selected; F2 does the same (`renameSelected`). Notes are renamed through the title field.
- Delete (`#btn-delete`) is enabled when the selection is not empty (`deleteSelected`, with its confirm).
- The tree has no context menu; the browser's native one opens. Rows are `draggable` (native HTML5 drag and drop).
- The create menu logic lives in `toolbar.js` (`initCreateMenu`).

## Desired behavior
- Right-click (the native `contextmenu` event) on a tree row opens a custom menu at the pointer; the native menu is suppressed. The Menu key and Shift+F10 open it for the focused row, below the row.
- Target rules:
  - A row outside the current selection is selected first (replacing the selection, as a plain click does, but without opening a note).
  - A row inside the current selection keeps the whole selection.
  - Empty tree space opens no menu (the native menu stays).
- Entries:
  - Exactly one folder selected: Rename, Delete.
  - Any other selection (one document of any type, or several items): Delete only; it deletes the whole selection.
  - Each entry has an icon and a label. Delete is in the danger color. Ids: `ctx-rename`, `ctx-delete`.
- The entries run the same actions as the toolbar buttons (`renameSelected`, `deleteSelected`), so confirm dialogs and rules are unchanged.
- No Download entry. No entries for New note and the like.

## Behavior of the menu
- Closes on outside click, Escape (focus returns to the row), Tab, scroll, resize and after choosing an entry. A new `contextmenu` elsewhere replaces the menu.
- Accessibility: `role="menu"`, entries `role="menuitem"`; Arrow keys, Home and End navigate; Enter or Space selects; opening by keyboard focuses the first entry.
- Position: `position: fixed` at the pointer, kept inside the viewport; entries are 40px high in the compact layout.
- Escape with the menu open only closes it and does not clear the tree selection (same capture-phase approach as the create menu).
- Touch: no custom long-press. Browsers that fire `contextmenu` on long-press (Android Chrome) open the menu; iOS has none. The toolbar buttons cover touch.
- Shared code: extract the open/close/keyboard/positioning logic of the create menu into one module (for example `menu.js`); the create menu and the context menu both use it. No behavior change for the create menu (its tests must pass unchanged).
- Strict CSP: no inline scripts or styles; position through CSSOM.
- Imports stay acyclic; use `events.js` if the tree needs to call upwards.

## Scope
In: shared menu module, context menu on tree rows, CSS, tests, docs.
Out: the bin (its rows keep their buttons), custom long-press for iOS, Download or other entries, keyboard shortcut changes (a Delete key is not added), any API or server change.

## Edge cases and decisions
- Right-click while a drag is in progress: ignored.
- Right-click on a row of the open note selects it but does not open or close anything; the editor is unchanged.
- Delete from the menu on the open note behaves exactly as the toolbar Delete (closes the editor after the confirm).
- Rename for a folder inside a multi-selection is not offered (single folder only).
- The Menu key / Shift+F10 on the tree with an empty selection opens nothing.
- The context menu is not offered in the compact sidebar overlay only if it is closed; with the overlay open it works like in the wide layout.
- No ADR: easy to reverse, no real trade-off.

## Acceptance criteria
API level: none.
UI level (Playwright, `tests/Ui/`):
1. Right-click on a folder row: a menu with "Rename" and "Delete" (icon and text) opens at the pointer; the row is selected; the native menu is not shown.
2. Right-click on a note, a drawing and a feed row: the menu has only "Delete".
3. Right-click on an unselected row while another is selected: the selection is replaced. Right-click on a selected row in a multi-selection: the selection is kept and the menu has only "Delete".
4. Rename from the menu starts the same rename as the toolbar button; Delete from the menu shows the same confirm and deletes the whole selection; after choosing, the menu closes.
5. Right-click on empty tree space opens no custom menu.
6. Escape closes the menu, focus returns to the row, and the selection is not cleared; outside click, Tab, scroll and resize also close it.
7. Keyboard: Shift+F10 (and the Menu key) on a selected row opens the menu with the first entry focused; arrows, Home, End and Enter work.
8. The menu stays inside the viewport near the right and bottom edges and at 600px width; entries are at least 40px high there.
9. The toolbar Rename and Delete buttons and F2 behave as before; the create menu tests pass unchanged after the refactor.

## Pointers
- `public/static/notes/js/toolbar.js` (`initCreateMenu`, `makeMenuItem`): the logic to extract. `style.css`: the create menu rules (`#create-menu`, `.menu-separator`).
- `public/static/notes/js/tree.js` (`makeRow`, row listeners, `draggable`), `selection.js` (selection rules), `actions.js` (`renameSelected`, `deleteSelected`), `controls.js` (button states), `main.js` (Escape handler, wiring).
- `public/static/notes/js/icons.js`: needs `rename` and `delete` icons (the toolbar uses inline SVG in `templates/index.php`; reuse those paths).
- Docs: `docs/frontend.md`, `GLOSSARY.md` ("Context menu"), `docs/project-overview.md` only if it mentions the toolbar.

## Open questions
None.
