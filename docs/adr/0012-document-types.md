# 12. Document types and the module contract

Status: accepted

## Context
Notes were Markdown only: the editor, the preview and their toolbar buttons were hard-wired into the page. A second kind of document (Excalidraw drawings) needs its own editor and its own toolbar parts, and further kinds should be possible without touching the host.

## Decision
- **Data:** `notes.type VARCHAR(20) NOT NULL DEFAULT 'markdown'` (migration 005). The content stays in `body` as text, so the tree, soft delete and the bin, restore, drafts, the `updated_at` conflict check and `/notes/<id>/` URLs work for every type. A document's type is fixed at creation. The API takes an optional `type` on create, returns it in every note shape, and refuses a different `type` on save (400). The server validates only the outer shape of a body (for `excalidraw`: empty, or a JSON object with `"type": "excalidraw"`), never the content. The id of a new type is added to `DocumentTypes`.
- **Host and modules:** The host is split into `type-host.js` (mounting and switching the type modules), `session.js`, `controls.js`, `documents.js` and `save.js`. Together they keep the title field, the dirty state, drafts and autosave, save and the 409 conflict dialog, the read-only bin view, the note URL and the last-request-wins counter. Each document type is an ES module in `js/types/`, registered in `types/index.js` together with static facts (label, icon, creation button) so the tree, the bin and the toolbar need no import. The module is loaded with `import()` the first time a document of that type opens, mounted once into its own `.type-content` container and shown or hidden afterwards.
- **Contract** (`types/markdown.js` is the reference): `mount(container, host)` with `host.onChange()` and `host.refreshToolbar()`; `toolbar` (items as data: separator, or id, icon, label, toggle, `onClick`, `state()` returning `pressed` and `disabled`); `load(text)` (must not call `onChange`), `getValue()` (canonical text), `setReadOnly(bool)`, `focus()`, `resize()` (called once the document is visible), `download()` returning `{extension, mime, content}`. After `load`, the host takes `getValue()` as the saved baseline, so a module that rewrites its content does not make the document look changed.
- **Toolbar:** common buttons stay in the page. `#toolbar-create` holds one creation button per creatable type plus New folder; `#toolbar-type` holds the active module's items and is hidden while no document is open.
- **Wording and icons:** the type supplies the icon in the tree and the bin; an unknown type gets a generic icon and "Unsupported document type" when clicked.

## Consequences
A new document type is one module, one registry entry and one PHP constant. The Markdown libraries (marked, DOMPurify, CodeMirror) are still classic scripts in the page. Code that mixes the item kind and the document type calls the latter `docType`.

## Update (December 2026)
The host described above is now: `type-host.js` (mounting and switching the type modules), `controls.js` (toolbar button states), and for the open document `open-document.js` (the pure lifecycle: open, close, dirty state, drafts and autosave, save with the 409 dialog, the discard prompt, the last-request-wins counter) with its wiring module `document.js`; `session.js`, `documents.js` and `save.js` no longer exist. Creation is one `+` button that opens the create menu (one entry per creatable type, then New folder) instead of one button per type. The module contract and the decisions about the data are unchanged.
