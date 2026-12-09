# Combine the creation buttons into one "+" menu

Type: change
Priority: normal

## Summary
The toolbar shows one icon button per creatable document type (New note, New drawing, New feed) plus New folder. The toolbar gets crowded as types are added. Replace them with one `+` button that opens a dropdown menu with an icon and a text label for each entry.

## Current behavior
- `#toolbar-create` holds one icon-only button per creatable type, generated from the registry in `toolbar.js` (`initCreateButtons`), plus the static `#btn-new-folder` from `templates/index.php`.
- Ids: `btn-new-note`, `btn-new-drawing`, `btn-new-feed`, `btn-new-folder`. They are never disabled.

## Desired behavior
- `#toolbar-create` contains one icon-only trigger `#btn-new` (plus icon, `aria-label="New"`, `title="New"`).
- Clicking it opens a menu with: one item per creatable type (generated from the registry, in registry order), a separator, then New folder. Each item shows the icon (`createIcon`) and the text (`createLabel`; "New folder" for the folder).
- Items keep the old ids (`btn-new-note`, `btn-new-drawing`, `btn-new-feed`, `btn-new-folder`) and do what the buttons did. Creation target is unchanged (`targetFolderId()`: selected folder, folder of the selected item, or root).
- The trigger and the items are always enabled.

## Behavior of the menu
- Opens on click of `#btn-new`; closes on outside click, Escape (focus returns to `#btn-new`), and after an item is chosen.
- Accessibility: trigger has `aria-haspopup="menu"`, `aria-expanded`, `aria-controls`; list has `role="menu"`, items `role="menuitem"`. Keyboard: ArrowDown/ArrowUp move between items, Home/End jump to the first/last, Enter or Space selects, Tab closes. Opening with the keyboard focuses the first item.
- No new keyboard shortcut.
- Compact layout (below 768px): `#toolbar` scrolls horizontally (`overflow-x: auto`) and would clip an absolutely positioned dropdown, so the menu is positioned with `position: fixed` from the trigger's bounding rect and stays inside the viewport. Items are at least 40px high.
- Strict CSP: no inline scripts or styles. Position values are set through CSSOM (`element.style.setProperty`), which the existing code already relies on, or via CSS classes; check how `dividers.js` does it.
- No dependencies, native ES module, follows the existing CSS variables (light/dark).

## Scope
In: `templates/index.php` (`#toolbar-create`), `toolbar.js`, `style.css`, a small menu module if `toolbar.js` gets too large, `main.js` wiring, UI tests, docs.
Out: other toolbar changes, new document types, new shortcuts, any API or server change.

## Edge cases and decisions
- Escape also clears the tree selection today (`main.js`). While the menu is open, Escape only closes the menu.
- Opening the menu while a dialog or the compact sidebar overlay is open: not reachable (backdrop), no special handling.
- Resizing or scrolling the toolbar while the menu is open closes it.
- Creating from the menu focuses the title of the new document, as before (focus must not return to `#btn-new` after creation).
- No ADR: easy to reverse, no real trade-off.

## Acceptance criteria
API level: none.
UI level (Playwright, `tests/Ui/`):
1. `#btn-new` exists; `#btn-new-note`, `#btn-new-drawing`, `#btn-new-feed`, `#btn-new-folder` are not visible until the menu is open.
2. Clicking `#btn-new` shows the menu with the three types, a separator and New folder; every item has an icon and its label text; `aria-expanded` is `true`.
3. Each item creates what the old button created, in the same target folder (selected folder, folder of the selected item, root).
4. The menu closes after choosing an item, on outside click and on Escape (focus on `#btn-new`); Escape with the menu open does not clear the selection.
5. Keyboard: Enter on `#btn-new` opens and focuses the first item; arrows, Home and End move; Enter selects.
6. At 600px width the menu is fully visible and not clipped, also when the toolbar is scrolled; items are at least 40px high.
7. Existing UI tests that click the old buttons open the menu first (a shared helper in `tests/Ui/`); all still pass.

## Pointers
- `public/static/notes/js/toolbar.js`: `initCreateButtons`, `makeButton`. `state.js`: `el.toolbarCreate`, `el.newFolder`. `types/index.js`: `createId`, `createIcon`, `createLabel`, `creatable`.
- `public/static/notes/js/main.js`: button wiring and the Escape handler.
- `public/static/notes/style.css`: `#toolbar`, `#toolbar-create`, compact rules (~line 196).
- Docs: `docs/frontend.md` (toolbar, icons and document types bullets), `docs/project-overview.md`, `GLOSSARY.md` ("Create menu").
- Old briefs that mention the buttons stay as history.

## Open questions
None.
