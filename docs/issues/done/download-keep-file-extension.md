# Download: don't append .md when the title already has a file extension

> Status: done. Written against the Django version of the app, so the file paths below (`notes/static/notes/app.js`, `notes/test_ui.py`, ...) refer to the old code. Today the frontend is in `public/static/notes/js/` and the UI tests in `tests/Ui/`.


Type: change
Priority: not stated (normal)

## Summary
The download button builds `<title>.md`. If the title already ends with a dot plus a file extension (e.g. `report.txt`), the file name must be used as is, without `.md` appended.

## Current behavior
`fileNameFor` in `notes/static/notes/app.js` (~line 218) sanitises the title (invalid chars removed, whitespace collapsed, leading/trailing dots trimmed, empty -> `Untitled`, Windows reserved names prefixed `_`, cut at 100 chars) and always appends `.md`. Title `report.txt` -> `report.txt.md`.

## Desired behavior
After sanitising and the 100-char cut, if the name ends with `.` followed by 1-5 alphanumeric characters (`/\.[A-Za-z0-9]{1,5}$/`, case-insensitive) and has a non-empty base name before it, do not append `.md`. Otherwise append `.md` as today.

## Scope
In: `fileNameFor` logic, docs (Download bullet in `docs/project-overview.md`), tests.
Out: file content/MIME type (stays Markdown text, even if the name is `.txt`); a whitelist of extensions; backend changes.

## Edge cases and decisions
- Any extension of 1-5 alphanumerics counts, not only md/markdown/txt. A non-.md extension is kept (`report.txt` stays `report.txt`, though it contains Markdown).
- `archive.tar.gz` -> kept. `notes.MD` -> kept (case-insensitive, case preserved).
- `v1.2` -> `v1.2` (false positive accepted by the user).
- `Dr. Smith` -> `Dr. Smith.md` (space after the dot, no match).
- `file.` -> trailing dot trimmed -> `file.md`.
- `.gitignore` -> leading dot trimmed -> `gitignore` has no extension -> `gitignore.md`.
- Extension longer than 5 chars (`file.markdown`) -> not an extension -> `file.markdown.md`.
- Order: sanitise, trim dots, 100-char cut, then extension check on the cut name (a cut may remove the extension; accepted).
- Reserved names are checked on the base name, also with extension: `con.txt` -> `_con.txt`.
- Empty title -> `Untitled.md`.

## Acceptance criteria
UI level (Playwright, `DownloadUITests` in `notes/test_ui.py`), downloaded file name for title:
- `report.txt` -> `report.txt`; `notes.md` -> `notes.md`; `archive.tar.gz` -> `archive.tar.gz`; `v1.2` -> `v1.2`; `Notes.MD` -> `Notes.MD`
- `Dr. Smith` -> `Dr. Smith.md`; `file.` -> `file.md`; `.gitignore` -> `gitignore.md`; `file.markdown` -> `file.markdown.md`
- `con.txt` -> `_con.txt`; plain `Meeting` -> `Meeting.md`; existing tests still pass
- File content equals the note body in all cases.
API level: no change; existing API tests unaffected.

## Pointers
- `notes/static/notes/app.js`: `RESERVED_NAMES`, `fileNameFor`, `downloadNote`
- `notes/test_ui.py`: `DownloadUITests`
- `docs/project-overview.md` Download bullet; `docs/mvp-requirements.md`
- Branch `feature/download-note-md` (uncommitted work)

## Open questions
None.
