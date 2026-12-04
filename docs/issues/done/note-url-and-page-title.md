# Note URL and page title

Type: change
Priority: normal (not stated as urgent). Branch: `feature/note-url`.

## Summary
The open note gets its own URL, `/notes/<uuid>/`, and the browser tab title shows the note title. Links can be bookmarked and shared (for the same user), and Back/Forward move between notes.

## Current behavior
- The page is always at `/`. The open note is only kept in sessionStorage (`view-state.js`), so it survives a reload but cannot be linked, bookmarked or navigated with Back/Forward.
- The tab title is a fixed string.
- `PageController::index` redirects anonymous visitors to `/accounts/login/?next=<path>` (existing flow).

## Desired behavior
- New GET route `/notes/<uuid>/`, served by `PageController::index` (same page as `/`). `/` means no note open.
- Opening a note by click or by creating one pushes a history entry (`pushState`). Restoring on page load uses `replaceState`.
- Back/Forward open the matching note (`popstate`). With unsaved edits they go through `confirmDiscardChanges`; on cancel the URL goes back to the URL of the still-open note.
- Page title: `<note title> – Notebook`; `Notebook` with no note open. It follows the title input live (unsaved title shown). An empty title shows "Untitled".
- Bad link (note missing or another user's): the page loads normally with nothing open, the status message "Note not found" is shown (same for both cases), and the URL is replaced with `/`. The API check order is unchanged.
- Anonymous visit to `/notes/<id>/` redirects to login with `next=/notes/<id>/` and opens the note after login.
- On load the URL wins over the sessionStorage note. Selection and anchor still come from sessionStorage. With no note in the URL, a stored note reopens and the URL is updated with `replaceState`.
- Creating a note pushes its URL. Deleting the open note (editor closes) replaces the URL with `/`.
- Compact layout: the sidebar overlay is not part of history; note navigation closes it as now.

## Scope
In: the route, history handling (push/replace/popstate), page title, bad-link handling, login `next` flow, docs, tests.
Out: URLs for folders, a server-side check of the note id on page load (the page is the same for any valid path), sharing between users, changes to API endpoints or their check order.

## Edge cases and decisions
- Note renamed while open: the tab title updates live (also before saving).
- Clicking the already open note again does not push a duplicate entry.
- Forward to a note that was deleted in the meantime: treated as a bad link ("Note not found", URL replaced with `/`).
- Back to `/` closes the editor (with the dirty-edit confirm if needed).
- Cancelling the discard confirm on Back/Forward restores the URL of the open note without adding entries.
- A path that is not a UUID (`/notes/abc/`) returns 404 JSON (not the page). Wrong methods return 405.
- Missing and foreign notes are indistinguishable in UI and API (per-user privacy).
- Trailing slash form is the canonical one.

## Acceptance criteria
API level (PHPUnit, in-process):
- Logged in: `GET /notes/<valid uuid>/` returns 200 with the same HTML as `/`, even if the note does not exist or belongs to another user.
- Anonymous: `GET /notes/<uuid>/` returns 302 to `/accounts/login/?next=/notes/<uuid>/`; after login the redirect goes back to that path.
- `GET /notes/not-a-uuid/` returns 404 with a JSON error body.
- Non-GET methods on the route return 405 (JSON), following the order login, CSRF, method.
- Existing API behavior and tests unchanged.

UI level (Playwright):
- Clicking a note changes the URL to `/notes/<id>/` and adds a history entry; clicking the same note again adds none.
- Creating a note pushes its URL; deleting the open note sets the URL to `/` without an extra entry.
- Back/Forward switch between previously opened notes and `/` (editor content and selection match).
- Back with unsaved edits shows the confirm; cancel keeps the note and its edits and restores the URL; accept discards and navigates.
- Deep link to an own note opens it on load; the URL wins over a different note in sessionStorage.
- With `/` and a stored note, the note reopens and the URL becomes `/notes/<id>/` (no extra history entry).
- Bad link (missing or foreign id): nothing open, "Note not found" shown, URL is `/`.
- `document.title` is `Notebook` with no note, `<title> – Notebook` with a note, updates while typing in the title input, and shows "Untitled" when empty.
- Anonymous deep link redirects to login with `next`, and the note opens after login.
- Compact layout: opening a note closes the sidebar overlay; opening the overlay creates no history entry.

## Pointers
- `src/PageController.php` (`index`, login redirect with `next`), `src/App.php` and `src/Router.php` (route registration, 404/405 JSON).
- `public/static/notes/js/`: `main.js` (restore on load, `openNote(restoreNoteId)`), `editor.js` (`openNote`, `closeEditor`, `confirmDiscardChanges`, title input), `view-state.js` (sessionStorage view), `tree.js` and `actions.js` (callers of `openNote`, note creation). Keep imports acyclic and use `hooks` from `state.js` for upward calls.
- Docs to update: `docs/api.md` (route), `docs/project-overview.md`, new ADR `docs/adr/0009-note-url-scheme.md`, `GLOSSARY.md` if a term is added.
- Related done brief: `done/restore-view-on-reload.md`.
- Follow TDD and test both levels (see AGENTS.md); CSP forbids inline scripts.

## Open questions
None.
