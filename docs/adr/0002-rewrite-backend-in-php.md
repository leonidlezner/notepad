# 2. Rewrite the backend in plain PHP with MySQL

Status: accepted

## Context
The notebook was a Django app with SQLite. The user wanted the same product as a PHP application on MySQL, without a PHP framework.

## Decision
- The PHP app replaces Django completely. The frontend (`public/static/notes/`) and the JSON API contract stay the same, apart from the CSRF names (`csrf_token`, `X-CSRF-Token`).
- No framework and no runtime dependencies. A small router, request/response objects, PDO with prepared statements, plain PHP templates and a SQL migration runner live in `src/`. Composer is only used for the autoloader and PHPUnit.
- MySQL 8 (InnoDB, utf8mb4) runs in Docker for development. Ids are UUID v4 strings made in PHP. Foreign keys cascade, so deleting a deep tree needs no recursion. Ownership, cycles and the 64-level depth cap are checked in PHP.
- Sessions are stored in MySQL instead of PHP's file sessions. This makes them testable in-process and lets the server end sessions at once (logout, password change).
- Accounts are created with CLI scripts, as Django's admin is gone. Failed logins are rate limited and every response carries security headers and a Content Security Policy.
- The old data is not migrated.
- API tests are PHPUnit tests. The Python Playwright UI tests were kept for the migration and talk to the PHP server through a small MySQL fixture layer (`tests_ui/db.py`). They are to be rewritten in PHP once parity is confirmed.

## Consequences
The Django code and its tests were removed. 112 UI tests pass unchanged against PHP, so the behavior matches. MySQL needs a running server (Docker), and there is no production setup yet.
