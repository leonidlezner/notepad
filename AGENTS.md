# AGENTS.md

- Plain PHP 8.4 application (no framework) with MySQL 8. Web root is `public/`, code is in `src/` (namespace `Notebook\`, PSR-4), templates in `templates/`, SQL schema in `migrations/`, CLI scripts in `bin/`. Composer is only used for the autoloader and dev tools (PHPUnit, Playwright PHP).
- Start MySQL with `docker compose up -d` (port 3307; databases `notebook` and `notebook_test`). Copy `.env.example` to `.env` once, then `php bin/migrate.php`.
- Run the app with `php -c php-dev.ini -S localhost:8000 -t public public/router.php`. `php-dev.ini` keeps PHP errors out of responses.
- Users are managed on the command line: `php bin/create-user.php <name>`, `bin/set-password.php`, `bin/delete-user.php`. There is no signup and no web admin.
- The old Django version was removed (see `docs/adr/0002-rewrite-backend-in-php.md`).

## Docs

- Read `docs/project-overview.md` first: the current state (layout, data model, frontend behavior, tests, known gaps). Then, as needed: `docs/frontend.md` (what the browser side does), `docs/development.md` (setup, commands, pitfalls), `docs/api.md` (HTTP API), `docs/deployment.md` (production checklist), `docs/adr/` (decisions), `GLOSSARY.md` (terms), `docs/issues/` (change briefs; finished ones are in `done/`). Original requirements: `docs/mvp-requirements.md`.
- Update the docs in the same change as the code: `project-overview.md`, `frontend.md` and `api.md` for behavior, a new ADR for a decision, `GLOSSARY.md` for a new term.

## Code conventions

- Don't use PHP frameworks. `declare(strict_types=1)`, PDO prepared statements only, and escape template output with `View::e()`.
- One class per file (PSR-4 only autoloads a class from its own file).
- Every query is scoped to the owner. Operations that read the folder tree and then write run through `UserRepository::locked()` (per-user lock inside a transaction).
- API areas follow `docs/adr/0004-api-layering.md`: a controller with `register(Router, ApiGuard)`, validation in `Input`, JSON shapes in `Presenter`, queries in a repository, tree rules in pure classes (`FolderGraph`, `BulkSelection`).
- Frontend: native ES modules in `public/static/notes/js/`, no build step, no CDN, no inline scripts or styles (CSP). Imports stay acyclic; use events from `events.js` to call "upwards". Vendored libraries are built from `tools/vendor`, `tools/codemirror` and `tools/excalidraw` with lockfiles.
- Keep code comments sparse and match the surrounding style.

## Security rules that must not regress

- API errors are always JSON. Another user's item returns 404, exactly like a missing one. The check order is login (401), CSRF (403), method (405), then validation, then 404.
- Usernames go through `Username::normalize` everywhere. Unknown usernames are checked against `UserRepository::DUMMY_HASH`. Passwords are never echoed.
- A move never changes a note's `updated_at`. Deletes are soft (`deleted_at`, ADR 0010): every read query filters `deleted_at IS NULL`. The permanent delete (`DELETE /api/bin/`) removes leaf folders first (MySQL stops cascades after 15 levels).
- Details and reasons: `docs/adr/0003-security-model.md`.

## Grilling

- When grilling, ask one question at a time, and give a recommended answer with each question.

## Feature Branches

- Before starting a new feature, fix or refactor, create a branch for it: `feature/…`, `fix/…`, `refactor/…` or `chore/…`.
- Other sessions may share the working tree and the test database. Check `git branch --show-current` before committing, and don't switch branches with someone else's uncommitted work in the tree.
- Don't commit, merge or push unless asked. When asked to merge, use `git merge --no-ff` into `main` after both test suites pass, and keep the branch.

## Testing

- Adopt test driven development: write the failing test first (confirm it fails for the right reason), then the code. Test the functionality on API level and UI level.
- API tests are PHPUnit tests in `tests/` and run in-process against the `notebook_test` database. Run them with `vendor/bin/phpunit --no-coverage` (about 2.5 minutes; install with `composer install`). One class: `--filter <Class>`. Fixture users and alice's session are inserted directly (`tests/TestUsers.php`, cached password hash), so no test pays for hashing; use `loginAs()` or `login()` to go through the real login flow.
- UI tests are PHPUnit tests in `tests/Ui/` (namespace `Notebook\Tests\Ui`, a separate `ui` testsuite using `playwright-php/playwright`). They start one `php -S` and one browser for the whole run and fill the test database through PDO fixtures (`tests/Ui/Db.php`, `Folder.php`, `Note.php`). Run them in parallel workers with `php bin/test-ui.php` (about 1.3 minutes with 3 workers, each on its own database `notebook_test_N`; `--workers=N`), or one class with `vendor/bin/phpunit --testsuite ui --filter <Class>` (`openApp()` logs in through a session cookie, `login()` uses the real form). Plain `vendor/bin/phpunit` runs only the API suite. Run `vendor/bin/playwright-install chromium firefox` once on a new machine; the Playwright bridge needs Node 20+.
- **Never run two commands that use the same test database at the same time**, for example two plain `phpunit` runs, or `bin/test-ui.php` twice. They break each other. The API suite uses `notebook_test` and the parallel UI workers use `notebook_test_1..N`, so those two can overlap, but run them one after the other when the machine is loaded (timeouts). Docker MySQL must be running.
- Before a merge run `composer check`: PHP lint, PHPStan (level 8), ESLint, then `php bin/test-changed.php --run`, which runs only the suites the changes can affect (documentation only: none; frontend files only: the node module tests, then UI; anything else, including templates, `src/`, migrations and test infrastructure: API and UI, and the API suite already includes the node tests), one after the other. Without `--run` it prints the plan (`composer check` runs it). If one UI test fails on a full run, re-run its class alone and report it as a flake; don't hide it.
- Use the tester subagent for writing and running tests. Give it a written contract of the expected behavior. It never edits application code.

## Subagents

- `tester`: writes failing tests first and runs them. `security`: reviews and reports, read-only. `issue-manager`: interviews the user and writes a brief to `docs/issues/`. For large mechanical refactors use a general agent with a precise brief.
- Subagents must not leave `php -S` or browser processes running.

## External libs

- Only use external libs which are actively maintained. Before adding or upgrading one, check its latest release date and advisories (`composer audit`, `npm audit`). Pin vendored frontend libraries to exact versions.
