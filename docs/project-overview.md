# Notebook: current state

A private, multi-user notebook built with plain PHP 8.4 (no framework) and MySQL 8. The UI looks like VS Code: a tree of folders and notes on the left, one editor on the right. This file describes what exists today. Related: `development.md` (setup, commands, pitfalls), `api.md` (HTTP API), `deployment.md` (production checklist), decisions in `adr/`, change briefs in `issues/`, terms in `../GLOSSARY.md`, original requirements in `mvp-requirements.md`.

Scope: local development only (`php -c php-dev.ini -S`, MySQL in Docker). Production setup, HTTPS and deployment are not done.

## Layout
- `public/`: web root. `index.php` is the front controller, `router.php` is the router script for `php -S` (serves files under `static/` directly). `static/notes/` holds `js/` (the frontend as native ES modules, entry point `js/main.js`, see "Frontend behavior"), `style.css` and `vendor/` (`marked.min.js`, `purify.min.js`, `codemirror.bundle.js`; vendored, no CDN, no build step).
- `src/` (namespace `Notebook\`), grouped by role:
  - HTTP plumbing: `App` (wires everything and handles requests), `Router`, `Request`, `Response`, `SecurityHeaders`, `View`.
  - Auth: `Auth` (session login and CSRF check), `Sessions`, `UserRepository`, `Username`, `AuthController` (login, logout, rate limit), `PageController` (the notebook page).
  - API: `ApiGuard` wraps every JSON route (401, 403, 405, and `ValidationFailed` and `NotFound` become 400 and 404). One controller per area: `TreeController`, `FolderController`, `NoteController`, `BulkController` (move and delete). `Input` validates request data, `Presenter` shapes the JSON.
  - Tree rules: `FolderGraph` (pure, in memory: depth, ancestors, descendants, cycle and depth checks) and `BulkSelection` (which selected items really act). They need no database and are unit tested directly.
  - Data access: `FolderRepository`, `NoteRepository` (every query is owner-scoped; `ChunkedIds` splits long `IN` lists), `Database` (`connect`, `transaction`), `Migrator`, `Config`, `Uuid`.
  - To add an API area: write a controller with a `register(Router, ApiGuard)` method, add it in `App::registerApi()`, put new queries in a repository and new rules in a pure class like `FolderGraph`.
- `templates/`: `index.php` (the page) and `login.php` (a dark card using the same `style.css` as the app; its rules are at the end of that file, under `/* Login page */`). Output is escaped with `View::e()`.
- `migrations/*.sql`: the schema, applied in file order by `php bin/migrate.php` (`--test` for the test database).
- `bin/`: `create-user.php`, `set-password.php`, `delete-user.php`, `migrate.php`.
- `docker-compose.yml` + `docker/mysql-init/`: MySQL 8.4 on `127.0.0.1:3307` with databases `notebook` and `notebook_test`. Configuration is in `.env` (see `.env.example`).
- `tools/vendor/`: pins `marked` and `dompurify` (exact versions, lockfile with integrity hashes). Rebuild the vendored `marked.min.js` and `purify.min.js` with `cd tools/vendor && npm ci && npm run build` (needs Node); `tests/VendorFilesTest.php` checks that the files match the lockfile. The preview sanitizes with DOMPurify and forbids `<style>`.
- `tools/codemirror/`: source of the CodeMirror bundle. Rebuild with `cd tools/codemirror && npm ci && npm run build` (needs Node). The output `public/static/notes/vendor/codemirror.bundle.js` is committed.
- `tests/`: PHPUnit API tests. `tests/Ui/`: PHPUnit + Playwright UI tests (testsuite `ui`).
- `.opencode/agents/`: project agents `security` (read-only reviewer on Claude Opus), `issue-manager` (interviews the user, writes briefs to `docs/issues/`) and `tester`.

## Data model
Tables (InnoDB, utf8mb4): `users`, `folders`, `notes`, `sessions`, `login_attempts`, `schema_migrations`.
- `folders`: UUID `id` (`CHAR(36)`, v4 made in PHP), `owner_id`, optional `parent_id` (nested), `name` (max 255), `created_at`.
- `notes`: UUID `id`, `owner_id`, optional `folder_id` (null means top level), `title` (max 255, default "Untitled"), `body` (`LONGTEXT`), `created_at`, `updated_at` (`DATETIME(6)`, UTC).
- Foreign keys cascade: deleting a user removes everything of theirs, including the bin. Deleting a folder or note through the app is a soft delete (`deleted_at`, migration 004, see ADR 0010); binned items are removed for good only by "Empty bin" (`DELETE /api/bin/`).
- Ownership, the cycle check and the depth cap are enforced in PHP (`FolderGraph`, `BulkSelection` and the controllers), not by the database.
- Items sort by name or title, then creation time.
- Folder creation, `/api/move/` and `/api/delete/` take a per-user lock (`SELECT ... FOR UPDATE` on the user row) inside their transaction, so two concurrent requests can't both pass the cycle or depth check. The frontend (`js/graph.js`) also guards `ancestorsOf` and `descendantFolderIds` against cycles.
- Folders can be nested at most 64 levels deep (`FolderGraph::MAX_DEPTH`); a deeper create or move gives 400. `/api/move/` checks cycles and depth in memory and moves with bulk `UPDATE`s, so its cost doesn't grow with depth.
- `updated_at` is returned as ISO 8601 with microseconds and `+00:00`. The conflict check compares that exact string.

## Pages and API
Full reference with examples and error codes: `api.md`. In short: all `/api/` endpoints return JSON (also for errors), need a session (401 first), unsafe methods need the `X-CSRF-Token` header (403), and another user's item looks like a missing one (404).

| Route | Methods | Purpose |
|---|---|---|
| `/` | GET | The notebook page. It redirects to `/accounts/login/?next=/` when logged out. |
| `/accounts/login/` | GET, POST | Login form. |
| `/accounts/logout/` | POST | Ends the session. |
| `/api/tree/` | GET | All of the user's folders and notes, without bodies. |
| `/api/folders/`, `/api/folders/<uuid>/` | POST; GET, PATCH, DELETE | Create, read (with counts), rename, delete folders. |
| `/api/notes/`, `/api/notes/<uuid>/` | POST; GET, PUT, DELETE | Create, read, save (with the `updated_at` conflict check), delete notes. |
| `/api/move/`, `/api/delete/` | POST | Move or delete (to the bin) several items in one transaction. |
| `/api/bin/`, `/api/bin/notes/<uuid>/`, `/api/bin/restore/` | GET; GET; POST | List the bin, read a binned note, restore an item. |

Other rules, in short:
- **Security** (sessions, CSRF, usernames, passwords, login limits, proxies, headers, error handling): `adr/0003-security-model.md`. Production notes: `deployment.md`.
- **Accounts** are created on the command line (`bin/create-user.php`); there is no signup page, web admin or password reset.
- **Conflict check:** a note save must send the `updated_at` it loaded; if it differs, the answer is 409 with the server's note. A move never changes `updated_at`.
- **Limits:** folders nest at most 64 levels, bulk requests take 1 to 1000 items, request bodies are limited to 2 MiB.
- **Proxy:** `TRUST_PROXY=1` only behind a proxy you control that sets the forwarded headers.

## Frontend behavior (`public/static/notes/js/`)
- **Modules:** native ES modules, no build step. `templates/index.php` loads the vendored classic scripts (`marked`, `DOMPurify`, `NotebookEditor` globals) and then `<script type="module" src="/static/notes/js/main.js">`. `state.js` (state, `el` DOM refs, flags, hooks), `api.js` (`api`, `setStatus`; a network error returns status 0 and every error message then reads "Server not reachable" until the next response), `drafts.js` (localStorage drafts, orphan cleanup), `graph.js` (`ancestorsOf`, `descendantFolderIds`, `targetFolderId`), `selection.js` (selection logic, no rendering), `layout.js` (compact breakpoint), `note-url.js` (note URL and page title), `sidebar.js` (sidebar toggle and overlay), `view-state.js` (sessionStorage view and localStorage expanded-folders save/restore), `editor.js` (CodeMirror, dirty state, preview, open/close/save, `refreshControls`), `markdown.js` (Markdown to HTML with `data-line-start`/`data-line-end` on every top-level block), `scroll-map.js` (pure line/scroll math, unit tested with node), `scroll-sync.js` (keeps editor and preview scrolled together), `view-mode.js` (editor / split / preview layout), `download.js`, `dragdrop.js`, `tree.js` (`renderTree`, rows, icons), `actions.js` (create, rename, delete), `main.js` (`loadTree`, event wiring, startup).
- **Adding frontend code:** put it in the module that owns the concern, or add a new file in `js/` and import it with a relative path including `.js`. Imports must stay acyclic: low-level modules (state, api, drafts, graph, selection, editor, dragdrop) must not import `tree.js`, `actions.js` or `main.js`. To re-render the tree or reload data from a low-level module, call `hooks.renderTree()` / `hooks.loadTree()` from `state.js`; `main.js` sets them at startup. Shared mutable flags live in the `flags` object (an importer can't reassign an exported `let`).
- **Icons:** inline Lucide SVGs (MIT), no icon library or CDN. Toolbar buttons Save, New note, New folder, Rename and Delete are icon-only, with `aria-label` and `title` tooltips; Log out keeps its text. Tree rows show a chevron (rotated when open), an open or closed folder icon (amber) and a note icon (blue-gray). Save is blue when enabled; Delete turns red on hover.
- **Tree:** a click selects. Folders expand and collapse only via the chevron or a double-click on the row. Labels use `textContent`.
- **New note, New folder:** created in the selected folder, or in the selected note's folder, or at the root when nothing is selected. A new note is created on the server at once as "Untitled" and opened.
- **Rename:** folders only (button or F2). A note's title changes only through Save. **Delete:** notes and folders. A folder delete confirms and states the number of notes and subfolders.
- **Multi-select:** click selects one item. Cmd/Ctrl-click toggles an item without opening a note. Shift-click selects the visible range from the anchor (Cmd/Ctrl+Shift adds it). Escape clears the selection (not while typing in the title or editor). Rename needs exactly one folder; Delete works on the whole selection with one confirmation that counts everything, folder contents included. See `GLOSSARY.md`.
- **Drag and drop:** rows are draggable. Drop on a folder row or on the empty space below the tree (top level). Dragging a selected item moves the whole selection; dragging an unselected one selects only it. Folders can't go into themselves or their own subfolders (no highlight). The target folder expands and the moved items stay selected. An open note stays open. Mouse only.
- No tabs: one note is open at a time.
- **Editor:** single-line title above a CodeMirror 6 editor (dark theme, Markdown with highlighted fenced code in 12 languages, line wrapping, undo, search). VS Code line shortcuts work: Alt+Up/Down moves lines, Shift+Alt+Up/Down copies them. A live preview is rendered by `marked` and sanitized by DOMPurify. `#body` is the editor's contenteditable element. `body.value` exported by `js/editor.js` is a shim over the editor (get/set text).
- **Scroll sync:** the editor and the preview scroll together, in both directions. The editor's first visible source line is the reference; the preview block it came from is aligned to the top of the preview, interpolated inside long blocks (the percentage is used at the very top and end and when there is no block map). The pane you scroll leads and the other follows without echoing back. After each re-render the preview is put back in line with the editor, and a newly opened note starts at the top in both panes. The toolbar toggle after Delete (separator, then the link icon, `aria-pressed`) switches it off and on; it is on by default, enabled while a note is open, and stored per user in `localStorage` (`notebook:<userId>:scroll-sync`; logout wipes it). Switching on aligns the preview to the editor at once. It is disabled outside split view.
- **Bin:** the sidebar (`#sidebar`) holds the tree and, below a draggable divider, the bin (`bin.js`): one row per top-level deleted item with a Restore button and the count in the header. Every delete asks "Move … to the bin?" and is a soft delete (ADR 0010). Clicking a binned note opens it read-only (title and editor locked, a "Deleted – Restore" banner, Save/Download/Delete disabled); `/notes/<id>/` of a binned note opens the same view, and Back/Forward work. Restore reveals the item in the tree; an open binned note becomes editable. Folder rows in the bin only restore. Collapsed state and height are per user in `localStorage` (`notebook:<userId>:bin`). The bin header reads "Bin (N)" with the "Empty bin" button at its right end (shown while the bin is non-empty, also when collapsed); after a confirmation it permanently deletes everything in the bin (`DELETE /api/bin/`) and closes an open binned note. In the compact layout the bin is part of the sidebar overlay.
- **Sidebar and compact layout:** the first toolbar button (`#btn-sidebar`) collapses the tree. Wide: stored per user in `localStorage` (`notebook:<userId>:sidebar`). Below 768px (compact layout) the sidebar starts collapsed and opens as an overlay (backdrop, Escape, toggle or opening a note closes it), only Editor and Preview are offered (no split; own preference `notebook:<userId>:view-mode-compact`, default editor; the Split and sync-scroll buttons are hidden) and the toolbar scrolls horizontally. Modules `layout.js` and `sidebar.js`; see ADR 0008.
- **View modes:** three toolbar buttons after the scroll-sync button (`#btn-view-editor`, `#btn-view-split`, `#btn-view-preview`, `aria-pressed` on the active one) show the editor only, both panes, or the preview only. Hiding is a CSS class on `#panes` (`view-editor` / `view-preview`); the preview keeps rendering while hidden and the title stays visible. Split is the default when nothing valid is stored. The choice is one value per user in `localStorage` (`notebook:<userId>:view-mode`: `editor`, `split`, `preview`). The buttons are disabled while no note is open, but the stored mode still applies to the layout. Switching to editor only or split focuses the editor.
- **Download:** the toolbar button after Save (enabled only while exactly one note is selected and it is the open note; a folder, several items or no selection disable it) downloads the current editor text, including unsaved edits, as `<title>.md`, built in the browser. The file name comes from the current title: characters invalid in file names are removed, whitespace is collapsed, edge dots are trimmed, an empty name becomes "Untitled", Windows reserved names (also with an extension, `con.txt`) get a `_` prefix, and it is cut to 100 characters. `.md` is appended unless the name already ends in a dot plus 1 to 5 letters or digits (`report.txt`, `v1.2`). It does not save the note.
- **Save:** manual, with the button or Ctrl/Cmd+S. It writes title and body together. It is enabled only when the note differs from its saved text.
- **Conflict (409):** a confirm dialog offers overwrite (`force`) or keep editing.
- **Note URL and title:** an open note has the URL `/notes/<id>/` (`note-url.js`). Opening a note by click or create pushes a history entry; restoring on load, closing the editor (delete) and failed opens replace it. Back and Forward (`popstate` in `main.js`) open the matching note, with the usual discard confirmation; cancelling pushes the open note's URL again. A link to a missing or foreign note loads the app with nothing open, shows "Note not found" and replaces the URL with `/`. The URL wins over the stored note on load. `document.title` is `<note title> – Notebook` (live from the title field, "Untitled" when empty) or `Notebook`. See ADR 0009.
- **Reload:** the selection with its anchor and the open note (reopened through the normal flow, so a draft prompt can appear) are restored from `sessionStorage` (`notebook:<userId>:ui`). They are per tab. If a note is restored (from the URL or the stored view), the selection is replaced by exactly that note, which is also the anchor, even if a folder or several items were selected; its folders expand. Without a restored note, the stored selection is restored as is. The expanded folders are a per-user preference in `localStorage` (`notebook:<userId>:expanded`, a JSON list of folder ids): they survive new tabs and browser restarts and are shared between tabs without live sync (last write wins). Logout wipes all storage (`Clear-Site-Data`), so they reset then. Missing items are skipped (stale folder ids are dropped from the stored list) and corrupt data is ignored.
- **Drafts:** edits autosave to `localStorage` after 300 ms under `notebook:<userId>:draft:<noteId>`, with `{title, body, base, savedAt}`.
  - On opening a note, a draft that differs and is newer (same base version, or saved after the server's `updated_at`) triggers a restore prompt. Otherwise it is deleted.
  - A dirty note shows a dot in the tree. When the text matches the saved version again, the draft and the dot are removed at once.
  - Opening another note or creating a note while the open one is dirty asks for confirmation, then deletes the draft. Cancel keeps everything.
  - Closing the tab warns if a draft of an existing note exists (`liveDraftIds`). Logout warns about those too, and deletes all drafts.
  - When the tree loads, drafts of the user whose note no longer exists are deleted.

## Tests
- API: PHPUnit in `tests/`, in-process against `notebook_test`: `vendor/bin/phpunit --no-coverage` (about 590 tests, about 3 min). Install with `composer install` after `docker compose up -d`.
- UI: PHPUnit tests in `tests/Ui/` (testsuite `ui`, library `playwright-php/playwright`), headless Chromium against a `php -S` that each test class starts itself: `vendor/bin/phpunit --testsuite ui` (about 150 tests, about 2.5 min). Plain `vendor/bin/phpunit` runs only the API suite. Run `vendor/bin/playwright-install chromium firefox` once (Node 20+ is needed for the Playwright bridge); one double-click test also runs in Firefox. Fixtures use PDO (`Db`, `Folder`, `Note`, `User` in `tests/Ui/`). The library has no download API, so an init script records client-side downloads; `waitForFunction` is replaced by polling `evaluate()` because the CSP blocks eval.
- Not covered: the native `beforeunload` tab-close warning, and the F2 shortcut.
- Never run the two suites at the same time (they share `notebook_test`). Strategy: `adr/0006-test-strategy.md`; pitfalls: `development.md`.

## Known gaps
- Moving items by touch or keyboard is not supported. Hovering a collapsed folder while dragging does not expand it.
- The Content Security Policy allows inline styles (CodeMirror injects them). A nonce would tighten it.
- Drafts stay in `localStorage` as plaintext after a session expires or a logout in another tab.
- The conflict dialog can't show the server version next to yours.
- Development defaults: the MySQL credentials are `notebook/notebook` and there is no production web server setup. See `deployment.md`.
- No password-change page and no password policy beyond "not empty".
- The old Django data was not migrated, and the old database file has been deleted.
