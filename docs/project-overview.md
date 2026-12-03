# Notebook: current state

A private, multi-user notebook built with plain PHP 8.4 (no framework) and MySQL 8. The UI looks like VS Code: a tree of folders and notes on the left, one editor on the right. This file describes what exists today. The original requirements are in `docs/mvp-requirements.md`. Bug and change briefs are in `docs/issues/`, decisions in `docs/adr/`, terms in `GLOSSARY.md`.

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
- Foreign keys cascade: deleting a user removes everything of theirs, deleting a folder removes its subfolders and notes.
- Ownership, the cycle check and the depth cap are enforced in PHP (`FolderGraph`, `BulkSelection` and the controllers), not by the database.
- Items sort by name or title, then creation time.
- Folder creation, `/api/move/` and `/api/delete/` take a per-user lock (`SELECT ... FOR UPDATE` on the user row) inside their transaction, so two concurrent requests can't both pass the cycle or depth check. The frontend (`js/graph.js`) also guards `ancestorsOf` and `descendantFolderIds` against cycles.
- Folders can be nested at most 64 levels deep (`FolderGraph::MAX_DEPTH`); a deeper create or move gives 400. `/api/move/` checks cycles and depth in memory and moves with bulk `UPDATE`s, so its cost doesn't grow with depth.
- `updated_at` is returned as ISO 8601 with microseconds and `+00:00`. The conflict check compares that exact string.

## Pages and API
All API endpoints return JSON, also for errors and 404s. Without a session they return 401 (checked before CSRF). Another user's item returns 404, the same as a missing one. A wrong method gives 405 with `Allow` after the login check. Unsafe requests (POST, PUT, PATCH, DELETE) must carry the session's token in the `X-CSRF-Token` header (forms use the `csrf_token` field), else 403.

| Route | Methods | Purpose |
|---|---|---|
| `/` | GET | The notebook page. It redirects to `/accounts/login/?next=/` when logged out. |
| `/accounts/login/` | GET, POST | Login form. POST needs `csrf_token`; `next` is only followed for same-site paths. |
| `/accounts/logout/` | POST | Ends the session. |
| `/api/tree/` | GET | All of the user's folders and notes, without bodies. |
| `/api/folders/` | POST | Create `{name, parent?}`. |
| `/api/folders/<uuid>/` | GET, PATCH, DELETE | Read with `folder_count` and `note_count` (for the delete confirmation), rename `{name}`, delete. |
| `/api/notes/` | POST | Create an "Untitled" note `{folder?}`. |
| `/api/notes/<uuid>/` | GET, PUT, DELETE | Read, save `{title, body, updated_at, force?}`, delete. |
| `/api/move/` | POST | Move `{items: [{type, id}], target: <folder id> or null}` in one transaction. Returns `{moved: {folders, notes}}`. Cycles give 400, foreign or missing items give 404 and nothing changes. Does not change `updated_at`. |
| `/api/delete/` | POST | Delete `{items: [{type, id}]}` in one transaction. Returns `{deleted: {folders, notes}}`. |

Rules:
- **Conflict check:** `PUT` must send the `updated_at` it loaded. If it differs from the server's, the response is 409 with `current`. `force: true` skips the check (overwrite). A save always moves `updated_at` forward.
- **Validation:** titles, names and bodies must be strings. Names and titles are trimmed and limited to 255 characters. A blank note title becomes "Untitled". A `parent`, `folder` or item id that isn't a valid UUID string gives 400. Bulk requests take 1 to 1000 items. Malformed or deeply nested JSON gives 400. Validation runs before the conflict check and before 404s.
- **Sessions:** stored in the `sessions` table; the cookie holds a random value (only its SHA-256 is stored). It is `session` over HTTP and `__Host-session` over HTTPS (then `Secure`, `Path=/`, no `Domain`; only that name is accepted on HTTPS), always `HttpOnly` and `SameSite=Lax`. The id is regenerated at login. Logged-in sessions expire after 14 days without use and 30 days after login at the latest; anonymous ones (created for the login form's CSRF token) after 60 minutes, and there are at most 10,000 anonymous rows (the oldest are dropped first). A password change deletes the user's sessions. Logout sends `Clear-Site-Data: "storage"`.
- **Usernames:** after trimming they must be valid UTF-8, 1 to 150 characters, with no control, zero-width or other invisible characters (`Username::normalize`). MySQL's collation ignores such characters when comparing, so lookalike names are refused at creation and never log in.
- **Login form:** after a failed or locked-out login the form keeps the typed username (only names that satisfy the username rule, escaped) and focuses the password field. The password is never echoed.
- **Login rate limit:** every attempt is recorded before the password is checked (so parallel requests can't slip through). More than 5 attempts per username and IP, or more than 20 per IP across all usernames, within 15 minutes give 429 until the window passes. A successful login clears that username's attempts; attempts older than 15 minutes are pruned. Names that break the username rule count under a hashed key (`invalid:` plus SHA-256), so they can't dodge the limit or lock out a real account.
- **Behind a reverse proxy:** set `TRUST_PROXY=1` only if a proxy you control sets `X-Forwarded-Proto` and `X-Forwarded-For`. Then HTTPS detection (cookie name, `Secure`, HSTS) uses the last `X-Forwarded-Proto` value and the rate limits use the last `X-Forwarded-For` entry. With the default `0` both headers are ignored, so they can't be spoofed.
- **Accounts:** created on the command line (`bin/create-user.php`). There is no signup page, web admin or password reset. Passwords use Argon2id (bcrypt as a fallback). A login for an unknown name is checked against a fixed dummy hash (`UserRepository::DUMMY_HASH`), so it takes as long as a wrong password for a real user. Regenerate that constant if the hash algorithm or its cost changes.
- **Errors and limits:** `index.php` hides PHP errors and answers a failed startup (for example the database is down) with a plain 500 that still has the security headers. A request with `Content-Length` over 2 MiB gets 413. Run `php` with `-c php-dev.ini`, otherwise PHP prints its startup warning for oversized bodies before any code can run. Deleting folders (single, bulk or a whole user) goes level by level, deepest first, because MySQL stops foreign key cascades after 15 levels.
- **Headers:** every response carries `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: same-origin` and a Content Security Policy (`script-src 'self'`, inline styles allowed for CodeMirror). Every response also has `Cache-Control: no-store`, and responses to HTTPS requests carry `Strict-Transport-Security: max-age=31536000; includeSubDomains`.

## Frontend behavior (`public/static/notes/js/`)
- **Modules:** native ES modules, no build step. `templates/index.php` loads the vendored classic scripts (`marked`, `DOMPurify`, `NotebookEditor` globals) and then `<script type="module" src="/static/notes/js/main.js">`. `state.js` (state, `el` DOM refs, flags, hooks), `api.js` (`api`, `setStatus`), `drafts.js` (localStorage drafts, orphan cleanup), `graph.js` (`ancestorsOf`, `descendantFolderIds`, `targetFolderId`), `selection.js` (selection logic, no rendering), `view-state.js` (sessionStorage view save/restore), `editor.js` (CodeMirror, dirty state, preview, open/close/save, `refreshControls`), `download.js`, `dragdrop.js`, `tree.js` (`renderTree`, rows, icons), `actions.js` (create, rename, delete), `main.js` (`loadTree`, event wiring, startup).
- **Adding frontend code:** put it in the module that owns the concern, or add a new file in `js/` and import it with a relative path including `.js`. Imports must stay acyclic: low-level modules (state, api, drafts, graph, selection, editor, dragdrop) must not import `tree.js`, `actions.js` or `main.js`. To re-render the tree or reload data from a low-level module, call `hooks.renderTree()` / `hooks.loadTree()` from `state.js`; `main.js` sets them at startup. Shared mutable flags live in the `flags` object (an importer can't reassign an exported `let`).
- **Icons:** inline Lucide SVGs (MIT), no icon library or CDN. Toolbar buttons Save, New note, New folder, Rename and Delete are icon-only, with `aria-label` and `title` tooltips; Log out keeps its text. Tree rows show a chevron (rotated when open), an open or closed folder icon (amber) and a note icon (blue-gray). Save is blue when enabled; Delete turns red on hover.
- **Tree:** a click selects. Folders expand and collapse only via the chevron or a double-click on the row. Labels use `textContent`.
- **New note, New folder:** created in the selected folder, or in the selected note's folder, or at the root when nothing is selected. A new note is created on the server at once as "Untitled" and opened.
- **Rename:** folders only (button or F2). A note's title changes only through Save. **Delete:** notes and folders. A folder delete confirms and states the number of notes and subfolders.
- **Multi-select:** click selects one item. Cmd/Ctrl-click toggles an item without opening a note. Shift-click selects the visible range from the anchor (Cmd/Ctrl+Shift adds it). Escape clears the selection (not while typing in the title or editor). Rename needs exactly one folder; Delete works on the whole selection with one confirmation that counts everything, folder contents included. See `GLOSSARY.md`.
- **Drag and drop:** rows are draggable. Drop on a folder row or on the empty space below the tree (top level). Dragging a selected item moves the whole selection; dragging an unselected one selects only it. Folders can't go into themselves or their own subfolders (no highlight). The target folder expands and the moved items stay selected. An open note stays open. Mouse only.
- No tabs: one note is open at a time.
- **Editor:** single-line title above a CodeMirror 6 editor (dark theme, Markdown with highlighted fenced code in 12 languages, line wrapping, undo, search). VS Code line shortcuts work: Alt+Up/Down moves lines, Shift+Alt+Up/Down copies them. A live preview is rendered by `marked` and sanitized by DOMPurify. `#body` is the editor's contenteditable element. `body.value` exported by `js/editor.js` is a shim over the editor (get/set text).
- **Download:** the toolbar button after Save (enabled while a note is open) downloads the current editor text, including unsaved edits, as `<title>.md`, built in the browser. The file name comes from the current title: characters invalid in file names are removed, whitespace is collapsed, edge dots are trimmed, an empty name becomes "Untitled", Windows reserved names (also with an extension, `con.txt`) get a `_` prefix, and it is cut to 100 characters. `.md` is appended unless the name already ends in a dot plus 1 to 5 letters or digits (`report.txt`, `v1.2`). It does not save the note.
- **Save:** manual, with the button or Ctrl/Cmd+S. It writes title and body together. It is enabled only when the note differs from its saved text.
- **Conflict (409):** a confirm dialog offers overwrite (`force`) or keep editing.
- **Reload:** the view is restored from `sessionStorage` (`notebook:<userId>:ui`): expanded folders, the selection with its anchor and the open note (reopened through the normal flow, so a draft prompt can appear). It is per tab, not shared between tabs, and deleted on logout. Missing items are skipped and corrupt data is ignored.
- **Drafts:** edits autosave to `localStorage` after 300 ms under `notebook:<userId>:draft:<noteId>`, with `{title, body, base, savedAt}`.
  - On opening a note, a draft that differs and is newer (same base version, or saved after the server's `updated_at`) triggers a restore prompt. Otherwise it is deleted.
  - A dirty note shows a dot in the tree. When the text matches the saved version again, the draft and the dot are removed at once.
  - Opening another note or creating a note while the open one is dirty asks for confirmation, then deletes the draft. Cancel keeps everything.
  - Closing the tab warns if a draft of an existing note exists (`liveDraftIds`). Logout warns about those too, and deletes all drafts.
  - When the tree loads, drafts of the user whose note no longer exists are deleted.

## Tests
- API: PHPUnit in `tests/`, in-process against `notebook_test`: `vendor/bin/phpunit --no-coverage` (about 250 tests, about 2 min). Install with `composer install` after `docker compose up -d`.
- UI: PHPUnit tests in `tests/Ui/` (testsuite `ui`, library `playwright-php/playwright`), headless Chromium against a `php -S` that each test class starts itself: `vendor/bin/phpunit --testsuite ui` (119 tests, about 2 min). Plain `vendor/bin/phpunit` runs only the API suite. Run `vendor/bin/playwright-install chromium firefox` once (Node 20+ is needed for the Playwright bridge); one double-click test also runs in Firefox. Fixtures use PDO (`Db`, `Folder`, `Note`, `User` in `tests/Ui/`). The library has no download API, so an init script records client-side downloads; `waitForFunction` is replaced by polling `evaluate()` because the CSP blocks eval.
- Not covered: the native `beforeunload` tab-close warning, and the F2 shortcut.
- Project rules (in `AGENTS.md`): test-driven development, a feature branch per feature, tests at API and UI level, the `tester` subagent writes and runs tests.

## Known gaps
- Moving items by touch or keyboard is not supported. Hovering a collapsed folder while dragging does not expand it.
- The Content Security Policy allows inline styles (CodeMirror injects them). A nonce would tighten it.
- Drafts stay in `localStorage` as plaintext after a session expires or a logout in another tab.
- The conflict dialog can't show the server version next to yours.
- Development defaults: the MySQL credentials are `notebook/notebook`, there is no HTTPS or production web server setup, and `Secure` cookies only work behind HTTPS. Fix all of these before any deployment.
- The old Django data was not migrated, and the old database file has been deleted.
