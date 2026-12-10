# Tree model module: one owner for the local folders and notes

Type: refactor (behavior-preserving)
Priority: normal

## Summary
The local copy of the tree (`state.folders`, `state.notes`) is patched by hand in five modules, the delete cascade is computed in two different ways, and the tree helpers (`graph.js`) are pure logic that reads `state`. Replace it with one pure module that owns the two arrays, the rules and the operations that apply a server result, tested through node. No user-visible change. Follows `tree-selection.js` (see `docs/issues/done/tree-selection-module.md`).

## Current behavior (friction)
- `state.folders` / `state.notes` are written in `actions.js` (create a note: `push`; multi delete and single delete: `filter`), `inline-edit.js` (`push` + sort, rename), `dragdrop.js` (move: sets `.parent` / `.folder`), `save.js` (title of the open note), `main.js` (`loadTree` replaces both). Readers: `drafts.js`, `view-state.js`, `bin.js`, `tree.js`, `selection.js`.
- The delete cascade exists twice: `deleteSelection` computes the dead notes and folders locally (descendants of the selected folders plus selected notes), the single folder delete asks the server for counts and removes `descendantFolderIds` locally.
- The folder sort (`sortFolders`, case-insensitive by name, mirrors the server) is in `inline-edit.js`; the "cannot drop a folder into itself or a descendant" rule (`canDropInto`) is in `dragdrop.js`.
- `graph.js` (`ancestorsOf`, `descendantFolderIds`) reads `state.folders`; `tree-selection.js` has its own copy of `ancestorsOf`.
- After each data change the caller repeats `refreshControls(); renderTree();` (`actions.js` twice, `documents.js` twice, `dragdrop.js`, `inline-edit.js`, `save.js`).

## Desired behavior (design agreed)
- Files:
  - `public/static/notes/js/tree-graph.js`: pure helpers over arrays, `ancestorsOf(folders, id)` and `descendantFolderIds(folders, id)`. Used by `tree-model.js` and `tree-selection.js` (replacing its private copy). `graph.js` is deleted.
  - `public/static/notes/js/tree-model.js`: the pure factory `createTreeModel({ onChange })`. No `state`, DOM, storage, `events.js` or `fetch` imports.
  - `public/static/notes/js/model.js`: browser wiring; creates the one instance, `onChange` emits `model:changed`; `selection.js` reads `read: () => ({ folders: model.folders(), notes: model.notes() })` (so `tree-selection.js` and `TreeSelectionTest` do not change except for the shared helper import).
- The model owns, privately, the folders and notes arrays; `state.folders` and `state.notes` leave the shared `state`.
- Queries: `folders()`, `notes()` (read-only by convention), `folder(id)`, `note(id)`, `childrenOf(parentId)`, `ancestorsOf(id)`, `descendantFolderIds(id)`, `notesInFolders(folderIds)`, `canDrop(items, targetFolderId)`, `deleteScope(items)` (returns `{ noteIds, folderIds }` for top-level items: selected notes, selected folders, all their descendants and the notes inside).
- Operations (each returns whether something changed and calls `onChange` once when it did): `load({ folders, notes })`, `addFolder(folder)` (sorted into place), `renameFolder(id, name)` (re-sorted), `addNote(note)` (appended at the end), `setNote(id, fields)` (for example the title; no re-sort), `moveItems(items, targetFolderId)` (sets `.parent` / `.folder`), `removeItems(items)` (removes `deleteScope(items)`).
- Rules that move in: folder sort (name, case-insensitive, `localeCompare` with `sensitivity: 'base'`, stable for ties, same as the server's order); notes are never re-sorted (new notes at the end, as today); `canDrop` is `false` when a dragged folder is the target or an ancestor of the target; moving to `null` (top level) is always allowed.
- Single folder delete keeps asking `GET /api/folders/<id>/` for the counts in the confirm text (the server stays authoritative under races); the local removal uses the model.
- `onChange` is synchronous, one call per operation. A browser subscriber (in `tree.js`) answers `model:changed` with `refreshControls()` and `renderTree()`. The `refreshControls(); renderTree();` pairs that follow data changes in `actions.js`, `documents.js`, `dragdrop.js`, `inline-edit.js` and `save.js` are removed. Selection reconciles lazily, so removed items drop out of the selection by themselves.
- All other readers use queries: `drafts.js` (`notes()`), `view-state.js` (`notes()`), `bin.js` (`note(id)`, `folder(id)`), `tree.js` (`folders()`, `notes()`), `save.js` (`setNote`), `main.js` (`load`).

## Scope
In: the three new files, the wiring, all readers and writers of `state.folders` / `state.notes`, `graph.js` removal, tests, docs.
Out: the bin list, any API or server change, the confirm texts, note ordering changes, moving the api calls or confirms into a module, the open-document lifecycle, `state.js` cleanup beyond the two fields.

## Edge cases and decisions
- Behavior must stay identical, including: a new note appended at the end of the notes array; folders re-sorted after create and rename; a failed request leaves the model untouched; `removeItems` with a folder removes the notes inside it and all subfolders; selected items inside a selected folder are not double counted.
- Operations on unknown ids (rename, set, move) change nothing and return `false`.
- `load` replaces both arrays and notifies once; `main.js` still restores the view and renders after the first load.
- A redraw in the middle of a flow (for example after `removeItems`, before the bin reload) is acceptable and must not change the final result.
- No ADR, no new glossary term.

## Rollout
1. `tree-graph.js`, `tree-model.js` and `tests/TreeModelTest.php` (node, same harness style as `TreeSelectionTest`), the model still unused; `tree-selection.js` switches to `tree-graph.js` (its tests stay green).
2. The wiring and all callers in one change (readers and writers share the arrays), then remove `graph.js` and the two `state` fields. `composer check` green.
The existing UI tests are not edited; if one reads `state.folders` or `state.notes` directly, flag it.

## Acceptance criteria
- `tests/TreeModelTest.php` (node; skipped without node) drives a fresh instance with scripted operations and compares results, the folders and notes arrays and the `onChange` calls. It covers at least: `load`; `addFolder` sorted (case-insensitive, ties stable, nested parents); `renameFolder` re-sort and unknown id; `addNote` appended; `setNote` title without re-sort; `moveItems` for notes and folders and to the top level; `canDrop` (self, descendant, ancestor, unrelated folder, null target, mixed items); `deleteScope` and `removeItems` (note only, folder with children and notes, folder plus its own child both selected, folder plus an unrelated note); queries (`childrenOf`, `ancestorsOf`, `descendantFolderIds`, `notesInFolders`) including a parent cycle that must not loop; `onChange` counts (once per changing operation, none for no-ops or queries).
- `TreeSelectionTest` passes unchanged apart from the helper import.
- The whole API and UI suites pass (`composer check`).
- No module outside `tree-model.js` and `model.js` references `state.folders` or `state.notes` (grep), `graph.js` is gone, and no `refreshControls(); renderTree();` pair that only follows a data change remains in the five modules above.

## Pointers
- Current code: `actions.js` (`createDocument`, `removeNotesLocally`, `deleteSelection`, `deleteSelected`), `inline-edit.js` (`sortFolders`, `commitRename`, `commitCreate`), `dragdrop.js` (`canDropInto`, `onDrop`), `save.js` (line ~42), `main.js` (`loadTree`), `graph.js`, `tree-selection.js` (`ancestorsOf`), `drafts.js`, `view-state.js`, `bin.js`, `tree.js`, `selection.js`.
- Pattern to copy: `tests/TreeSelectionTest.php` and `public/static/notes/js/tree-selection.js` / `selection.js`.
- Docs: `docs/frontend.md` (modules list).

## Open questions
None.
