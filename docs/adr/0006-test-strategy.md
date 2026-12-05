# 6. Test strategy

Status: accepted

## Context
The app has an API and a browser UI. Tests should run without a build step, in PHP like the application, and must cover both levels.

## Decision
- **API tests** are PHPUnit tests in `tests/` that call `App::handle()` in-process against the MySQL database `notebook_test`. Pure classes (`FolderGraph`, `BulkSelection`, `Input`, `Presenter`) have plain unit tests.
- **UI tests** are PHPUnit tests in `tests/Ui/`, a separate testsuite (`--testsuite ui`) using `playwright-php/playwright`. One `php -S` and one browser serve the whole process (each test gets its own context); `bin/test-ui.php` runs the classes in parallel workers, each with its own database (`notebook_test_N`). Fixtures are inserted through PDO. Chromium is the default; one test also runs in Firefox.
- Plain `vendor/bin/phpunit` runs only the API suite.
- **Test-driven:** a failing test is written first (by the `tester` agent, from a written contract), then the code.
- Two library gaps have workarounds: `waitForFunction` is blocked by the CSP, so the tests poll with `evaluate()`; downloads are not supported, so an init script records client-side downloads.
- Two commands must never use the same test database at the same time. The API suite uses `notebook_test`, the parallel UI workers `notebook_test_N`.
- Fixture users and alice's session are inserted directly with a password hash computed once per process; tests of hashing and login use the real flow.

## Consequences
One language and one runner for everything. The UI suite needs Node (Playwright bridge) and installed browsers, and takes about 1.3 minutes in parallel (3.5 in one process). UI tests occasionally flake once under machine load; re-run the class and report it.
