# Development guide

How to set up the project, run it, test it, and what to watch out for. For what the app does, see `project-overview.md`; for the HTTP API, `api.md`; for production, `deployment.md`.

## Prerequisites
- PHP 8.4 with `pdo_mysql`, `mbstring` and `sodium` (Argon2id). Composer.
- Docker (MySQL 8.4 runs in a container; there is no MySQL on the host).
- Node 20+, used by the Playwright bridge for the UI tests and to rebuild the vendored JavaScript.

## First-time setup
1. `composer install`
2. `docker compose up -d` (MySQL on `127.0.0.1:3307`; creates the databases `notebook` and `notebook_test`)
3. `cp .env.example .env`
4. `php bin/migrate.php` (and `php bin/migrate.php --test` for the test database; the test suites also run migrations themselves)
5. `php bin/create-user.php <name>` (asks for a password; there is no signup page)
6. `vendor/bin/playwright-install chromium firefox` (only needed for the UI tests)

## Daily commands
| Task | Command |
|---|---|
| Run the app | `php -c php-dev.ini -S localhost:8000 -t public public/router.php` |
| New migration | add `migrations/NNN_name.sql` (next number), run `php bin/migrate.php` |
| CI scanning | `.github/workflows/code-scanning.yml`: CodeQL (JavaScript and the workflow files; CodeQL does not support PHP) and PHPStan, on pushes and pull requests to `main` and weekly |
| SonarQube Cloud | `sonar-project.properties` (organization, project key) and `.sonar.env` (token, git-ignored; see `.sonar.env.example`); `php bin/sonar-issues.php [--json] [--branch=X] [--pull-request=N]` lists the open issues |
| Backup | `bin/backup.php [file]` dumps the whole database as SQL (`src/Backup.php`) |
| Users | `bin/create-user.php`, `bin/set-password.php`, `bin/delete-user.php` (add `--password-stdin` or `--yes` for scripts) |
| API tests | `vendor/bin/phpunit --no-coverage` (about 2.5 min) |
| UI tests | `php bin/test-ui.php` (parallel, 3 workers, about 1.3 min; `--workers=N`) or `vendor/bin/phpunit --testsuite ui --no-coverage` (one process, about 3.5 min) |
| Suites a change needs | `php bin/test-changed.php` (prints the plan; `--run` runs it, one suite after the other). The rule is `bin/TestPlan.php`, tested by `tests/TestPlanTest.php`: a frontend change runs the node module tests (the classes that `use RunsNode;`), then the UI suite |
| One class | add `--filter <Class>` |
| All checks | `composer check`: PHP syntax, PHPStan level 8 (`phpstan.neon`), ESLint (`tools/lint`, `npm ci` there once), then the suites the change needs |
| One check | `composer lint:php`, `composer analyse`, `composer lint:js` |
| Rebuild Excalidraw | `cd tools/excalidraw && npm ci && npm run build` (writes `public/static/notes/vendor/excalidraw/`) |
| Rebuild CodeMirror | `cd tools/codemirror && npm ci && npm run build` |
| Rebuild marked and DOMPurify | `cd tools/vendor && npm ci && npm run build` |

## Configuration (`.env`)
Environment variables override the file. Keys: `APP_ENV`, `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, `DB_TEST_NAME` (tests only), `TRUST_PROXY` (`0` or `1`; see `deployment.md`). `.env` is not committed.

## Where things live
See the Layout section of `project-overview.md`. Adding an API area: a controller with `register(Router, ApiGuard)`, one line in `App::registerApi()`, queries in a repository, rules in a pure class (like `FolderGraph`). Adding frontend code: a module in `public/static/notes/js/`, imports acyclic (use the events of `events.js` to call "upwards").

## Pitfalls we ran into
- **Test speed:** `tests/TestDatabase.php` resets the database with `DELETE` (only tables with an AUTO_INCREMENT column that hold rows are truncated). `tests/TestUsers.php` hashes each fixture password once per process, and API tests create alice's session directly instead of logging in. UI tests share one `php -S` and one browser per engine, and `openApp()` opens the app with a session cookie. Tests of hashing and login use `UserRepository`, `login()` or `loginAs()`.
- **Parallel UI runs:** `bin/test-ui.php` splits the UI classes over workers, each with its own database (`notebook_test_1`, `_2`, ...) that it creates and migrates itself; the app's database user may create `notebook_test_*` (`docker/mysql-init/01-test-db.sql`; on an existing MySQL volume run `GRANT ALL PRIVILEGES ON \`notebook\\_test\\_%\`.* TO 'notebook'@'%';` once as root). The test database name comes from `DB_TEST_NAME`, and the environment overrides `.env`. More than 3 workers gains little (4 workers: 68 s, but machine load doubles and timeouts become likelier).
- **Never run two commands on the same test database at once.** `phpunit` (API, and single-process UI) resets `notebook_test`, so they break each other. Run commands one after the other, and don't run two test commands in parallel tool calls.
- **UI tests flake once in a while under machine load** (one random test, which passes when re-run alone). Re-run the class, and report it; don't hide it.
- **The CSP blocks `eval`**, so Playwright's `waitForFunction` with a string fails. The UI tests poll with `evaluate()` instead.
- **Playwright PHP has no download API.** An init script records client-side downloads (`window.__downloads`); the download tests check that.
- **In Playwright PHP, the `hasText` option of `locator()` is ignored**; use `->filter(['hasText' => ...])`.
- **MySQL's collation ignores invisible characters when comparing strings**, so a padded username could match another account. `Username::normalize` is the single rule for names.
- **MySQL stops foreign key cascades after 15 levels.** Emptying the bin (`FolderRepository::purgeBinned`) and deleting a user remove leaf folders first, round by round.
- **Deletes are soft** (ADR 0010): every new read query must filter `deleted_at IS NULL`, and `FolderRepository::parents()` (the input of `FolderGraph`) only contains live folders.
- **Rules that read the tree and then write need the per-user lock** (`UserRepository::locked()`; the lower-level `lock()` only inside an open transaction), otherwise two concurrent requests can both pass the cycle or depth check.
- **A move is not an edit.** It must not change a note's `updated_at`, or the open note gets a false conflict.
- **PHPUnit keeps finished tests in memory.** Tests release their PDO connection in `tearDown` (and run the cycle collector), or MySQL runs out of connections.
- **`php-dev.ini` is needed** so PHP doesn't print its startup warning for oversized request bodies before any code runs.
- **The global `main` CSS rule is a flex row** (app layout). Other pages that use `<main>` must override it (the login card does).
- **One class per file.** PSR-4 only finds a class by its file name, so exceptions declared at the bottom of another file are not autoloadable.
- **Browser cache after a deploy:** ES module imports (`./tree.js`) can't carry `?v=`. Browsers that cached a module before static files got `Cache-Control: no-cache` keep a stale copy and fail with "doesn't provide an export named ..." until one hard reload (Cmd/Ctrl+Shift+R). New modules are revalidated every time.
- **Upgrading Excalidraw** (`tools/excalidraw`): check the release date and `npm audit` first (rule for external libs), bump the exact versions, `npm install`, then `npm run build`. The build removes Excalidraw's `esm.sh` font fallback from the minified output with a regular expression and fails if it no longer matches exactly once; adapt `build.mjs` then. `@excalidraw/mermaid-to-excalidraw` is replaced by a stub (`src/mermaid-stub.js`) so its large dependency stack with open advisories (mermaid, langium, chevrotain, katex) is not shipped; the `overrides` in `package.json` pin patched `lodash-es` and `nanoid`, which leaves only low advisories of that stack in `npm audit`. After a build run the Excalidraw UI tests; the bundle is about 5 MB, so upgrade deliberately.
- **`.gitignore` anchors `/vendor/`** (Composer). An unanchored `vendor/` also matched `public/static/notes/vendor/`, and files there had to be force-added.
- **Naming trap: `type`.** The bulk routes use `type` for the item kind (`note`/`folder`), notes have a document `type` (`markdown`/`excalidraw`). In frontend code that mixes both (selection items, bin entries) the document type is called `docType`.
- **Create CodeMirror one frame before giving it a document.** A CodeMirror that receives a long document in the same task it was created in estimates its height badly, and scroll positions drift while it measures (the scroll-sync tests catch it). `mountType` in `type-host.js` waits a frame after mounting a module.
- **Open requests are last-request-wins** (the request counter in `open-document.js`). New code that awaits the API and then changes the editor must check it is still the latest request.
- **After editing `tools/codemirror/entry.js`** run `cd tools/codemirror && npm run build` and commit the rebuilt `public/static/notes/vendor/codemirror.bundle.js`. The editor languages and the preview highlighter share one language table there.
- **Timeouts or hangs in all UI tests usually mean machine load**, not a bug (load averages above 20 made full runs hang for 25 minutes). Check `uptime`, wait, and re-run.
- **macOS shell:** there is no `timeout` command (use `perl -e 'alarm N; exec @ARGV' cmd`), and `sed -i` needs `-i ''`.
- **Playwright/Chromium quirks:** a drag onto a nested tree row needs one extra small mouse move before `dragover` fires; `history.back()` through `evaluate()` does not wait for a `confirm` dialog, use `page->page->goBack()`; in the compact layout the collapsed sidebar is `inert`, so open the overlay before clicking tree rows.
- **UI tests don't sleep; they wait for something.** `UiPage::settle()` (two animation frames) after a click, key press, drag or resize; `waitForDialog()` after an action that opens a `confirm`; `waitForFunction`/`locator->waitFor()` for a state change; the exceptions are `UiTestCase::DEBOUNCE_MS` and similar named constants, used only to assert that nothing happens (no signal exists). Don't add a bare `waitForTimeout`. Read widths or positions only after waiting that the element has a size.
- **Pure JavaScript has node unit tests.** An ES module without DOM logic is tested by running it in node (skipped without node). The PHP side is the trait `tests/RunsNode.php`: `$this->node('<driver>.mjs', $input, $timeout = null)` runs `tests/js/<driver>.mjs` with `$input` as JSON on stdin and returns the JSON it prints; a non-zero exit fails with the driver's stderr. The drivers are plain files, linted by `composer lint:js` (node globals). `tests/js/harness.mjs` holds the shared plumbing (`readScenario`, `plain`, `flush`, `scriptedApi`, `confirmQueue`, `runSteps`); the fakes of one module stay in its driver. To add a module test: write `tests/js/<module>.mjs` that imports the module with a relative path (`../../public/static/notes/js/...`) and prints one JSON value, add a test class that `use`s `RunsNode`, calls `requireNode()` in `setUp()` when it needs the skip up front, and passes the scenario through a small builder method. Keep logic that needs no DOM in such modules (`scroll-map.js`, `events.js`, `open-document.js`, ...) so it can be tested this way.
- **Frontend call-ups go through `events.js`**, not imports (`tree:render`, `tree:reload`, `bin:render`, `controls:refresh`, `document:edited`); the event list is at the top of that file. A new event needs an owner that subscribes where it is defined.
- **Per-instance frontend modules:** `view-mode.js` and `scroll-sync.js` are factories (`createViewMode`, `createScrollSync`) called by `types/markdown.js`; don't reintroduce module-level state for a thing that belongs to one editor.
- **History position:** every entry the page pushes stores `history.state.i`, so `arrivedAt()`/`undoMove()` in `note-url.js` can undo a refused Back/Forward with `history.go` instead of pushing an entry. New code that uses `pushState` must go through `syncUrl`.
- **Other sessions share the working tree and the test database.** Check `git branch --show-current` before committing, and commit or move your work before another session switches branches. A stray `php -S` left running (for example from a manual check) is harmless but easy to forget; stop it when done.

## Working with the agents
Briefs for changes are written by the `issue-manager` agent into `docs/issues/` (finished ones move to `docs/issues/done/`). The `tester` agent writes failing tests first from a written contract and never edits application code. The `security` agent reviews and reports only.
