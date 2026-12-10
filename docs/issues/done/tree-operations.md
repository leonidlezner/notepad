# Tree operations module: one owner for create, rename, delete, move, restore and the inline edit session

Type: refactor (behavior-preserving)
Priority: normal

## Summary
The tree operations (create a document, create and rename a folder inline, delete, move, restore, empty the bin) are separate flows in `actions.js`, `inline-edit.js`, `dragdrop.js` and `bin.js`. Each calls the api, decides what to do on failure, applies the result to the model, the selection and the bin, and redraws, in a slightly different order every time. The inline edit session (`state.editing`) is written by two modules and tied together with string events and a shared flag. Replace the flows with one deep module behind injected ports, tested through node with fake ports and the real model and selection. No user-visible change. Fourth refactor after `tree-selection.js`, `tree-model.js` and `open-document.js`.

## Current behavior (friction)
- Failure policy per flow today (existing UI tests pin it, so it stays exactly as is):
  - status, then `tree:reload`: bulk delete (`POST /api/delete/`), move (`POST /api/move/`), restore, the folder count request (`GET /api/folders/<id>/`) of a single folder delete.
  - reload only (no status): a single delete or a rename start whose note or folder is missing locally.
  - status only, no reload: a failed single `DELETE` (note or folder), `PATCH` rename, `POST` folder create, `POST` note create (plus `doc.flushDraft()`), `DELETE /api/bin/`.
- Delete exists three times (`deleteSelection`, the single note path, the single folder path in `actions.js`) with the same ending (forget the open note and drafts, `model.removeItems`, `loadBin`, `selection.clear`).
- `state.editing` is written by `inline-edit.js` and `tree.js` (`input` handler, `focusEditInput`); `edit:commit` / `edit:cancel` events exist only because `inline-edit.js` imports `renderTree`; `flags.treeRendering` is a hidden protocol between `renderTree` and the edit input's `blur`.
- Only Playwright tests cover the rules (`BulkDeleteUiTest`, `SiblingsSurviveDeleteUiTest`, `DragDropUiTest`, `InlineFolderEditTest`, `BinUiTest`, `TreeContextMenuTest`, `ServerUnreachableUiTest`).

## Desired behavior (design agreed)
- Files:
  - `public/static/notes/js/tree-operations.js`: the pure factory `createTreeOperations(ports)`. No imports from `state`, the DOM, storage, `events.js`, `fetch`.
  - `public/static/notes/js/operations.js`: browser wiring. Creates the one instance with the real ports and exports it as `ops`. `actions.js` and `inline-edit.js` are removed.
- Ports (injected):
  - `api(method, url, data)` -> `{ status, ok, data }`; `confirm(message)`; `status(message, isError)`.
  - `reload()` (async; the tree reload, today `emitAsync('tree:reload')`).
  - `model` and `selection`: the real instances (`tree-model.js`, `tree-selection.js`; in tests the real factories).
  - `doc`: `current()`, `isDirty()`, `confirmDiscard()`, `flushDraft()`, `open(id, opts)`, `close()`.
  - `drafts`: `ids()`, `remove(id)`.
  - `bin`: `reload()` (today `loadBin`), `count()` (folders plus notes in the bin).
  - `label(type)`: the label of a document type (today `typeInfo(type).label`).
  - `ui`: `focusTitle()`, `focusTitleIfOutsideEditor()`, `revealRow(type, id)`, `focusRow(type, id)`.
  - `onChange({ kind })`.
- Interface:
  - Query: `editing()` -> `{ mode: 'rename' | 'create', id, parent, value }` or `null`.
  - Intents (async ones return `{ ok, reason? }`): `createDocument(type)`, `createFolder()`, `renameSelected()`, `deleteSelected()`, `startRename(id)`, `input(value)`, `commit()`, `cancel()`, `move(items, target)`, `restore(type, id)`, `emptyBin()`.
  - Notification: `onChange({ kind: 'edit-started' | 'edit-ended' | 'edit-changed' })`. Data changes keep announcing themselves through `model:changed` and `selection:changed`.
- Moves into the module, unchanged in behavior: the confirm texts (bulk, single note, single folder with the counts from the server, empty bin, restore status texts), the endpoint choice (`/api/delete/` for several items, `/api/notes/<id>/` or `/api/folders/<id>/` for one), the "forget the open note and its drafts" rule (close the document if it is among the deleted notes, remove their drafts, a dirty open note adds the unsaved-changes warning), the apply order of each flow, the failure policy above (named per operation in the module and pinned by tests), `renameSelected` (a selected note: `ui.focusTitle()`), `createDocument` (confirm discard first; on failure `doc.flushDraft()` and the status; on success add, reveal, select, `doc.open(id)`, `ui.focusTitleIfOutsideEditor()`), restore (reload, then reopen the binned open document live with `nav: 'replace'`, or reveal and select the restored item, then status `Restored`), empty bin (confirm, `DELETE /api/bin/`, close a binned open document, reload the bin, status `Bin emptied`), move (also guards with `model.canDrop`; `move` of items the model does not know changes nothing).
- Edit session (`editing()`):
  - `startRename(id)` / `createFolder()` first settle an open session (with text: `commit()`, otherwise `cancel()`), then start: a missing folder reloads the tree; `createFolder()` reveals the target folder first.
  - `input(value)` stores the value silently (no change). `cancel()` ends the session and focuses the row of a renamed folder (`ui.focusRow`).
  - `commit()` ends the session first (so a second commit from the blur that follows a redraw does nothing), trims the value; rename: unknown folder, empty or unchanged name only ends the session; otherwise `PATCH`, on success `model.renameFolder`, on failure the status; then `ui.revealRow('folder', id)`. Create: empty name only ends the session; `POST /api/folders/`, on success `model.addFolder`, `selection.reveal`, `selection.selectOnly`, `ui.revealRow`; on failure the status.
  - Reconciling is lazy, like the selection: `editing()` drops, without a change event, a session whose folder no longer exists, or whose create target parent is not shown (not top level and not open in `selection.visibleRows()`). `tree.js` no longer writes the session back.
  - "Select the whole name on the first draw" is a visual hint kept in `tree.js`, set by the `edit-started` change.
- `state.editing`, `flags.treeRendering`, the `edit:commit` and `edit:cancel` events and the import of `tree.js` by the edit code disappear. The blur-during-redraw guard stays in `tree.js` as a private variable.
- Callers: `tree.js` draws the edit row from `ops.editing()` and calls `ops.input`, `ops.commit`, `ops.cancel`; `dragdrop.js` keeps `state.drag` and the DOM marks and calls `ops.move`; `context-menu.js`, the toolbar buttons (`main.js`) and the create menu call the intents; `bin.js` keeps the list and layout and no longer imports `restore` / `emptyBin` logic: `main.js` passes them in with `initBin({ restore, emptyBin })` (no import cycle); `operations.js` emits `operations:changed` (the `onChange` payload) for the tree to redraw and to receive the `edit-started` hint.
- `events.js`: the header list is corrected to the events that exist (`model:changed`, `selection:changed`, `operations:changed`, `tree:render`, `tree:reload`, `controls:refresh`, `bin:render`, `document:edited`).

## Scope
In: the two new files, removal of `actions.js` and `inline-edit.js`, `tree.js` edit row, `dragdrop.js` (`onDrop`), `bin.js` (`restore`, `emptyBin`), `context-menu.js`, `main.js`, `state.js` (`editing`, `flags.treeRendering`), `events.js` header, tests, docs.
Out: any user-visible change, any change of the failure policy (a unified policy is a separate decision), api or server changes, the bin list and layout code, the divider code, `state.drag`, the toolbar and menu modules, `state.js` cleanup beyond the two fields.

## Edge cases and decisions
- Behavior must stay identical, including: the exact status texts, that a failed single delete does not reload, that a failed rename leaves the folder (possibly stale) in the model, that Enter followed by the blur from the redraw commits once, that a second edit started during an open one commits it first when it has text.
- A redraw in the middle of a flow is acceptable if the final result is unchanged (as in the earlier refactors).
- `commit()` ending the session before the request keeps the input in the DOM until the next redraw, as today.
- Operations on a stale selection (anchor not in the model) do nothing or reload exactly as today.
- No ADR. New glossary term: **Edit session**.

## Rollout
1. `tests/TreeOperationsTest.php` first (node; fake `api` with deferred answers, `confirm`, `status`, `reload`, `doc`, `drafts`, `bin`, `ui`; the real `createTreeModel` and `createTreeSelection`), then `tree-operations.js`; still unused.
2. One change: `operations.js` wiring, all callers, removal of `actions.js`, `inline-edit.js`, `state.editing`, `flags.treeRendering` and the `edit:*` events; `composer check` green. The existing UI tests are not edited; if one reads an internal directly, flag it.

## Acceptance criteria
- `tests/TreeOperationsTest.php` (node, skipped without node) covers at least, per operation, success, failure and the exact failure policy: createDocument (confirm discard cancelled, failure with `doc.flushDraft`, success order and focus), createFolder / startRename (target folder revealed, missing folder reloads, a second edit settles the first with and without text), input / commit / cancel (trim, empty, unchanged, unknown folder, PATCH success and failure, POST success and failure, double commit does nothing, cancel focuses the row for rename, lazy drop of a session whose folder is deleted or whose parent is collapsed), renameSelected (note focuses the title, folder starts a session, several items do nothing), deleteSelected (none selected, single note including a missing one, single folder with counts, confirm cancelled, DELETE failure without reload, count request failure with reload, several items with `/api/delete/`, failure with reload, drafts warning, open note closed, drafts removed, bin reloaded, selection cleared), move (refused by `canDrop`, success, failure with reload, folder revealed), restore (failure with reload and the 404 text, success reopening a binned open document, success selecting the restored item), emptyBin (nothing to do, cancelled, failure, success closing a binned open document), and the `onChange` kinds.
- The whole API and UI suites pass unchanged (`composer check`).
- `state.editing`, `flags.treeRendering`, `edit:commit`, `edit:cancel`, `actions.js` and `inline-edit.js` no longer exist (grep); `events.js` lists every event in use.

## Pointers
- Current code: `actions.js`, `inline-edit.js`, `tree.js` (`renderTree`, `makeEditRow`, `focusEditInput`), `dragdrop.js` (`onDrop`), `bin.js` (`restore`, `emptyBin`, `initBin`), `context-menu.js`, `main.js`.
- Pattern to copy: `open-document.js` / `document.js`, `tests/OpenDocumentTest.php`.
- Docs: `docs/frontend.md` (modules list, rename and create bullets), `GLOSSARY.md`.

## Open questions
None.
