# UI tests (PHP app, Playwright)

Standalone uv project. Needs the MySQL test database from `.env` (`DB_TEST_NAME`, default
`notebook_test`) and `php` on the PATH.

```sh
cd tests_ui
uv sync
uv run playwright install chromium firefox   # once per machine
uv run python -m unittest discover -s . -p "test_*.py"
```

`db.py` is a small ORM shim over PyMySQL. `base.py` starts `php -S` per test class.
