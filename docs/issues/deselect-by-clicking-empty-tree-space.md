# Deselect everything by clicking empty tree space

Type: change
Priority: not stated (normal)

## Summary
Today the selection can only be cleared with Escape. A click on the empty space of the tree should clear it too.

## Current behavior
Escape clears the selection (`main.js`, not while typing in title or editor). Clicking empty tree space does nothing. The empty space below the tree is also the top-level drop target for drag and drop.

## Desired behavior
A plain click on empty space inside the sidebar tree panel (below or beside the rows) clears the selection and the anchor. An open note stays open (editor, URL and title unchanged); it is just no longer selected.

## Scope
In: click on empty tree space; same effect as Escape.
Out: clicks on the toolbar, editor, dividers, buttons or dialogs; the bin list; drag and drop behavior; persisting an empty selection.

## Edge cases and decisions
- Open note stays open. Consequences: New note/folder go to the root, Download is disabled (selection is not exactly the open note), Rename/Delete need a selection.
- After a reload with a note open, the open note is the only selection again (existing rule, `select-open-note-on-reload.md`). An empty selection is not restored.
- Drag and drop onto the empty space must keep working; a drag must not count as a click that deselects.
- Clicks on rows, chevrons and Cmd/Ctrl/Shift clicks behave as before.

## Acceptance criteria
- UI: select a folder and a note, click empty tree space: no row is selected. The open note remains open in the editor and the URL stays `/notes/<id>/`.
- UI: after that, New note creates the note at the root; Download is disabled.
- UI: with several items selected, a click on empty space clears all.
- UI: clicking a row, the editor, the toolbar or the title does not deselect via this feature.
- UI: dragging an item onto the empty space still moves it to the top level, and deselect does not fire.
- UI: after deselecting and reloading, the open note is the only selection.
- API: no change.

## Pointers
- `public/static/notes/js/selection.js` (`clearSelection`), `main.js` (Escape handling, event wiring), `tree.js`, `dragdrop.js` (empty-space drop target).
- `docs/frontend.md` "Tree and selection"; update it and `GLOSSARY.md` if needed.

## Open questions
None.
