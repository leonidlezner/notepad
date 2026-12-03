# AGENTS.md

- Plain PHP 8.4 application (no framework) with MySQL 8. Web root is `public/`, code is in `src/` (namespace `Notebook\`, PSR-4), templates in `templates/`, SQL schema in `migrations/`, CLI scripts in `bin/`. Composer is only used for the autoloader and PHPUnit (dev).
- Start MySQL with `docker compose up -d` (port 3307; databases `notebook` and `notebook_test`). Copy `.env.example` to `.env` once, then `php bin/migrate.php`.
- Run the app with `php -c php-dev.ini -S localhost:8000 -t public public/router.php`. `php-dev.ini` keeps PHP errors out of responses.
- Users are managed on the command line: `php bin/create-user.php <name>`, `bin/set-password.php`, `bin/delete-user.php`. There is no signup and no web admin.
- Don't use PHP frameworks. Use PDO prepared statements only, `declare(strict_types=1)`, and escape template output with `View::e()`.
- The old Django version was removed (see `docs/adr/0002-rewrite-backend-in-php.md`). The only Python left is the UI test project in `tests_ui/`.

## Grilling

- When grilling, ask one question at a time.

## Feature Branches

- Before starting of a new feature or an MVP, create a feature branch to work on it

## Testing

- Adopt test driven development
- Test the functionality on API level and UI level
- API tests are PHPUnit tests in `tests/` and run in-process against the `notebook_test` database. Run them with `vendor/bin/phpunit --no-coverage` (about 2 minutes; install with `composer install`). Run one class with `vendor/bin/phpunit --filter <Class>`.
- UI tests are Python Playwright tests in `tests_ui/` (a separate uv project). They start `php -S` themselves and fill the test database through `tests_ui/db.py`. Run them from `tests_ui/` with `uv run python -m unittest discover -s . -p "test_*.py"` (about 2 minutes). Run `uv run playwright install chromium firefox` once on a new machine. They are meant to be rewritten in PHP later.
- Use the tester subagent for writing and running tests

## External libs

- Only use external libs which are activly maintained

## Docs

- Read `docs/project-overview.md` for the current state of the app: data model, API, frontend behavior, tests and known gaps. Original requirements: `docs/mvp-requirements.md`. Decisions are in `docs/adr/`, terms in `GLOSSARY.md`.
