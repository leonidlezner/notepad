# Folder toggles only via chevron (and double-click)

> Status: done. Written against the Django version of the app, so the file paths below (`notes/static/notes/app.js`, `notes/test_ui.py`, ...) refer to the old code. Today the frontend is in `public/static/notes/js/` and the UI tests in `tests/Ui/`.


Type: change
Priority: not stated (normal)

## Summary
Clicking a folder row currently selects it and toggles expand/collapse. User wants collapse/expand only via the chevron.

## Current behavior
`onRowClick` in notes/static/notes/app.js (~line 353) selects the folder and toggles `state.expanded` for any click on the row.

## Desired behavior
- Click on chevron: toggles expand/collapse (does not need to select).
- Single click on folder icon/name/row: selects the folder only; expand state unchanged.
- Double-click on folder row: toggles expand/collapse.

## Scope
In: folder row click handling in app.js; update docs/project-overview.md.
Out: notes rows, keyboard navigation (no change), API.

## Edge cases and decisions
- Creating a note/folder inside a collapsed folder still auto-expands it and its ancestors (existing behavior, unchanged).
- Double-click's first click selects; second toggles once (ensure no double toggle).
- Chevron click must not also trigger row selection toggling (stopPropagation or target check).

## Acceptance criteria
- UI: click folder name on an expanded folder -> stays expanded and is selected.
- UI: click folder name on a collapsed folder -> stays collapsed and is selected.
- UI: click chevron -> toggles expanded state; children shown/hidden.
- UI: double-click folder row toggles expansion exactly once.
- UI: creating an item in a collapsed folder expands it.
- API: no changes; existing API tests still pass.
- Add tests in notes/test_ui.py.

## Pointers
notes/static/notes/app.js: makeRow (~325), onRowClick (~353), state.expanded (26), auto-expand (~391, 408); docs/project-overview.md.

## Open questions
None.
