# Document types and Excalidraw drawings

Type: change
Priority: normal (no deadline). Step 1 must be merged before Step 2 starts.

## Summary
Notes get a fixed **document type** (`markdown` today, `excalidraw` new). The editor becomes a host that mounts a per-type module (Markdown editor with preview, or an Excalidraw canvas). Delivery in two steps, each on its own branch:
- **Step 1, `feature/document-types`:** structure only. Database column, API field, validator, a frontend module contract with the Markdown editor moved behind it. No new user-visible feature, except small wording changes (see decision 9).
- **Step 2, `feature/excalidraw-documents`:** the Excalidraw document type: self-hosted bundle, a "New drawing" button, saving, download, bin and tree support.

Goal: draw diagrams inside the notebook next to the Markdown notes, offline, with the same save, draft, conflict, bin and URL behavior as notes.

## Current behavior
- `notes` has no type. All notes are Markdown (`migrations/001_initial.sql`, `004_soft_delete.sql`; next migration number is 005).
- `public/static/notes/js/editor.js` creates CodeMirror at import (`window.NotebookEditor.create`), owns the preview, title, dirty state, drafts, save, 409 conflict, read-only bin view, URL sync and the open-request counter (`openRequest`), and exports `body` as a shim over CodeMirror.
- `refreshControls()` in `editor.js` enables or disables the static buttons `#btn-scroll-sync` and `#btn-view-editor/-split/-preview` (disabled when no note is open). `view-mode.js` and `scroll-sync.js` bind those buttons directly via `el.*` from `state.js`; `view-mode.js` focuses `#editor-host .cm-content`.
- `templates/index.php` has the toolbar with hard-coded buttons (`#btn-new-note`, ...) and `#panes` with `#editor-host`, `#pane-divider`, `#preview`.
- `download.js` always builds `<title>.md` (`text/markdown`) from `body.value`.
- `tree.js` has `ICON_PATHS` (chevron, folder, folder-open, note) and `makeIcon(name)`; every note row uses the `note` icon. `bin.js` builds bin rows from `state.bin.notes`.
- `actions.js` has `createNote()` posting `{ folder }` to `/api/notes/`, and delete confirmations with the exact texts "Move the note "X" to the bin?", "Move N note(s) and M folder(s) to the bin? ..." and "N note(s) and M subfolder(s) will be moved."
- `main.js`: Escape does not clear the selection when the target is inside `#title, #editor-host`; Ctrl/Cmd+S saves from anywhere (`document` keydown).
- Backend: `NoteController::create` reads only `folder`; `save` reads `title`, `body`, `updated_at`, `force`. `Presenter::noteSummary` returns `id, title, folder`; `note` adds `body, updated_at`; `binNoteSummary` and `binNote` add `deleted_at`. `NoteRepository::all`, `find`, `binned`, `findBinned` select explicit columns (no `type`). `BinController::restore` and the tree/bulk APIs use an item `type` of `note|folder`; this is the *item kind* and is unrelated to the new document type (naming trap, see Edge cases).

## Desired behavior
Decisions made with the user (Q1-Q11):

1. **Data model and API (Step 1).**
   - Migration 005: `notes.type VARCHAR(20) NOT NULL DEFAULT 'markdown'`; values `markdown` and `excalidraw`. Content stays in `body`. The type is fixed at creation. Existing rows become `markdown`.
   - `POST /api/notes/` accepts an optional `type` (default `markdown`); unknown value gives 400.
   - `type` appears in the full note, the tree summary (`/api/tree/`), the bin list entries and the binned note read (`/api/bin/notes/<id>/`). That means `Presenter::noteSummary` (which `note`, `binNoteSummary`, `binNote` build on) and the four repository selects.
   - `PUT /api/notes/<id>/` with a `type` different from the stored one gives 400; the same type or no `type` is fine.
   - Body validation (backend, Step 1, enabled by Step 2 creation): for `excalidraw` the body must be `''` or a JSON object whose decoded array has key `type` equal to `'excalidraw'`, at most 2 MB (the existing request limit), else 400. Markdown bodies are not validated beyond today's rules. Validation lives in `Input` (ADR 0004); order stays login 401, CSRF 403, method 405, validation 400, then 404 (note: `save` currently looks the note up before validating; keep the existing order unless the brief's fix is part of this change, do not make it worse).
   - Soft delete and restore keep the type. Tree, bin, drafts, conflict check and `/notes/<id>/` URLs are unchanged.

2. **Frontend module contract (Step 1).** `editor.js` becomes the host and keeps title, dirty state, drafts, save, 409 conflict, read-only bin view, URL handling and the last-request-wins counter. Types live in `public/static/notes/js/types/`: `index.js` (registry) and `markdown.js`. A type module provides:
   - `id`, `label` (e.g. "note", "drawing"), `icon` (name in the shared icon table), `creatable` flag;
   - `mount(container, host)`, `unmount()`, `load(body)`, `getValue()` (canonical text), `setReadOnly(bool)`, `focus()`, `resize()`;
   - toolbar items declared as data: `id, icon, label, onClick`, plus toggle/pressed/disabled state, refreshed through `host.refreshToolbar()`;
   - `download()` returning `{ extension, mime, content }` (the host builds the file name from the title with the existing sanitizing rules in `download.js`);
   - calling `host.onChange` when the content changes.
   Modules load lazily with dynamic `import()` on first use. After `load` the host takes `getValue()` as the dirty baseline (canonical form). Imports stay acyclic (use `hooks` from `state.js`, ADR 0005). The Markdown module owns CodeMirror, preview, scroll sync and view modes (so `view-mode.js`/`scroll-sync.js` move behind it or are driven by it).

3. **Toolbar (Step 1).** Common buttons stay: Sidebar toggle, Save, Download, creation buttons, Rename, Delete, status, username, Log out. A new `#toolbar-type` slot is filled from the active module's toolbar items and is empty (hidden) when no document is open. Today the view/sync buttons are disabled in that state; existing tests for that change to "slot empty". Markdown items keep their ids (`btn-scroll-sync`, `btn-view-editor`, `btn-view-split`, `btn-view-preview`), `aria-pressed` behavior and compact-layout rules (ADR 0008: no split and no sync button below 768px). Excalidraw adds no toolbar items.

4. **Creating (Step 1 generates, Step 2 adds the button).** One creation button per creatable type, generated from the registry. Markdown keeps `btn-new-note`; Excalidraw adds `btn-new-drawing` (Step 2). Created in the target folder (`targetFolderId()`), title "Untitled", empty body; every type treats an empty body as empty content.

5. **Excalidraw format (Step 2).** Excalidraw's own `.excalidraw` JSON via `serializeAsJSON`, with a reduced appState (`viewBackgroundColor`, `gridSize`). The image tool is disabled in v1 (2 MB request limit, about 5 MB `localStorage` draft quota, whole-text dirty and conflict checks). No images are stored.

6. **Library delivery (Step 2).** `tools/excalidraw/` with exact-pinned `package.json` and lockfile: `react`, `react-dom`, `@excalidraw/excalidraw` (0.18.1 or the newer stable at build time), `esbuild`. Check release dates and run `npm audit` before adding (AGENTS.md rule). esbuild writes the bundle, CSS and `fonts/` into `public/static/notes/vendor/` (committed, like `codemirror.bundle.js`). `EXCALIDRAW_ASSET_PATH` is set by the bundle's first import (no inline script, CSP unchanged, no CDN). Lazy-loaded on first drawing mount, with the `?v=` asset version (`View::asset()` is PHP-side; the loader needs the version, e.g. via a data attribute or meta on the page). A test checks that opening a Markdown note requests no Excalidraw files. Measure and report the bundle size. Add a vendor check like `tests/VendorFilesTest.php` if it fits.

7. **Saving (Step 2).** Same as notes: manual Save or Ctrl/Cmd+S, draft after 300 ms, dirty dot, conflict dialog. Real edits are detected through the scene version (`getSceneVersion` of the elements). Pan, zoom and selection do not mark dirty and the viewport is not saved. Serialization is debounced. The dirty baseline is the first serialization after load.

8. **Download and menus (Step 2).** Download saves `<title>.excalidraw`, with the same JSON as the body including unsaved edits. PNG/SVG export goes through Excalidraw's own Export image dialog (works offline with self-hosted fonts). Custom main menu with only: Export image, Reset the canvas (Excalidraw's name for Clear canvas), background colour, Help. No Open, no Save to disk, no live collaboration, no Excalidraw+ or social links. Theme fixed to dark. The embeddable tool and the library "Browse" link are disabled (external services).

9. **Tree, bin, wording.**
   - Step 1: tree rows and bin rows show the icon of the type module (`makeIcon` table gets per-type icons; Step 2 adds a drawing icon). A binned drawing opens read-only (Excalidraw `viewModeEnabled`) with the same "Deleted – Restore" banner; restore, `/notes/<id>/` links and Back/Forward work (Step 2).
   - Wording (Step 1, since it affects existing tests): single delete names the type via its label: `Move the drawing "X" to the bin?` and `Move the note "X" to the bin?`; counts say "item(s)": `Move N item(s) and M folder(s) to the bin? This includes everything inside the selected folders.` and `N item(s) and M subfolder(s) will be moved.` The URL stays `/notes/<id>/`. Existing tests with exact texts are adapted.

10. **Compact layout (Step 2).** Drawings are fully editable. The sidebar overlay closes when a drawing opens (already done by `openNote` via `closeOverlay`). Ctrl/Cmd+S saves from inside the canvas (events must reach the `document` handler or the module must forward them). Escape inside the canvas does not clear the tree selection: the host treats the module content area like `#editor-host` today (`main.js` `closest('#title, #editor-host')`; use a shared container selector).

11. **Delivery.** Step 1 then Step 2, TDD (tester writes the failing tests first, never edits app code). Docs in the same changes: new ADR `0012-document-types.md` (types and module contract), `docs/api.md`, `docs/project-overview.md`, `GLOSSARY.md` ("Document type"), `docs/development.md` (rebuilding Excalidraw, pitfalls), `docs/deployment.md` (fonts and static caching). Before each merge run `php bin/test-changed.php --run`. Merge Step 1 before Step 2 (`git merge --no-ff`, branch kept).

## Scope
In: everything above.
Out: importing `.excalidraw` files, images in drawings, live collaboration, changing a document's type after creation, search, a per-item "delete permanently", other document types (the registry just has to allow them).

## Edge cases and decisions
- **Old rows:** migration 005 gives all existing notes `markdown`; API shapes of existing notes only gain `type`.
- **Restore keeps type:** soft delete and restore (single, and with a folder) never touch `type`; the bin list and binned read return it.
- **Bulk operations with mixed types:** `/api/move/` and `/api/delete/` work on any mix of markdown and excalidraw notes and folders; the delete confirm counts items of all types ("item(s)"); drafts of all types are removed.
- **Naming trap:** `type` already means item kind (`note|folder`) in `/api/move/`, `/api/delete/`, `/api/bin/restore/`, `state.selection` and tree rows (`row.dataset.type`). The document type is a different field on notes; a drawing is still `type: 'note'` in those places. Name the new field carefully in code (e.g. `docType`/`doc.type`) and document it in the glossary.
- **Deep link:** `/notes/<id>/` of a drawing (also after reload or Back/Forward, and via restored view state) opens it; the host picks the module from the loaded note's `type`. A link to a binned drawing opens it read-only.
- **Dirty detection after load:** opening a note, or a drawing, shows no dirty dot and the Save button stays disabled until a real edit. For Excalidraw the baseline is the first serialization after load (Excalidraw may normalize the JSON), so opening an old or empty drawing never marks it dirty. Reverting to the saved scene clears dirty and the draft.
- **Unknown type in the registry:** if a note comes back with a type that has no module (or the module fails to load, e.g. offline chunk error), the host shows a clear error (status line text such as "Cannot open this document type") and does not break the editor: nothing half-mounted, previous state consistent, tree still usable. Last-request-wins still applies while the module loads.
- **Switching types:** opening a drawing after a note (and back) unmounts the previous module, empties `#toolbar-type` and keeps drafts and the dirty prompt (`confirmDiscardChanges`) working.
- **Binned drawing:** read-only (title locked, `viewModeEnabled`), banner with Restore, Save/Download/Delete rules as for binned notes (Download disabled for binned notes today via the selection rule; keep).
- **2 MB limit:** a body over the limit is rejected (API: 400 for an excalidraw body that exceeds it or is invalid; the request-size limit's existing error for larger requests). The UI shows the existing "Save failed" status, with a clear message that the drawing is too large if the response says so; the draft stays. A draft that does not fit `localStorage` shows the existing "Could not autosave" message.
- **Invalid Excalidraw body:** `[]`, `"text"`, `{}` without `type: "excalidraw"`, invalid JSON, or a JSON object with another `type` give 400 on PUT. An empty body is valid for a new drawing.
- **PUT with a different `type`** gives 400; with no `type` or the same type it is accepted (old clients keep working).
- **Excalidraw storage:** Excalidraw keeps its own `localStorage` keys (library, theme); logout wipes them through Clear-Site-Data.
- **Security:** type and body validation follow `docs/adr/0003-security-model.md`; another user's drawing is a 404 like any note; bundle served from the same origin, CSP unchanged (the fonts must load under the existing CSP; if Excalidraw needs `blob:` or `data:` sources, say so and decide in the ADR rather than loosening silently).

## Acceptance criteria
### Step 1 (`feature/document-types`), API level
- Migration 005 adds `type` with default `markdown`; existing notes read `markdown`.
- `POST /api/notes/` without `type` gives a markdown note (201, `type: "markdown"`); with `type: "excalidraw"` gives 201 and `type: "excalidraw"` with empty body; `type: "bogus"`, a non-string `type` give 400.
- `type` is present in `GET /api/notes/<id>/`, `PUT` response, the 409 `current` note, `GET /api/tree/` notes, `GET /api/bin/` notes and `GET /api/bin/notes/<id>/`.
- `PUT` with a different `type` gives 400 and changes nothing; same or missing `type` saves.
- Excalidraw body validation: `''` and `{"type":"excalidraw",...}` are accepted; invalid JSON, a JSON array or scalar, `{}`, `{"type":"other"}` and bodies over 2 MB give 400 and the stored body is unchanged. Markdown accepts any text as before.
- Delete then restore (single, in a folder, via `/api/delete/` and `/api/bin/restore/`) keeps `type`; move never changes `type` or `updated_at`.
- Another user's note stays 404; the error order (401, 403, 405, 400, 404) is unchanged. Existing API tests still pass.

### Step 1, UI level
- With only Markdown notes the app behaves as before: open, edit, preview, scroll sync, view modes (also compact layout), save, Ctrl+S, conflict dialog, drafts and restore prompt, dirty dot, download `<title>.md`, bin, URLs, reload restore, multi-select, drag and drop.
- `#toolbar-type` is empty/hidden with no open note and contains the four Markdown buttons (same ids and `aria-pressed` states) while a note is open; in the compact layout the Split and sync buttons are hidden as before. Tests that expected those buttons disabled now expect the slot to be empty.
- `btn-new-note` still exists and is generated from the registry; no other creation button exists in Step 1 (Excalidraw is not creatable yet: `creatable: false` or not registered).
- The Markdown module is loaded through the contract with dynamic `import()`; a note whose type has no module shows the clear error and leaves the editor, tree and bin usable (test by routing a tree/note response with an unknown type).
- Tree and bin rows show the module icon (Markdown keeps today's note icon).
- Delete texts use the new wording ("Move the note "X" to the bin?", "item(s)" in multi-delete and folder delete); existing UI tests with exact texts are updated.
- Dirty detection after load uses `getValue()` of the module (no dot after opening).

### Step 2 (`feature/excalidraw-documents`), API level
- Excalidraw bodies saved by the real frontend (serializeAsJSON output with reduced appState, no files/images) pass validation; a realistic body of just under 2 MB saves, over 2 MB gives 400 with a clear JSON error.
- Vendor files exist and match the lockfile (vendor check test); bundle, CSS and fonts are served from `/static/notes/vendor/` with `no-cache` behavior consistent with `router.php` and `.htaccess`.

### Step 2, UI level
- `btn-new-drawing` creates "Untitled" drawing in the target folder (selected folder, folder of the selected item, or root), opens it, tree row shows the drawing icon, URL is `/notes/<id>/`, title is focused.
- Drawing and edit: drawing a shape marks the note dirty (dot, Save enabled); Save and Ctrl+S (also with focus inside the canvas) persist; reload or deep link reopens the same drawing; panning, zooming and selecting do not mark dirty; opening a drawing never starts dirty.
- Drafts: after 300 ms an unsaved edit creates a draft; reloading offers the restore prompt as for notes; reverting to the saved scene clears dirty and draft; a 409 conflict shows the overwrite/keep-editing dialog.
- Download gives `<title>.excalidraw` with the current (including unsaved) JSON, and the file name uses the existing sanitizing rules; the Export image dialog offers PNG and SVG and works without network access (assert no requests to other origins and fonts load from `/static/notes/vendor/`).
- Main menu contains only Export image, Reset the canvas (Excalidraw's name for Clear canvas), background colour, Help; no Open, Save to disk, collaboration, Excalidraw+ or social links; theme is dark; image and embeddable tools and the library Browse link are absent.
- Bin: deleting a drawing asks `Move the drawing "X" to the bin?`; it appears in the bin with the drawing icon; clicking opens it read-only with the "Deleted – Restore" banner (`viewModeEnabled`, title locked), Save/Delete disabled; `/notes/<id>/` of a binned drawing and Back/Forward work; Restore returns it to the tree as an editable drawing with the same content and type.
- Mixed bulk: selecting a folder with notes and drawings plus a drawing, then Delete shows counts in "item(s)", moves all to the bin; restore returns all with their types; drag and drop moves drawings.
- Switching between a note and a drawing (both ways) shows the right toolbar slot content (Markdown buttons vs empty), keeps the discard prompt on dirty content, and the last-request-wins behavior holds on fast clicks.
- Compact layout (below 768px): a drawing is editable, the sidebar overlay closes when it opens, Ctrl+S saves, Escape inside the canvas keeps the tree selection.
- Opening a Markdown note requests no Excalidraw files (network assertion); Excalidraw files load on the first drawing only, with the `?v=` version.
- Failure paths: simulated failure of the bundle load shows the clear error without breaking the app; a save rejected for size shows "Save failed" with the draft kept; a draft that exceeds `localStorage` shows "Could not autosave".
- Both full suites pass (`php bin/test-changed.php --run`); docs updated as in decision 11; bundle size reported in the PR/merge note.

## Pointers
- Backend: `src/NoteController.php` (`create`, `save`), `src/NoteRepository.php` (`all`, `find`, `create`, `binned`, `findBinned`, `restore`), `src/Presenter.php` (`noteSummary`, `note`, `binNoteSummary`, `binNote`), `src/BinController.php`, `src/TreeController.php`, `src/Input.php` (add the type and body validators, ADR 0004), `migrations/` (new `005_note_type.sql`), `tests/TestDatabase.php`/`tests/Ui/Note.php` fixtures (add `type`).
- Frontend: `public/static/notes/js/editor.js` (host), `view-mode.js`, `scroll-sync.js`, `scroll-map.js`, `download.js` (`fileNameFor` has `.md` fallback: make the extension come from the module), `tree.js` (`ICON_PATHS`, `makeIcon`, `makeRow`; note rows use the `note` icon), `bin.js` (rows from `state.bin.notes`), `actions.js` (`createNote`, delete confirms), `main.js` (button wiring, Escape/Ctrl+S, popstate), `state.js` (`el` refs for the static buttons), `note-url.js`, `drafts.js`, `templates/index.php` (toolbar, `#panes`, script tags; `codemirror.bundle.js` classic script stays for the Markdown module).
- Tools: `tools/codemirror/` and `tools/vendor/` as the model for `tools/excalidraw/`; `tests/VendorFilesTest.php`.
- Docs: `docs/adr/0004-api-layering.md`, `0005-frontend-modules.md` (acyclic imports, `hooks`), `0008-compact-layout.md`, `0009-note-urls.md`, `0010-soft-delete.md`, `0003-security-model.md`, `docs/api.md`, `docs/project-overview.md` ("Frontend behavior", "Data model"), `docs/mvp-requirements.md`.
- Existing UI tests that assert exact delete texts or the disabled view/sync buttons need updating in Step 1 (grep `tests/Ui` for `note(s)`, `Move the note`, `btn-view-`, `btn-scroll-sync`).

## Open questions
- None from the user. For the implementer to decide and record in ADR 0012: how the asset version reaches the lazy loader (data attribute vs meta), and whether Excalidraw needs CSP additions (`blob:`/`data:` for fonts or export); do not loosen CSP without noting it.
