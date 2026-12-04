# HTTP API

All API endpoints live under `/api/` and return JSON, also for errors. Ids are lowercase UUID v4 strings. Timestamps are ISO 8601 with microseconds and `+00:00`, for example `2026-12-02T21:44:16.123456+00:00`.

## Authentication and CSRF
- Log in through the form at `/accounts/login/` (POST `username`, `password`, `csrf_token`, optional `next`). A session cookie is set: `session` over HTTP, `__Host-session` over HTTPS.
- Every API request needs that cookie, else the answer is `401 {"error": "authentication required"}`. This is checked first.
- Unsafe methods (POST, PUT, PATCH, DELETE) must send the session's CSRF token in the `X-CSRF-Token` header (the page has it in the hidden `csrf_token` field), else `403 {"error": "CSRF verification failed"}`.
- Then the method is checked: a method the route doesn't know gives `405 {"error": "method not allowed"}` with an `Allow` header.

## Errors
| Status | Body | When |
|---|---|---|
| 400 | `{"error": "<message>"}` | invalid input (see Validation) |
| 401 | `{"error": "authentication required"}` | no valid session |
| 403 | `{"error": "CSRF verification failed"}` | missing or wrong token |
| 404 | `{"error": "not found"}` | unknown route, or an item that is missing **or belongs to another user** (the two look the same) |
| 405 | `{"error": "method not allowed"}` | wrong method, with `Allow` |
| 409 | `{"error": "note changed on the server", "current": <note>}` | stale note save |
| 413 | `{"error": "request too large"}` | `Content-Length` over 2 MiB |
| 500 | `{"error": "internal error"}` | unexpected error; details go to the server log only |

Every response has `Cache-Control: no-store` and the security headers listed in `project-overview.md`.

## Shapes
- Folder: `{"id", "name", "parent"}` (`parent` is a folder id or `null`).
- Note summary: `{"id", "title", "folder"}`.
- Note: summary plus `"body"` and `"updated_at"`.

## Endpoints

### `GET /api/tree/`
All of the user's folders and notes, without bodies, ordered by name or title and then creation time.
```json
{"folders": [{"id": "…", "name": "Projects", "parent": null}], "notes": [{"id": "…", "title": "Idea", "folder": "…"}]}
```

### `POST /api/folders/`
Body `{"name": "Projects", "parent": "<folder id>"}` (`parent` optional or `null`). Answers `201` with the folder. `name` is required, trimmed, at most 255 characters. A parent that is missing or foreign gives 404. Nesting deeper than 64 levels gives 400.

### `GET /api/folders/<id>/`
The folder plus `folder_count` and `note_count`: how many subfolders (at any depth) and notes are inside it. The page uses them for the delete confirmation.

### `PATCH /api/folders/<id>/`
Body `{"name": "New name"}`. Answers `200` like the GET.

### `DELETE /api/folders/<id>/`
Deletes the folder with all its subfolders and notes. Answers `204`.

### `POST /api/notes/`
Body `{"folder": "<folder id>"}` (optional). Creates an "Untitled" note with an empty body and answers `201` with the note.

### `GET /api/notes/<id>/`
The note with its body and `updated_at`.

### `PUT /api/notes/<id>/`
Body `{"title": "…", "body": "…", "updated_at": "<value you loaded>", "force": false}`.
- If `updated_at` differs from the server's value and `force` is not true: `409` with the server's note in `current`. Nothing is saved.
- Otherwise the note is saved and returned. A save always moves `updated_at` forward. A blank title becomes "Untitled". Titles are trimmed and limited to 255 characters; the body is stored as sent.
- `force: true` skips the check (overwrite).

### `DELETE /api/notes/<id>/`
Answers `204`.

### `POST /api/move/`
Body `{"items": [{"type": "folder", "id": "…"}, {"type": "note", "id": "…"}], "target": "<folder id>" or null}`. `target` must be present; `null` means the top level. All or nothing, in one transaction.
- Answers `200 {"moved": {"folders": n, "notes": n}}`, counting only items whose place changed.
- Items inside another selected folder are ignored (they move with it). Duplicate ids count once.
- A folder moved into itself or its own subfolder gives 400. A move that would nest folders deeper than 64 levels gives 400. A missing or foreign item or target gives 404. In every failure nothing changes.
- A move never changes a note's `updated_at`.

### `POST /api/delete/`
Body `{"items": [...]}` like `/api/move/`. Answers `200 {"deleted": {"folders": n, "notes": n}}` counting the selected top-level items. All or nothing; a missing or foreign item gives 404 and nothing is deleted.

## Validation
- Names, titles and bodies must be strings. A `parent`, `folder`, `target` or item id must be a valid UUID string.
- Bulk requests take 1 to 1000 items; each item needs `type` `folder` or `note` and an `id`.
- Malformed JSON, JSON that is not an object, and deeply nested JSON give 400.
- Validation runs before the conflict check and before 404s.

## Login page
`GET /accounts/login/` shows the form; `POST` logs in and redirects to `next` (a same-site path) or `/`. `POST /accounts/logout/` (with the CSRF token) ends the session and redirects to the login page. A wrong password shows the form again (status 200); more than 5 attempts per username and IP, or 20 per IP, within 15 minutes give 429. See `adr/0003-security-model.md`.

## App page
`GET /` and `GET /notes/<id>/` serve the same app page (HTML). The note id in the path is only read by the browser, which opens that note through `GET /api/notes/<id>/`; the page itself never checks the note, so a missing note and another user's note look the same. Anonymous requests are redirected to `/accounts/login/?next=<path>`. Other methods on `/notes/<id>/` follow the API check order: 401, 403 (CSRF), then 405 with `Allow: GET`. A path that is not a UUID is a plain-text 404.
