# Notebook: current state

A private, multi-user notebook built with Django. The UI looks like VS Code: a tree of folders and notes on the left, one editor on the right. This file describes what exists today. The original requirements are in `docs/mvp-requirements.md`. Bug and change briefs are in `docs/issues/`, decisions in `docs/adr/`, terms in `GLOSSARY.md`.

Scope: local development only (`runserver`, SQLite). Production settings, HTTPS and deployment are not done.

## Layout
- `tryout1/`: Django project (`settings.py`, `urls.py`). `urls.py` mounts `admin/`, `accounts/` (Django's built-in auth URLs) and the `notes` app at `/`.
- `notes/`: the only app.
  - `models.py`: `Folder` and `Note`.
  - `views.py`, `urls.py`: the page and the JSON API.
  - `templates/notes/index.html`: the single page. `templates/registration/login.html`: login.
  - `tools/codemirror/`: source of the CodeMirror bundle. Rebuild with `cd tools/codemirror && npm ci && npm run build` (needs Node). The output `static/notes/vendor/codemirror.bundle.js` is committed.
  - `static/notes/app.js` (all frontend logic, vanilla JS in one IIFE), `style.css`, `vendor/marked.min.js`, `vendor/purify.min.js` and `vendor/codemirror.bundle.js` (vendored, no CDN, no build step).
  - `tests.py` (API tests), `test_ui.py` (Playwright UI tests).
- `.opencode/agents/`: project agents `security` (read-only reviewer on Claude Opus) and `issue-manager` (interviews the user, writes briefs to `docs/issues/`).

## Data model
- `Folder`: UUID primary key, `owner`, optional `parent` (nested), `name` (max 255), `created_at`.
- `Note`: UUID primary key, `owner`, optional `folder` (null means top level), `title` (max 255, default "Untitled"), `body`, `created_at`, `updated_at`.
- Deleting a folder cascades to its subfolders and notes.
- `save()` calls `clean()`: a folder's parent and a note's folder must have the same owner, and a folder can't be its own ancestor. Raw `QuerySet.update()` bypasses this.
- Items sort by name or title, then creation time.
- Folders can be nested at most 64 levels deep (`MAX_FOLDER_DEPTH`); a deeper create or move gives 400. `/api/move/` checks cycles and depth in memory and moves with two bulk `UPDATE`s, so its cost doesn't grow with depth.

## Pages and API
All API endpoints return JSON. Without a session they return 401. Another user's item returns 404, the same as a missing one. Bodies are JSON and must carry the `X-CSRFToken` header.

| Route | Methods | Purpose |
|---|---|---|
| `/` | GET | The notebook page. It redirects to login when logged out. |
| `/accounts/login/`, `/accounts/logout/` | | Django auth. Logout is POST-only. |
| `/api/tree/` | GET | All of the user's folders and notes, without bodies. |
| `/api/folders/` | POST | Create `{name, parent?}`. |
| `/api/folders/<uuid>/` | GET, PATCH, DELETE | Read with `folder_count` and `note_count` (for the delete confirmation), rename `{name}`, delete. |
| `/api/notes/` | POST | Create an "Untitled" note `{folder?}`. |
| `/api/notes/<uuid>/` | GET, PUT, DELETE | Read, save `{title, body, updated_at, force?}`, delete. |
| `/api/move/` | POST | Move `{items: [{type, id}], target: <folder id> or null}` in one transaction. Returns `{moved: {folders, notes}}`. Cycles give 400, foreign or missing items give 404 and nothing changes. Does not change `updated_at`. |
| `/api/delete/` | POST | Delete `{items: [{type, id}]}` in one transaction. Returns `{deleted: {folders, notes}}`. |

Rules:
- **Conflict check:** `PUT` must send the `updated_at` it loaded. If it differs from the server's, the response is 409 with `current`. `force: true` skips the check (overwrite).
- **Validation:** titles, names and bodies must be strings. Names and titles are trimmed and limited to 255 characters. A blank note title becomes "Untitled". A `parent` or `folder` that isn't a valid UUID string gives 400. Malformed or deeply nested JSON gives 400. Validation runs before the conflict check.
- Accounts are created by an admin. There is no signup page, and password reset URLs from `django.contrib.auth.urls` are reachable.

## Frontend behavior (`app.js`)
- **Icons:** inline Lucide SVGs (MIT), no icon library or CDN. Toolbar buttons Save, New note, New folder, Rename and Delete are icon-only, with `aria-label` and `title` tooltips; Log out keeps its text. Tree rows show a chevron (rotated when open), an open or closed folder icon (amber) and a note icon (blue-gray). Save is blue when enabled; Delete turns red on hover.
- **Tree:** a click selects. Folders expand and collapse only via the chevron or a double-click on the row. Labels use `textContent`.
- **New note, New folder:** created in the selected folder, or in the selected note's folder, or at the root when nothing is selected. A new note is created on the server at once as "Untitled" and opened.
- **Rename:** folders only (button or F2). A note's title changes only through Save. **Delete:** notes and folders. A folder delete confirms and states the number of notes and subfolders.
- **Multi-select:** click selects one item. Cmd/Ctrl-click toggles an item without opening a note. Shift-click selects the visible range from the anchor (Cmd/Ctrl+Shift adds it). Escape clears the selection (not while typing in the title or editor). Rename needs exactly one folder; Delete works on the whole selection with one confirmation that counts everything, folder contents included. See `GLOSSARY.md`.
- **Drag and drop:** rows are draggable. Drop on a folder row or on the empty space below the tree (top level). Dragging a selected item moves the whole selection; dragging an unselected one selects only it. Folders can't go into themselves or their own subfolders (no highlight). The target folder expands and the moved items stay selected. An open note stays open. Mouse only.
- No tabs: one note is open at a time.
- **Editor:** single-line title above a CodeMirror 6 editor (dark theme, Markdown with highlighted fenced code in 12 languages, line wrapping, undo, search). VS Code line shortcuts work: Alt+Up/Down moves lines, Shift+Alt+Up/Down copies them. A live preview is rendered by `marked` and sanitized by DOMPurify. `#body` is the editor's contenteditable element. `el.body.value` in `app.js` is a shim over the editor.
- **Download:** the toolbar button after Save (enabled while a note is open) downloads the current editor text, including unsaved edits, as `<title>.md`, built in the browser. The file name comes from the current title: characters invalid in file names are removed, whitespace is collapsed, edge dots are trimmed, an empty name becomes "Untitled", Windows reserved names (also with an extension, `con.txt`) get a `_` prefix, and it is cut to 100 characters. `.md` is appended unless the name already ends in a dot plus 1 to 5 letters or digits (`report.txt`, `v1.2`). It does not save the note.
- **Save:** manual, with the button or Ctrl/Cmd+S. It writes title and body together. It is enabled only when the note differs from its saved text.
- **Conflict (409):** a confirm dialog offers overwrite (`force`) or keep editing.
- **Reload:** the view is restored from `sessionStorage` (`notebook:<userId>:ui`): expanded folders, the selection with its anchor and the open note (reopened through the normal flow, so a draft prompt can appear). It is per tab, not shared between tabs, and deleted on logout. Missing items are skipped and corrupt data is ignored.
- **Drafts:** edits autosave to `localStorage` after 300 ms under `notebook:<userId>:draft:<noteId>`, with `{title, body, base, savedAt}`.
  - On opening a note, a draft that differs and is newer (same base version, or saved after the server's `updated_at`) triggers a restore prompt. Otherwise it is deleted.
  - A dirty note shows a dot in the tree. When the text matches the saved version again, the draft and the dot are removed at once.
  - Opening another note or creating a note while the open one is dirty asks for confirmation, then deletes the draft. Cancel keeps everything.
  - Closing the tab warns if any draft exists. Logout warns if drafts exist and deletes them.
  - When the tree loads, drafts of the user whose note no longer exists are deleted.

## Tests
- Run with `uv run python manage.py test notes`: 194 tests, about 200 s. `notes.tests` is the API suite and is quick.
- UI tests drive headless Chromium through Django's live server. Run `uv run playwright install chromium firefox` once; one double-click test also runs in Firefox.
- Not covered: the native `beforeunload` tab-close warning, and the F2 shortcut.
- Project rules (in `AGENTS.md`): test-driven development, a feature branch per feature, tests at API and UI level, the `tester` subagent writes and runs tests.

## Known gaps
- Moving items by touch or keyboard is not supported. Hovering a collapsed folder while dragging does not expand it.
- No Content Security Policy.
- Drafts stay in `localStorage` as plaintext after a session expires or a logout in another tab.
- The conflict dialog can't show the server version next to yours.
- Settings are development defaults: the insecure secret key, `DEBUG=True`, empty `ALLOWED_HOSTS`, no HTTPS settings. Fix all of these before any deployment.
- `db.sqlite3` is gitignored. Don't commit it.
