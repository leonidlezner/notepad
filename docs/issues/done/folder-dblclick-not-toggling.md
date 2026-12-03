# Double-click on folder does not expand/collapse

> Status: done. Written against the Django version of the app, so the file paths below (`notes/static/notes/app.js`, `notes/test_ui.py`, ...) refer to the old code. Today the frontend is in `public/static/notes/js/` and the UI tests in `tests/Ui/`.


Type: bug
Priority: not stated (normal; follow-up to folder-toggle-chevron-only)

## Summary
Double-clicking a folder name in the tree only selects the folder; it never toggles expand/collapse. The Playwright test with `page.dblclick` passes, so the test does not reproduce the real-browser behavior.

## Current behavior
Steps: open the app in Firefox, double-click the name of a folder (collapsed or expanded).
Actual: folder is selected, expansion never changes (always, both directions). No console errors reported.
Expected: double-click toggles expansion exactly once.
Hypothesis (unverified): the first click calls `onRowClick` -> `renderTree()`, which replaces the row DOM element. The second click lands on a new element, so the browser doesn't fire `dblclick` on the row element with the listener (mousedown/up targets differ in Firefox).

## Desired behavior
Double-click on a folder row (name, icon, empty row space) toggles expansion once, reliably in Firefox, Chrome and Safari. Single click still selects only; chevron still toggles.

## Scope
In: folder row click/dblclick handling in notes/static/notes/app.js; tests; docs/project-overview.md if behavior notes change.
Out: notes rows, API, keyboard navigation.

## Edge cases and decisions
- Any robust approach is acceptable, e.g. update selection in place without rebuilding the row on single click, or event delegation on the tree container (dblclick on container, or click `event.detail === 2`).
- No double toggle; chevron click must not also toggle via dblclick (existing stopPropagation).
- Must work even though the first click re-renders the tree.

## Acceptance criteria
- UI: double-click folder name (collapsed) -> expanded once and selected; double-click again -> collapsed.
- UI: the UI test must reproduce the real failure: use real mouse events (`page.mouse.click` twice quickly, or `click(click_count=2)` / `dblclick` with a delay between down/up) and verify it fails before the fix. Run it in Firefox too if available (`playwright install firefox`), at least Chromium.
- UI: single click on name still selects only; chevron click still toggles once.
- API: no changes; existing API tests pass.

## Pointers
notes/static/notes/app.js: makeRow (~325), dblclick listeners (~337, ~355), toggleFolder (~360), onRowClick (~366), renderTree (~272); existing test in notes/test_ui.py; docs/issues/folder-toggle-chevron-only.md.

## Open questions
None.
