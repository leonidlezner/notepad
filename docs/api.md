# HTTP API

All API endpoints live under `/api/` and return JSON, also for errors. Ids are lowercase UUID v4 strings. Timestamps are ISO 8601 with microseconds and `+00:00`, for example `2026-12-02T21:44:16.123456+00:00`.

## Authentication and CSRF
- Log in through the form at `/accounts/login/` (POST `username`, `password`, `csrf_token`, optional `next`, optional `remember=1`). A session cookie is set: `session` over HTTP, `__Host-session` over HTTPS.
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
- Note summary: `{"id", "title", "folder", "type"}`. `type` is the document type (`markdown`, `excalidraw` or `feed`, ADR 0012 and 0014); the same field is in the full note, the bin list and the bin note read. Not to be confused with the item kind (`note` or `folder`) that `/api/move/`, `/api/delete/` and `/api/bin/restore/` call `type` in their `items`.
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
Moves the folder with all its subfolders and notes to the bin (soft delete, see below). Answers `204`.

### `POST /api/notes/`
Body `{"folder": "<folder id>", "type": "markdown"}`, both optional (`type` defaults to `markdown`; an unknown or non-string `type` is `400`, checked before the folder lookup). Creates an "Untitled" document of that type with an empty body and answers `201` with the note.

### `GET /api/notes/<id>/`
The note with its body and `updated_at`.

### `PUT /api/notes/<id>/`
Body `{"title": "…", "body": "…", "updated_at": "<value you loaded>", "force": false}`, optionally with `"type"`: it must equal the stored type (a document's type never changes), else `400`, before the conflict check. For `excalidraw` the body must be empty or a JSON object with `"type": "excalidraw"`, else `400`; the server never looks inside the scene. For `feed` the body must be empty or a JSON object with `"type": "feed"` and a list `entries`, else `400`; the entries are not inspected. Markdown bodies are not validated.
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

## The bin (soft delete)
Every delete (`DELETE /api/notes/<id>/`, `DELETE /api/folders/<id>/`, `POST /api/delete/`) only sets `deleted_at` on the item and, for a folder, on everything inside it, all with the same timestamp. Binned items are 404 on every route above (and absent from `/api/tree/`, counts and moves), like missing items. All routes below follow the usual check order (401, 403, 405, validation, 404); another user's items are 404.

### `GET /api/bin/`
`{"folders": [...], "notes": [...]}`: only the top-level bin entries, meaning items whose parent is not binned at the same time (so one entry per folder you deleted; an item that was binned earlier inside a later-deleted folder is its own entry). Folders have `id`, `name`, `parent`, `deleted_at`; notes `id`, `title`, `folder`, `deleted_at`. Most recently deleted first.

### `DELETE /api/bin/`
Empties the bin: permanently removes every binned folder and note of the user (inner items too) in one transaction under the per-user lock, leaf folders first. Answers `200 {"deleted": {"folders": n, "notes": n}}` with the rows removed (zeros for an empty bin). Live items and other users' items are untouched. There is no undo.

### `GET /api/bin/notes/<id>/`
A binned note (also one inside a binned folder): `id`, `title`, `folder`, `body`, `updated_at`, `deleted_at`. 404 for live, missing or foreign notes.

### `POST /api/bin/restore/`
Body `{"type": "note" | "folder", "id": "<uuid>"}`. Restores a top-level bin entry with everything binned together with it. Answers `200 {"restored": {"folders": n, "notes": n}}`. The item goes back under its original parent if that is alive and the 64-level limit still holds, otherwise to the top level. `updated_at` never changes. 404 for live items, items inside another binned entry, missing or foreign ones; 400 for a bad `type` or `id`.

## The Excalidraw library
The user's library of reusable drawing shapes (one per user, owner-scoped like everything else). Both routes follow the usual check order (401, 403, 405, validation).

### `GET /api/library/`
`{"libraryItems": [...]}`: the stored items exactly as saved (`[]` when the user has none).

### `PUT /api/library/`
Body `{"libraryItems": [...]}` replaces the library and answers `200` with the same shape. `400` when the body is not a JSON object, `libraryItems` is not a list of at most 5000 items, or an item is not an object with a string `id` and a list `elements`. The server never looks at what the elements draw. The whole body is limited by the 2 MB request limit (`413`).

## Link previews

### `POST /api/link-preview/`
Body `{"url": "https://example.org/page"}`. `url` must be an absolute `http` or `https` URL of at most 2048 characters, on port 80 or 443, without credentials, else `400` (before anything is fetched). Answers `200 {"title", "description", "site", "image"}` as plain text (cut to 200, 400 and 200 characters). The page needs a title from `og:title` or `twitter:title`, else all four are empty. `image` is the id of the picture downloaded from `og:image` or `twitter:image` (empty when there is none or it failed). When the page cannot be fetched (private or unresolvable host, redirect to a forbidden target, timeout, error status, not HTML) all three are empty strings: a failed fetch is not an error. At most 30 requests per user and minute, then `429`. The rules are in ADR 0015.

### `GET /api/link-preview/image/<id>/`
The stored preview image of the signed-in user: `200` with a JPEG (a 16:9 JPEG of at most 640 px and 200 KB, `Content-Type: image/jpeg`, `Cache-Control: private, max-age=31536000, immutable`). `404` for a missing id, an invalid id or another user's image; `405` for other methods.

## Validation
- Names, titles and bodies must be strings. A `parent`, `folder`, `target` or item id must be a valid UUID string.
- Bulk requests take 1 to 1000 items; each item needs `type` `folder` or `note` and an `id`.
- Malformed JSON, JSON that is not an object, and deeply nested JSON give 400.
- Validation runs before the conflict check and before 404s.

## Login page
`GET /accounts/login/` shows the form (with a "Keep me logged in" checkbox); `POST` logs in and redirects to `next` (a same-site path) or `/`. `POST /accounts/logout/` (with the CSRF token) ends the session and redirects to the login page. A wrong password shows the form again (status 200); more than 5 attempts per username and IP, or 20 per IP, within 15 minutes give 429. With `remember=1` the cookie gets `Max-Age=7776000` (90 days); the session lasts 30 days idle, 90 days at most. See `adr/0003-security-model.md`.

## App page
`GET /` and `GET /notes/<id>/` serve the same app page (HTML). The note id in the path is only read by the browser, which opens that note through `GET /api/notes/<id>/`; the page itself never checks the note, so a missing note and another user's note look the same. Anonymous requests are redirected to `/accounts/login/?next=<path>`. Other methods on `/notes/<id>/` follow the API check order: 401, 403 (CSRF), then 405 with `Allow: GET`. A path that is not a UUID is a plain-text 404.
