# Page lifecycle module: one owner for the startup and restore sequence and the page-leaving guards

Type: refactor (behavior-preserving)
Priority: normal

## Summary
The startup sequence (load the bin and the tree, drop orphan drafts, restore the stored view, open the note from the URL or the stored view) lives in `main.js` `loadTree`, ordered by hidden coupling through `flags.viewRestored`, which has three meanings in three modules; saving the view is a side effect of drawing the tree; and `main.js` also holds the `popstate`, `beforeunload` and logout rules. Replace them with one deep module behind injected ports, tested through node. No user-visible change. Sixth refactor after the tree selection, tree model, open document, tree operations and layout preferences modules.

## Current behavior (friction)
- `loadTree` (`main.js`): `GET /api/tree/` (failure: status `Could not load notes`, nothing else), `await loadBin()`, `model.load`, `removeOrphanDrafts`, then on the FIRST successful load only: read the URL note id and `restoreView(urlNoteId)` (stored view, URL note wins over the stored note, unknown ids dropped), `renderTree()`, `refreshControls()`, `doc.open(noteId, { nav: 'replace' })`. A failed first load is retried as a first load. Later loads call `renderTree()` and `refreshControls()` again even though `model.load` already redraws through `model:changed` (double draw).
- `flags.viewRestored`: first-load switch (`main.js`), gate of the `model:changed` redraw (`tree.js`), gate of saving (`view-state.js`). `flags.loggingOut`: read by `beforeunload` (`main.js`) and by `saveView`.
- `saveView()` runs inside `drawTree()` (`tree.js`): persistence is a render side effect, and the gate exists because a draw before the restore would overwrite the stored view before it is read.
- `main.js` also holds: `popstate` (cancel pending open, compare the URL note with the open one, discard prompt with `undoMove`, close or open with `nav: 'none'`), `beforeunload` (flush the draft; warn when live drafts exist), the logout submit (flush; confirm when live drafts exist; on OK `loggingOut`, remove every draft, clear the stored view), the Ctrl/Cmd+S and Escape keymap, the button wiring and the init calls.
- Only Playwright tests cover the order and the rules (`RestoreViewUiTest`, `RestoreSelectionOnReloadUiTest`, `ExpandedFoldersPersistUiTest`, `NoteUrlUiTest`, `DraftUiTest`, `AuthUiTest`).

## Desired behavior (design agreed)
- Files:
  - `public/static/notes/js/page-lifecycle.js`: the pure factory `createPageLifecycle(ports)`. No imports from `state`, the DOM, storage or `events.js`.
  - `public/static/notes/js/page.js`: browser wiring. Creates the one instance with the real ports, subscribes the persistence triggers, exports it as `page`.
  - `public/static/notes/js/view-state.js`: reduced to the storage adapter for the `view` and `expanded` ports; `viewKey` and `expandedKey` move there from `state.js` (keys and formats unchanged).
- Ports (injected): `api(method, url)`; `status(message, isError)`; `confirm(message)`; `bin.load()` (async); `model` and `selection` (the real instances: `model.load`, `model.notes()`, `selection.restore`, `selection.snapshot`); `doc` (`current()`, `open(id, opts)`, `close()`, `cancelPending()`, `confirmDiscard()`, `flushDraft()`); `drafts` `{ ids(), liveIds(), remove(id), removeOrphans() }`; `view` `{ read() -> { selection, anchor, note } | null, write(view), clear() }`; `expanded` `{ read() -> [ids], write(ids) }`; `url` `{ noteId(), arrivedAt(), undoMove(delta) }`.
- Interface (every async intent resolves to a plain outcome):
  - `load()` -> `{ ok }`. One method for the first and every later load; whether this is the first load is private state (a failed first load stays "first").
  - `navigate()` -> `{ action: 'none' | 'refused' | 'closed' | 'opened' }` (the `popstate` decision).
  - `leaving()` -> `{ warn }` (flushes the draft; `warn` is true when live drafts exist; always false while logging out).
  - `logout()` -> `{ proceed }`.
  - `persist()`: writes the view; silent no-op until the first load was restored and while logging out.
- `load()` order, first load: read the stored view and the expanded folders (before anything is loaded, so nothing can overwrite them); `GET /api/tree/` (failure: status `Could not load notes`, `{ ok: false }`, still "first"); `bin.load()`; `model.load(tree)`; `drafts.removeOrphans()`; restore: the URL note id wins over the stored note, an unknown id is not selected and does not fall back to the stored note (but is still opened, see below), `selection.restore({ selection: note ? [note] : stored selection, anchor: note || stored anchor, expanded })`; mark restored; `persist()`; `doc.open(id, { nav: 'replace' })` for the restored note, or for the URL note even when the model does not know it (a binned note opens read-only, an unknown or foreign id shows `Note not found`). Later loads: `GET`, `bin.load()`, `model.load`, `drafts.removeOrphans()`, nothing else.
- Persistence: `persist()` saves `{ selection, anchor, note }` with `view.write` (or `view.clear()` when nothing is selected and no note is open) and the expanded folders with `expanded.write`. The wiring calls it on `selection:changed`, `model:changed` and the new `document:changed` event (emitted by `document.js` when a document opens or closes). `saveView()` no longer runs inside `drawTree`.
- `flags` (`viewRestored`, `loggingOut`) leaves `state.js` (the object disappears); `tree.js` loses its `model:changed` gate and its `saveView` import. The first load may draw twice in one task (after `model.load`, after the restore); a reload draws once instead of twice.
- `main.js` keeps the keymap, the button wiring and the init calls, forwards `tree:reload` to `page.load()`, and wires `popstate` (redraw the tree after `closed`), `beforeunload` (set the browser's warning fields from `warn`) and the logout `submit` (`preventDefault` unless `proceed`) to the module.
- `events.js`: header updated (`document:changed`).

## Scope
In: the two new files, `view-state.js`, `main.js`, `tree.js`, `document.js` (emit `document:changed`), `state.js`, `events.js`, tests, docs.
Out: any user-visible change, the keymap and button wiring, `note-url.js` (becomes the `url` adapter as it is), `drafts.js` internals (adapters only), the bin and tree rendering, api or server changes.

## Edge cases and decisions
- Behavior must stay identical, including: the stored view is read before the first load and is not rewritten by an early draw; a URL note the model does not know is neither selected nor replaced by the stored note, but it is still opened (the open decides: binned, or not found); a stored note that no longer exists is dropped; the first load with no note leaves the editor closed; a failed first load shows the status and is retried as a first load; after logout starts no write to the stored view happens and no warning is shown on leaving; the logout confirm text is `You have <n> unsaved draft(s) in this browser. They will be deleted when you log out.\n\nLog out anyway?`.
- `navigate()` keeps today's order: `doc.cancelPending()`, `url.arrivedAt()`, compare ids (equal: `none`, nothing else), `doc.confirmDiscard()` (cancelled: `url.undoMove(moved)`, `refused`), no id: `doc.close()` (`closed`), else `doc.open(id, { nav: 'none' })` (`opened`).
- A redraw in the middle of a flow is acceptable if the final result is unchanged (as in the earlier refactors).
- No ADR. New glossary term: **Page lifecycle**.

## Rollout
1. `tests/PageLifecycleTest.php` first (node; fake ports, the real `createTreeModel` and `createTreeSelection`), then `page-lifecycle.js`; still unused.
2. One change: `page.js`, `view-state.js` as adapter, the five callers, `flags` removed; `composer check` green. The existing UI tests are not edited; if one reads a removed internal, flag it.

## Acceptance criteria
- `tests/PageLifecycleTest.php` (node, skipped without node) covers at least: first load (order of port calls, the stored view read before `GET`, restore with a stored selection, anchor and expanded folders; URL note wins; URL note unknown; stored note unknown; no note; `doc.open` options; persist called once after the restore); a failed first load (status, `ok` false, the next load is still a first load); later loads (no restore, no `doc.open`, order); persistence (no write before the first restore, writes after, clear when nothing is selected and no note, expanded written, no write while logging out); `navigate` (same id, refused with `undoMove`, closed, opened with `nav: 'none'`, `cancelPending` always first); `leaving` (flushes the draft, warn with and without live drafts, no warn while logging out); `logout` (no live drafts proceeds without confirm; live drafts: confirm text, cancel keeps everything, OK removes every draft and clears the view and stops persistence).
- The whole API and UI suites pass unchanged (`composer check`).
- `flags`, `saveView`, `restoreView`, `viewKey` and `expandedKey` outside `view-state.js` no longer exist (grep); `main.js` no longer contains `loadTree` or the `popstate`, `beforeunload` and logout rules.

## Pointers
- Current code: `main.js`, `view-state.js`, `tree.js` (`drawTree`, the `model:changed` handler), `document.js`, `drafts.js`, `note-url.js`, `state.js`.
- Pattern to copy: `open-document.js` / `document.js`, `tree-operations.js` / `operations.js`, `tests/TreeOperationsTest.php`.
- Docs: `docs/frontend.md` (modules list, Reload and Note URL bullets), `GLOSSARY.md`.

## Open questions
None.
