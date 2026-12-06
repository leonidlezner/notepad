# Notebook

A private, multi-user notebook built with plain PHP 8.4 (no framework) and MySQL 8. The interface looks like VS Code: a tree of folders and notes on the left, one editor on the right.

## Screenshots



## Automatic checks

[![Quality gate status](https://sonarcloud.io/api/project_badges/measure?project=leonidlezner_notepad&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=leonidlezner_notepad)

## Features

- Notes in nested folders, with drag and drop, bulk move and delete, and a bin (soft delete with restore).
- Markdown notes with a live, sanitized preview, and Excalidraw drawings.
- Each note has its own URL; drafts survive a reload.
- Accounts are created on the command line (no signup page). Login has an optional "Keep me logged in".
- Security by design: database-backed sessions, CSRF checks, rate-limited login, strict CSP. See `docs/adr/0003-security-model.md`.

## Screenshots

![Markdown note with live preview](docs/screenshots/editor.png)

![Excalidraw drawing](docs/screenshots/drawing.png)

![Login page](docs/screenshots/login.png)

## Quick start

```sh
composer install
cp .env.example .env
php bin/migrate.php
php bin/create-user.php <name>
```

## Useful commands

| Task | Command |
|---|---|
| Database backup | `php bin/backup.php [file]` |