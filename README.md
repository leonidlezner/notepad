# Notebook

A private, multi-user notebook built with plain PHP 8.4 (no framework) and MySQL 8. The interface looks like VS Code: a tree of folders and notes on the left, one editor on the right.

## Features

- Notes in nested folders, with drag and drop, bulk move and delete, and a bin (soft delete with restore).
- Markdown notes with a live, sanitized preview, and Excalidraw drawings.
- Each note has its own URL; drafts survive a reload.
- Accounts are created on the command line (no signup page). Login has an optional "Keep me logged in".
- Security by design: database-backed sessions, CSRF checks, rate-limited login, strict CSP. See `docs/adr/0003-security-model.md`.

## Quick start

```sh
composer install
docker compose up -d                  # MySQL on 127.0.0.1:3307
cp .env.example .env
php bin/migrate.php
php bin/create-user.php <name>
php -c php-dev.ini -S localhost:8000 -t public public/router.php
```

Then open <http://localhost:8000>. Node 20+ is only needed for the UI tests and for rebuilding vendored JavaScript.

## Useful commands

| Task | Command |
|---|---|
| All checks (lint, PHPStan, ESLint, tests) | `composer check` |
| API tests | `vendor/bin/phpunit --no-coverage` |
| UI tests (parallel) | `php bin/test-ui.php` |
| Database backup | `php bin/backup.php [file]` |

## Documentation

Start with `docs/project-overview.md` (current state), then `docs/development.md` (setup and pitfalls), `docs/api.md` (HTTP API), `docs/deployment.md` (production checklist) and `docs/adr/` (decisions). Terms are in `GLOSSARY.md`.
