# Open document module: one owner for the open document's lifecycle

Type: refactor (behavior-preserving)
Priority: normal

## Summary
The lifecycle of the document in the editor (open, open from the bin, close, edit, autosave a draft, save with the conflict dialog, discard prompt) is spread over `documents.js`, `session.js`, `save.js`, `controls.js`, `bin.js` and `main.js`. `state.current` is written from four modules and read in nine, dirty state exists twice (`isDirty()` and `flags.lastDirty`), and the orchestration (stale responses, draft prompt, 404 fallback, conflict) is only covered by Playwright tests. Replace it with one deep module behind injected ports, tested through node with fake ports. No user-visible change. Third refactor after `tree-selection.js` and `tree-model.js`.

## Current behavior (friction)
- `state.current` (`{ id, type, loadedAt, savedTitle, savedBody, binned }`) is written in `documents.js` (`loadIntoEditor`, `closeEditor`), `save.js` (`loadedAt`, `savedTitle`, `savedBody`) and `bin.js` (`state.current = null` before reopening a restored note); read in `actions.js`, `bin.js`, `controls.js`, `download.js`, `main.js`, `note-url.js`, `tree.js`, `view-state.js`, `session.js`.
- `isDirty()` (`session.js`) compares the title input and the type module's content with the record; `flags.lastDirty` is a second copy (set in `documents.js` twice, compared in `controls.js`, which then emits `tree:render`); `flags.saving` is shared between `save.js` and `controls.js`.
- `openNote` holds the last-request-wins counter, the draft prompt (`fieldsWithDraft`), the 404 fallback into the bin, the type mount, the selection tweak, the URL sync and three trailing calls (`refreshControls`, `emit('tree:render')`, `emit('bin:render')`). `loadBinnedNote` duplicates most of it. `save` holds the conflict dialog.
- `session.js` (`onEdit`) selects the open note in the tree when nothing is selected: a document module reaching into the selection.
- Only Playwright tests cover it (`OpenNoteRaceUiTest`, `DraftUiTest`, `ConflictUiTest`, `NoteUrlUiTest`, `EditorUiTest`, `DocumentTypeHostUiTest`, `RestoreViewUiTest`, `BinUiTest`).

## Desired behavior (design agreed)
- Files:
  - `public/static/notes/js/open-document.js`: the pure factory `createOpenDocument(ports)`. No imports from `state`, the DOM, storage or `events.js`.
  - `public/static/notes/js/document.js`: browser wiring. Creates the one instance with the real ports and the `onChange` subscriber; exports it as `doc`. `documents.js`, `session.js` and `save.js` are removed; `controls.js` stays (toolbar states).
- Ports (all injected):
  - `api(method, url, data)`: the existing `api()` result shape `{ status, ok, data }`.
  - `drafts`: `{ read(id), write(id, draft), remove(id) }` (adapter over `drafts.js`).
  - `confirm(message)` and `status(message, isError)`.
  - `editor`: one thin view adapter, no logic: `prepare(type)` (async; the mounted type record or null), `mount(record, body)` (switches to the record and loads the body; throws and leaves everything as it was when the type module cannot load; returns the canonical body), `title()`, `setTitle(value)`, `content()`, `setReadOnly(bool)`, `show(bool)`. Wraps `type-host.js` (not changed) and the DOM.
- Logic that stays in the module: the draft decision (`fieldsWithDraft`: newer and different, prompt, else remove the draft), the canonical saved body, the fallback when a draft body will not load (remove draft, status "Could not restore the unsaved draft"), the 404 fallback into the bin, the last-request-wins counter, dirty = title or content differs from the record, the 300 ms autosave debounce and `flushDraft`, the save flow with the 409 conflict dialog and the `saving` guard, the discard prompt.
- Interface:
  - Queries: `current()` (read-only view: `id`, `type`, `binned`, `savedTitle`), `isDirty()`, `isSaving()`.
  - Intents, each returning a plain outcome: `open(id, { nav })`, `openBinned(id, { nav })`, `close()`, `save({ force })`, `edited()`, `flushDraft()`, `confirmDiscard()`, `cancelPending()`.
  - Notification: one synchronous `onChange(change)` with plain data, `{ kind: 'opened' | 'closed' | 'dirty' | 'saving' | 'saved' | 'failed', id, nav, binned, reason }`. It replaces the `refreshControls(); emit('tree:render'); emit('bin:render')` triples at the end of open, close and save and the `controls.js` comparison with `flags.lastDirty`.
- The module knows nothing about selection, URL, sidebar overlay or tree reload. The browser subscriber in `document.js` does, in today's order (selection, then URL and page title, then refresh): select the open note for `nav` `none` or `replace` with an empty selection; clear the selection for a binned note; select the open note when it is edited with nothing selected; `syncUrl`; `closeOverlay`; reload the tree after a failed open; refresh controls, tree and bin.
- `state.current`, `flags.lastDirty` and `flags.saving` leave the shared state. The readers use `doc.current()`, `doc.isDirty()`, `doc.isSaving()`.
- `main.js` keeps `popstate`, `beforeunload` and logout and calls `confirmDiscard()`, `flushDraft()`, `close()`, `open()`, `cancelPending()`. `draftIds()` and `liveDraftIds()` stay in `drafts.js`. `type-host.js` is not touched.
- `bin.js`: `restore` no longer assigns `state.current = null`; it calls `doc.open(id, { nav: 'replace' })`. Verify with `BinUiTest` that the reset is not needed (it dates from the first bin commit and `openNote` guards on `binned`); if it is needed, add an explicit operation on the module.

## Scope
In: the two new files, removal of `documents.js` / `session.js` / `save.js`, all readers and writers of `state.current`, `flags.lastDirty` and `flags.saving`, `controls.js`, `bin.js`, `main.js`, `actions.js`, `tree.js`, `download.js`, `note-url.js`, `view-state.js`, `drafts.js` (adapter only), tests, docs.
Out: any user-visible or API change, `type-host.js` and the type modules, the bin list, the confirm and status texts, candidate refactors 4 to 6 of the architecture review.

## Edge cases and decisions
- Behavior must stay identical, including: a newer answer wins and a stale one is dropped (also after `close()` and `cancelPending()`); opening the already open live note is a no-op returning true; a binned note opens read-only and clears the selection; a failed open flushes the current draft first; an unsaved draft is offered only when it differs and is newer; `save` is ignored while saving or when not dirty (unless forced); a 409 asks to overwrite and retries with `force`; a save that finishes after another document opened does not touch the new document.
- A redraw in the middle of a flow is acceptable if the final result is unchanged (as in the last two refactors).
- Autosave debounce stays 300 ms; cancelled on close and on discard.
- No ADR. New glossary term: **Open document**.

## Rollout
1. `tests/OpenDocumentTest.php` first (node, fake ports, deferred api answers so two open requests can resolve in reverse order), then `open-document.js`; still unused.
2. One change: `document.js` wiring, all callers, removal of the old modules and the three state fields. `composer check` green. The existing UI tests are not edited; if one reads `state.current` directly, flag it.

## Acceptance criteria
- `tests/OpenDocumentTest.php` (node, skipped without node; scenario with fake `api`, `drafts`, `confirm`, `status`, `editor` and scripted steps; returns results, the `onChange` log and the fake state) covers at least: open (live note loads title and canonical body, `current()` set, `opened` once); open the already open note (no request); stale response dropped (two opens resolved in reverse order; `close()` or `cancelPending()` during an open); draft decision (none, same as saved, older, newer and differs with confirm OK and Cancel, draft base equal); draft body that cannot load (draft removed, status, saved version shown); type module that cannot load (everything stays as it was, status, returns false); 404 live then binned fallback; binned open (read-only, `binned`, a second open of the same binned note is a no-op); other api failure (status, reason, `failed`); `close()`; dirty (title change, content change, back to equal, canonical body does not count as a change); autosave debounce (fake timer or an injected scheduler) writes a draft and removes it when not dirty; `flushDraft`; `confirmDiscard` (clean, dirty and OK, dirty and Cancel); `save` (success updates the record, `saving` guard, not dirty ignored, forced, failure status, 409 confirm OK retries with force, 409 Cancel keeps editing, a save finishing after another open leaves the new record alone); `onChange` kinds and counts (once per real change, `dirty` only on a flip).
- The whole API and UI suites pass unchanged (`composer check`).
- `state.current`, `flags.lastDirty` and `flags.saving` no longer exist (grep); nothing outside `open-document.js` and `document.js` writes the record; the old trailing `refreshControls(); emit('tree:render'); emit('bin:render')` triples are gone.

## Pointers
- Current code: `documents.js`, `session.js`, `save.js`, `controls.js`, `bin.js` (`restore`), `main.js` (`popstate`, `beforeunload`, logout), `type-host.js`, `drafts.js`, `note-url.js`, `sidebar.js` (`closeOverlay`).
- Pattern to copy: `tree-selection.js` / `selection.js`, `tree-model.js` / `model.js`, `tests/TreeSelectionTest.php`.
- Docs: `docs/frontend.md` (modules list, "Document types" and draft bullets), `GLOSSARY.md`.

## Open questions
None.
