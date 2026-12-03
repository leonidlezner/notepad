# 6. Test strategy

Status: accepted

## Context
The app has an API and a browser UI. Tests should run without a build step, in PHP like the application, and must cover both levels.

## Decision
- **API tests** are PHPUnit tests in `tests/` that call `App::handle()` in-process against the MySQL database `notebook_test`. Pure classes (`FolderGraph`, `BulkSelection`, `Input`, `Presenter`) have plain unit tests.
- **UI tests** are PHPUnit tests in `tests/Ui/`, a separate testsuite (`--testsuite ui`) using `playwright-php/playwright`. Each test class starts its own `php -S` against the test database; fixtures are inserted through PDO. Chromium is the default; one test also runs in Firefox.
- Plain `vendor/bin/phpunit` runs only the API suite.
- **Test-driven:** a failing test is written first (by the `tester` agent, from a written contract), then the code.
- Two library gaps have workarounds: `waitForFunction` is blocked by the CSP, so the tests poll with `evaluate()`; downloads are not supported, so an init script records client-side downloads.
- Both suites share the test database, so they must never run at the same time.

## Consequences
One language and one runner for everything. The UI suite needs Node (Playwright bridge) and installed browsers, and takes about 2.5 minutes. UI tests occasionally flake once under machine load; re-run the class and report it.
