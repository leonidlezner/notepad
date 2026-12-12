# Notebook: current state

A private, multi-user notebook built with plain PHP 8.4 (no framework) and MySQL 8. The UI looks like VS Code: a tree of folders and notes on the left, one editor on the right. This file describes what exists today. Related: `development.md` (setup, commands, pitfalls), `api.md` (HTTP API), `deployment.md` (production checklist), decisions in `adr/`, change briefs in `issues/`, terms in `../GLOSSARY.md`, original requirements in `mvp-requirements.md`.

Scope: local development only (`php -c php-dev.ini -S`, MySQL in Docker). Production setup, HTTPS and deployment are not done.

## Layout
- `public/`: web root. `index.php` is the front controller, `router.php` is the router script for `php -S` (serves files under `static/` directly). `static/notes/` holds `js/` (the frontend as native ES modules, entry point `js/main.js`, see "Frontend behavior"), `style.css` and `vendor/` (`marked.min.js`, `purify.min.js`, `codemirror.bundle.js`; vendored, no CDN, no build step).
- `src/` (namespace `Notebook\`), grouped by role:
  - HTTP plumbing: `App` (wires everything and handles requests), `Router`, `Request`, `Response`, `SecurityHeaders`, `View`.
  - Auth: `Auth` (session login and CSRF check), `Sessions`, `UserRepository`, `Username`, `AuthController` (login, logout, rate limit), `PageController` (the notebook page).
  - API: `ApiGuard` wraps every JSON route (401, 403, 405, and `ValidationFailed` and `NotFound` become 400 and 404). One controller per area: `TreeController`, `FolderController`, `NoteController`, `BulkController` (move and delete), `BinController` (list, read a binned note, restore, empty the bin). `Input` validates request data, `Presenter` shapes the JSON.
  - Tree rules: `FolderGraph` (pure, in memory: depth, ancestors, descendants, cycle and depth checks) and `BulkSelection` (which selected items really act). The bin's restore rules are `Trash` (pure) and `TrashService` (move to the bin, restore and empty under the user's lock: `bin` serves `DELETE /api/notes/<id>/`, `DELETE /api/folders/<id>/` and `POST /api/delete/`, restore and empty serve `BinController`). They need no database and are unit tested directly.
  - Data access: `FolderRepository`, `NoteRepository` (every query is owner-scoped; `ChunkedIds` splits long `IN` lists), `Database` (`connect`, `transaction`), `Migrator`, `Config`, `Uuid`.
  - To add an API area: write a controller with a `register(Router, ApiGuard)` method, add it in `App::registerApi()`, put new queries in a repository and new rules in a pure class like `FolderGraph`.
- `templates/`: `index.php` (the page) and `login.php` (a dark card using the same `style.css` as the app; its rules are at the end of that file, under `/* Login page */`). Output is escaped with `View::e()`.
- `migrations/*.sql`: the schema, applied in file order by `php bin/migrate.php` (`--test` for the test database).
- `bin/`: `create-user.php`, `set-password.php`, `delete-user.php`, `migrate.php`, `backup.php` (SQL dump of the whole database), `sonar-issues.php` (open SonarQube Cloud issues), and the test helpers `test-ui.php` (parallel UI runner) and `test-changed.php` (runs the suites a change needs).
- `docker-compose.yml` + `docker/mysql-init/`: MySQL 8.4 on `127.0.0.1:3307` with databases `notebook` and `notebook_test`. Configuration is in `.env` (see `.env.example`).
- `tools/vendor/`: pins `marked` and `dompurify` (exact versions, lockfile with integrity hashes). Rebuild the vendored `marked.min.js` and `purify.min.js` with `cd tools/vendor && npm ci && npm run build` (needs Node); `tests/VendorFilesTest.php` checks that the files match the lockfile. The preview sanitizes with DOMPurify and forbids `<style>`.
- `tools/lint/` and `phpstan.neon`: ESLint for the frontend modules (exact versions, lockfile; `npm ci` there, then `composer lint:js`) and PHPStan level 8 for `src/` and `bin/` (`composer analyse`). `composer check` runs both plus the suites a change needs.
- `tools/excalidraw/`: source of the vendored Excalidraw bundle (`@excalidraw/excalidraw`, `react`, `react-dom`, `esbuild`, exact versions, lockfile, `overrides` for patched `lodash-es` and `nanoid`). `npm ci && npm run build` writes `public/static/notes/vendor/excalidraw/` (about 5.5 MB: JS, CSS, fonts), which is committed. See ADR 0013.
- `tools/codemirror/`: source of the CodeMirror bundle. Rebuild with `cd tools/codemirror && npm ci && npm run build` (needs Node). The output `public/static/notes/vendor/codemirror.bundle.js` is committed.
- `tests/`: PHPUnit API tests. `tests/Ui/`: PHPUnit + Playwright UI tests (testsuite `ui`).
- `.opencode/agents/`: project agents `security` (read-only reviewer on Claude Opus), `issue-manager` (interviews the user, writes briefs to `docs/issues/`) and `tester`.

## Data model
Tables (InnoDB, utf8mb4): `users`, `folders`, `notes`, `sessions` (with a `remember` flag, migration 007), `login_attempts`, `user_libraries` (one Excalidraw library per user, migration 006), `link_preview_hits` (rate limit of the link preview, migration 008), `link_preview_images` (downloaded preview images, migration 009), `schema_migrations`.
- `folders`: UUID `id` (`CHAR(36)`, v4 made in PHP), `owner_id`, optional `parent_id` (nested), `name` (max 255), `created_at`, `deleted_at` (null while live; set on every item of a deleted subtree).
- `notes`: UUID `id`, `owner_id`, optional `folder_id` (null means top level), `type` (`markdown` default, `excalidraw`, `feed`; migration 005, fixed at creation, ADR 0012), `title` (max 255, default "Untitled"), `body` (`LONGTEXT`), `created_at`, `updated_at` (`DATETIME(6)`, UTC), `deleted_at` (null while live).
- Foreign keys cascade: deleting a user removes everything of theirs, including the bin. Deleting a folder or note through the app is a soft delete (`deleted_at`, migration 004, see ADR 0010); binned items are removed for good only by "Empty bin" (`DELETE /api/bin/`).
- Ownership, the cycle check and the depth cap are enforced in PHP (`FolderGraph`, `BulkSelection` and the controllers), not by the database.
- Items sort by name or title, then creation time.
- Folder creation, single note and folder delete, `/api/move/`, `/api/delete/`, restore and empty bin take a per-user lock (`SELECT ... FOR UPDATE` on the user row) inside their transaction, so two concurrent requests can't both pass the cycle or depth check. The frontend (`js/tree-graph.js`) also guards `ancestorsOf` and `descendantFolderIds` against cycles.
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
| `/api/library/` | GET, PUT | The user's Excalidraw library (reusable shapes). |
| `/api/link-preview/` | POST | Title, description, site name and image of a URL, for feed entry cards (ADR 0015). |
| `/api/link-preview/image/<id>/` | GET | The stored preview image (JPEG) of the signed-in user. |

Other rules, in short:
- **Security** (sessions, CSRF, usernames, passwords, login limits, proxies, headers, error handling): `adr/0003-security-model.md`. Production notes: `deployment.md`.
- **Accounts** are created on the command line (`bin/create-user.php`); there is no signup page, web admin or password reset.
- **Conflict check:** a note save must send the `updated_at` it loaded; if it differs, the answer is 409 with the server's note. A move never changes `updated_at`.
- **Limits:** folders nest at most 64 levels, bulk requests take 1 to 1000 items, request bodies are limited to 2 MiB.
- **Proxy:** `TRUST_PROXY=1` only behind a proxy you control that sets the forwarded headers.

## Frontend behavior
The browser side (modules, tree and selection, layout, document types, saving and recovery) is described in `frontend.md`.

## Tests
- API: PHPUnit in `tests/`, in-process against `notebook_test`: `vendor/bin/phpunit --no-coverage` (about 740 tests, about 2.5 min). Install with `composer install` after `docker compose up -d`. Fixture users come from `TestUsers` (password hash computed once per process) and alice's session is inserted directly, so only the login tests pay for hashing; `TestDatabase::reset` clears the tables with `DELETE` (auto-increment tables are truncated).
- UI: PHPUnit tests in `tests/Ui/` (testsuite `ui`, library `playwright-php/playwright`), headless Chromium against one `php -S` per process: `php bin/test-ui.php` runs the classes in 3 parallel workers, each on its own database `notebook_test_N` (about 410 tests, about 1.3 min); `vendor/bin/phpunit --testsuite ui` runs them in one process (about 3.5 min). `openApp()` opens the app through a session cookie; `login()` uses the real form. Plain `vendor/bin/phpunit` runs only the API suite. Run `vendor/bin/playwright-install chromium firefox` once (Node 20+ is needed for the Playwright bridge); one double-click test also runs in Firefox. Fixtures use PDO (`Db`, `Folder`, `Note`, `User` in `tests/Ui/`). The library has no download API, so an init script records client-side downloads; `waitForFunction` is replaced by polling `evaluate()` because the CSP blocks eval.
- `php bin/test-changed.php [--run]` prints (or runs) the suites a change needs: documentation only needs none, frontend files only the UI suite, everything else both.
- Pure unit tests without a database: `FolderGraphTest`, `BulkSelectionTest`, `TrashTest` (the bin's restore rules), and the node-run module tests (`ScrollMapTest`, `EventsTest`, `YoutubeIdTest`, `PreferenceTest`, `DividerTest`, `TreeModelTest`, `TreeSelectionTest`, `TreeOperationsTest`, `OpenDocumentTest`, `PageLifecycleTest`, `FeedEntriesTest`; they share the `RunsNode` trait and the drivers in `tests/js/`). UI tests wait for observable state (`settle()`, `waitForDialog()`); see `development.md`.
- Not covered: the native `beforeunload` tab-close warning.
- Never run two commands on the same test database at once. Strategy: `adr/0006-test-strategy.md`; pitfalls: `development.md`.

## Known gaps
- Moving items by touch or keyboard is not supported. Hovering a collapsed folder while dragging does not expand it.
- The Content Security Policy allows inline styles (CodeMirror injects them). A nonce would tighten it.
- Drafts stay in `localStorage` as plaintext after a session expires or a logout in another tab.
- The conflict dialog can't show the server version next to yours.
- Development defaults: the MySQL credentials are `notebook/notebook` and there is no production web server setup. See `deployment.md`.
- No password-change page and no password policy beyond "not empty".
- The bin has no per-item "delete permanently"; Empty bin removes everything, with no undo. There is no automatic purge of old binned items.
- Preview highlighting has no language auto-detection, and the compact layout offers no split view.
- The favicon is SVG only (no `/favicon.ico`).
- Drawings: the library's "Publish" action cannot work (it needs Excalidraw's own servers, which the CSP blocks), while a shape is selected the panel shows one extra cell for adding the selection to the library (Excalidraw behavior), the return tab cannot always close itself (Firefox may refuse; it then says so), and the library file is fetched from `libraries.excalidraw.com` (the one CSP exception). No images (the 2 MB request limit and the 5 MB `localStorage` draft quota), no import of `.excalidraw` files, no live collaboration, no Mermaid import (the package is replaced by a stub in the bundle). The CJK fallback font is not shipped (CJK text uses system fonts). The library's "Browse libraries" link opens an external site. A drawing keeps Excalidraw's own `localStorage` entries (library, state); logout wipes them with the rest.
- The old Django data was not migrated, and the old database file has been deleted.
