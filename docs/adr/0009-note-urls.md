# 9. Note URLs

Status: accepted

## Context
A note should be linkable and work with the browser's Back and Forward buttons.

## Decision
- A note is addressed by `/notes/<uuid>/`. The server serves the same page as for `/` and never looks at the note; the browser opens it through the API, whose 404 is the same for a missing and another user's note (ADR 0003). The login `next` redirect already keeps the path.
- Opening a note by click or create uses `pushState`; restore on load, closing the editor and failed opens use `replaceState`; `popstate` opens the note without touching the URL again.
- Back or Forward away from a note with unsaved changes asks like a click does. If the user cancels, the open note's URL is pushed again.
- The sidebar overlay (ADR 0008) is not part of the history.
- Entries pushed by the page carry their position in `history.state.i`. When Back/Forward is refused (the discard prompt is cancelled), the move is undone with `history.go`, so no entry is added and the forward history survives.

## Consequences
Non-GET requests to `/notes/<id>/` follow the API check order (401, 403, 405). Old history entries can point to deleted notes; they behave like any bad link.
