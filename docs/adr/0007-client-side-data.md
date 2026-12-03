# 7. What the browser stores

Status: accepted

## Context
Unsaved edits should survive a crash or reload, and a reload should bring back the view, but the data is private and users share browsers.

## Decision
- **Drafts** are autosaved to `localStorage` after 300 ms under `notebook:<userId>:draft:<noteId>`, with the base version they started from. On opening a note, a newer differing draft triggers a restore prompt. Drafts of notes that no longer exist are deleted when the tree loads, and logout deletes all drafts after a confirmation. Closing the tab warns only about drafts of notes that still exist.
- **View state** (open note, selection with its anchor, expanded folders) is stored in `sessionStorage` under `notebook:<userId>:ui`, so it survives a reload but is not shared between tabs. Logout removes it; missing items are skipped and corrupt data is ignored.
- Keys contain the user id, so another user on the same browser never sees them.
- Writes to either storage are guarded; if storage is blocked or full the app keeps working without restore.

## Consequences
Drafts are plaintext in `localStorage` until the next logout or tree load; a session that expires in another tab leaves them behind. Server-side drafts would avoid this but add API surface and are not planned.
