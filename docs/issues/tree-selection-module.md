# Tree selection module: one owner for selection, anchor, expanded folders and visible order

Type: refactor (behavior-preserving)
Priority: normal

## Summary
The tree's selection state is spread over `state.selection`, `state.selected`, `state.expanded` and `state.visible`, written from many modules, and every caller repeats "refresh controls, then render the tree". Replace it with one deep module that owns the state and the rules, is pure (no DOM, storage or `events.js`), and is tested through node. No user-visible change.

## Current behavior (friction)
- 65 references to `state.expanded`, `state.selection`, `state.selected` and `state.visible` across the frontend. `view-state.js` and `dragdrop.js` write them directly; `tree.js` records `state.visible` while drawing, and only `selectRange` reads it.
- "Select this row if it is not selected, otherwise keep the selection" exists three times (row click path, `dragstart`, `contextmenu`).
- "Expand a folder and all its ancestors" is written six times (`actions.js`, `inline-edit.js` twice, `dragdrop.js`, `bin.js`, `view-state.js`).
- `targetFolderId()` (`graph.js`) reads `state.selected`.
- `refreshControls(); renderTree();` (or `emit('tree:render')`, or `updateSelectionClasses()` for drag start) is repeated at 17 and about 23 call sites; `renderTree` calls `pruneSelection()`, so every data change must end in a redraw.
- The only tests of the rules are Playwright tests.

## Desired behavior (design agreed)
- Two files:
  - `public/static/notes/js/tree-selection.js`: the pure factory `createTreeSelection({ read, onChange })`. `read()` returns `{ folders, notes }`. It imports nothing from `state`, the DOM, storage or `events.js`.
  - `public/static/notes/js/selection.js`: browser wiring; creates the one instance (`read` from `state.folders` / `state.notes`, `onChange` below) and exports it. The old helper functions are removed.
- The module owns, privately: the selection (a set of `{type, id}`), the anchor (what `state.selected` means today, including "last item of the selection after a toggle-off") and the expanded folder ids. These fields leave the shared `state`.
- Queries: `items()`, `only()` (the single selected item or null), `size`, `has(type, id)`, `anchor()`, `topLevel()`, `targetFolder()` (replaces `targetFolderId()`), `isExpanded(id)`, `visibleRows()` (flat `{type, id, depth, open}` list derived from folders, notes and expanded; the single source for drawing and Shift ranges; replaces `state.visible`), `snapshot()` (selection, anchor, expanded ids).
- Intents: `selectOnly(type, id)`, `toggle(type, id)`, `range(type, id, additive)`, `click(type, id, { shift, additive })` (the row click rules), `ensure(type, id, { quiet })` (the "select if not selected" rule for right-click and drag start; inside the selection it changes nothing and the anchor does not move), `clear()`, `reveal(id)` (expand a folder and its ancestors), `toggleExpanded(id)`, `restore(snapshot)` (prunes what no longer exists, expands the ancestors of the selected items). Intents return whether anything changed.
- Reconciling: every query and intent first drops selected items that no longer exist in `read()`; the anchor then falls back to the last selected item, exactly as `pruneSelection` does today. There is no `prune()` in the interface.
- Notification: `onChange({ selection, expanded, quiet })` (the new selection items and expanded ids), called synchronously after an intent changed something. The one browser subscriber (in `selection.js`) calls `refreshControls()` and `renderTree()`; with `quiet: true` it only updates row classes and refreshes controls (drag start must not re-render). Intents never redraw by themselves.
- `tree.js` draws from `visibleRows()` and still inserts the inline-edit placeholder row itself; opening a note, the discard prompt and the double-click toggle stay in `tree.js`.
- `view-state.js` stays the only code touching `sessionStorage` / `localStorage`: it saves `snapshot()` and calls `restore()`; the "URL note versus stored note" decision stays in `restoreView`.
- The inline-edit target (`state.editing`) and `state.drag` stay where they are.
- `graph.js` keeps the pure ancestor/descendant helpers (no selection dependency).

## Scope
In: the two files, all readers and writers of the four state fields, `controls.js`, `actions.js`, `session.js`, `documents.js`, `bin.js`, `main.js`, `tree.js`, `dragdrop.js`, `context-menu.js`, `inline-edit.js`, `view-state.js`, `graph.js`, tests, docs.
Out: any user-visible change, API or server change, the inline-edit target, candidate refactors 2 to 6 of the architecture review (the flows, open-document lifecycle, `state.js` bag, bin and dividers, server tree edits), moving folders and notes out of `state`.

## Edge cases and decisions
- Behavior must stay identical, including: the anchor after a toggle-off, a Shift range from a missing anchor (starts at the target), an additive range keeping the old selection, range returning "not changed" when the target is not visible, and the anchor kept during a range.
- Drag start: `ensure(..., { quiet: true })` changes classes and controls only; the drag must still work (existing `DragDropUiTest`).
- Restore order matters: stored selection, then the open note replaces it, then ancestors are expanded (as `restoreView` does today).
- Reconciling must not turn a query into a redraw: queries never call `onChange`.
- A selection change that happens during `renderTree` must not recurse (the subscriber must not be triggered by reconciling).
- No ADR. New glossary term: **Reveal**.

## Rollout (each step ends green and committable)
1. The pure module and `tests/TreeSelectionTest.php` (node), still unused.
2. The wiring file; move the readers (`controls.js`, `actions.js`, `session.js`, `documents.js`, `bin.js`, `graph.js`).
3. Move the writers (`tree.js`, `dragdrop.js`, `context-menu.js`, `inline-edit.js`, `view-state.js`, `main.js`).
4. Remove the old helpers and the fields `state.selection`, `state.selected`, `state.expanded`, `state.visible`.
The existing UI tests are not edited; if one reads one of those internals directly, flag it.

## Acceptance criteria
- `tests/TreeSelectionTest.php` (runs the module with node, skipped when node is missing, same style as `ScrollMapTest`) drives a fresh instance with scripted steps and compares a snapshot. It covers at least: select, Cmd/Ctrl toggle (including toggle-off and the new anchor), Shift range (down and up, additive, anchor kept, hidden target returns unchanged), `ensure` (outside and inside the selection), `click` with each modifier combination, `clear`, `topLevel` (folder inside a selected folder), `targetFolder` (none, folder, note in a folder, note at the root), reconcile after the data lost items (selection pruned, anchor fallback), `reveal`, `toggleExpanded`, `visibleRows` (depth, collapsed folders hide children, order folders then notes by the read order), `snapshot` / `restore` (unknown ids dropped, ancestors expanded), and `onChange` calls (once per real change, none when nothing changed, `quiet` passed through).
- The whole UI suite and API suite pass unchanged (`composer check`).
- No module outside `selection.js` and `tree-selection.js` references `state.selection`, `state.selected`, `state.expanded` or `state.visible` (grep), and `refreshControls(); renderTree();` pairs at selection call sites are gone.

## Pointers
- Current code: `selection.js`, `tree.js` (`makeRow`, `drawTree`, `rerender`, `toggleFolder`, `onRowClick`), `dragdrop.js` (`onDragStart`, `onDrop`), `context-menu.js`, `inline-edit.js`, `view-state.js` (`saveView`, `restoreView`), `controls.js`, `graph.js` (`targetFolderId`), `actions.js`, `documents.js` (line ~148), `session.js` (line ~48), `bin.js`, `main.js`.
- Pattern to copy for the node test: `tests/ScrollMapTest.php` (module called from PHP with JSON, skipped without node).
- Docs: `docs/frontend.md` (modules list, multi-select bullet), `docs/project-overview.md` if needed, `GLOSSARY.md`.

## Open questions
None.
