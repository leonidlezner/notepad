# AGENTS.md

- Bare Django project (Django >=6.1.4, Python >=3.12), managed with uv. The project package is `tryout1/` and `manage.py` is at the repo root. No apps, tests, CI, or lint config exist yet.
- Use `uv run python manage.py <cmd>` (for example `runserver`, `migrate`, `test`). `.venv/` is already present.
- Add dependencies with `uv add <pkg>`, not pip, so `pyproject.toml` and `uv.lock` stay in sync.
- Create new apps with `uv run python manage.py startapp <name>` at the repo root, then add them to `INSTALLED_APPS` in `tryout1/settings.py`.
- Database is the default SQLite file. Don't commit `db.sqlite3`.
- Run a single test with `uv run python manage.py test <app>.tests.<Class>.<method>`.

## Grilling

- When grilling, ask one question at a time.

## Feature Branches

- Before starting of a new feature or an MVP, create a feature branch to work on it

## Testing

- Adopt test driven development
- Test the functionality on API level and UI level
- API tests are in `notes/tests.py`. UI tests are in `notes/test_ui.py` (Playwright and Chromium, run through Django's live server). Run `uv run playwright install chromium` once on a new machine.
- Run everything with `uv run python manage.py test notes`. The UI tests take about 40s, so use `notes.tests` for quick API checks.
- Use the tester subagent for writing and running tests

## External libs

- Only use external libs which are activly maintained

## Docs

- Read `docs/project-overview.md` for the current state of the app: data model, API, frontend behavior, tests and known gaps. Original requirements: `docs/mvp-requirements.md`.
