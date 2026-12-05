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
| Users | `bin/create-user.php`, `bin/set-password.php`, `bin/delete-user.php` (add `--password-stdin` or `--yes` for scripts) |
| API tests | `vendor/bin/phpunit --no-coverage` (about 2.5 min) |
| UI tests | `php bin/test-ui.php` (parallel, 3 workers, about 1.3 min; `--workers=N`) or `vendor/bin/phpunit --testsuite ui --no-coverage` (one process, about 3.5 min) |
| Suites a change needs | `php bin/test-changed.php` (prints the plan; `--run` runs it, one suite after the other) |
| One class | add `--filter <Class>` |
| Rebuild CodeMirror | `cd tools/codemirror && npm ci && npm run build` |
| Rebuild marked and DOMPurify | `cd tools/vendor && npm ci && npm run build` |

## Configuration (`.env`)
Environment variables override the file. Keys: `APP_ENV`, `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, `DB_TEST_NAME` (tests only), `TRUST_PROXY` (`0` or `1`; see `deployment.md`). `.env` is not committed.

## Where things live
See the Layout section of `project-overview.md`. Adding an API area: a controller with `register(Router, ApiGuard)`, one line in `App::registerApi()`, queries in a repository, rules in a pure class (like `FolderGraph`). Adding frontend code: a module in `public/static/notes/js/`, imports acyclic (use `hooks` from `state.js` to call "upwards").

## Pitfalls we ran into
- **Test speed:** `tests/TestDatabase.php` resets the database with `DELETE` (only tables with an AUTO_INCREMENT column that hold rows are truncated). `tests/TestUsers.php` hashes each fixture password once per process, and API tests create alice's session directly instead of logging in. UI tests share one `php -S` and one browser per engine, and `openApp()` opens the app with a session cookie. Tests of hashing and login use `UserRepository`, `login()` or `loginAs()`.
- **Parallel UI runs:** `bin/test-ui.php` splits the UI classes over workers, each with its own database (`notebook_test_1`, `_2`, ...) that it creates and migrates itself; the app's database user may create `notebook_test_*` (`docker/mysql-init/01-test-db.sql`; on an existing MySQL volume run `GRANT ALL PRIVILEGES ON \`notebook\\_test\\_%\`.* TO 'notebook'@'%';` once as root). The test database name comes from `DB_TEST_NAME`, and the environment overrides `.env`. More than 3 workers gains little (4 workers: 68 s, but machine load doubles and timeouts become likelier).
- **Never run two commands on the same test database at once.** `phpunit` (API, and single-process UI) resets `notebook_test`, so they break each other. Run commands one after the other, and don't run two test commands in parallel tool calls.
- **UI tests flake once in a while under machine load** (one random test, which passes when re-run alone). Re-run the class, and report it; don't hide it.
- **The CSP blocks `eval`**, so Playwright's `waitForFunction` with a string fails. The UI tests poll with `evaluate()` instead.
- **Playwright PHP has no download API.** An init script records client-side downloads (`window.__downloads`); the download tests check that.
- **In Playwright PHP, the `hasText` option of `locator()` is ignored**; use `->filter(['hasText' => ...])`.
- **MySQL's collation ignores invisible characters when comparing strings**, so a padded username could match another account. `Username::normalize` is the single rule for names.
- **MySQL stops foreign key cascades after 15 levels.** Folder deletes go level by level (`FolderGraph::deletionLevels`), as does deleting a user.
- **Rules that read the tree and then write need the per-user lock** (`UserRepository::lock`), otherwise two concurrent requests can both pass the cycle or depth check.
- **A move is not an edit.** It must not change a note's `updated_at`, or the open note gets a false conflict.
- **PHPUnit keeps finished tests in memory.** Tests release their PDO connection in `tearDown` (and run the cycle collector), or MySQL runs out of connections.
- **`php-dev.ini` is needed** so PHP doesn't print its startup warning for oversized request bodies before any code runs.
- **The global `main` CSS rule is a flex row** (app layout). Other pages that use `<main>` must override it (the login card does).
- **One class per file.** PSR-4 only finds a class by its file name, so exceptions declared at the bottom of another file are not autoloadable.
- A stray `php -S` left running (for example from a manual check) is harmless but easy to forget; stop it when done.

## Working with the agents
Briefs for changes are written by the `issue-manager` agent into `docs/issues/` (finished ones move to `docs/issues/done/`). The `tester` agent writes failing tests first from a written contract and never edits application code. The `security` agent reviews and reports only.
