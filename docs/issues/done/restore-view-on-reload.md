# Restore open note, selection and expanded folders on reload

> Status: done. Written against the Django version of the app, so the file paths below (`notes/static/notes/app.js`, `notes/test_ui.py`, ...) refer to the old code. Today the frontend is in `public/static/notes/js/` and the UI tests in `tests/Ui/`.


Type: change
Priority: not stated (normal)

## Summary
After a page reload the notebook starts empty: nothing selected, all folders collapsed, no note open. The user wants the previous view state back.

## Current behavior
Reload -> `loadTree` builds the tree with `state.expanded` empty, `state.selection` empty, `state.selected` null, `state.current` null.

## Desired behavior
On reload, restore:
- the open note (`state.current`), opened via the normal `openNote` flow;
- the whole multi-selection and the anchor (`state.selection`, `state.selected`);
- expanded folders (`state.expanded`), plus the ancestors of the open note and of selected items so they are visible.

Storage: `sessionStorage` (per tab, survives reload), key `notebook:<userId>:ui`. Written whenever selection, expansion or open note changes. NOT shared between tabs: a new tab starts empty. Deleted on logout, so a fresh login starts empty (current behavior). Drafts stay in `localStorage`.

## Scope
In: the three state parts above; per-user storage; cleanup on logout; ignoring stale ids.
Out: URL hash/deep links, server-side storage, restoring scroll position, editor cursor, unsaved text beyond the existing draft mechanism.

## Edge cases and decisions
- Item (note or folder) no longer exists: skip it silently, no message. If the open note is gone, open nothing. Selected items that are gone are dropped; if the anchor is gone, pick another selected item or null (as existing code does).
- Draft exists for the restored note: `openNote` runs normally, so the existing draft-restore prompt appears. No dirty-note confirm is needed (nothing is open on reload).
- Per-user privacy: key includes the user id; another user's data is never used. Logout removes the key.
- Decision (user): view state is not shared between tabs, hence `sessionStorage`. Corrupt/invalid JSON in storage is ignored.
- Restoring a multi-selection must not open a note unless it was the open note.
- Open note and selection may differ (Cmd-click multi-select leaves the note open); restore them independently.
- Deleting items elsewhere should not leave ids that break restore (stale ids are filtered against the loaded tree).

## Acceptance criteria
API level: no API change (state is client-side only). Existing `/api/tree/` and `/api/notes/<id>/` suffice; existing tests stay green.
UI level (Playwright, `notes/test_ui.py`):
1. Expand a nested folder, open a note in it, reload: the folder chain is expanded, the note is selected and open in the editor with its text.
2. Multi-select several items (one note open), reload: the same items are selected, anchor is preserved (shift-click range works from it), same note open.
3. Expanded folder that was not part of the selection is still expanded after reload; a collapsed one stays collapsed.
4. Note with an unsaved draft open, reload: the draft-restore prompt appears as before.
5. Delete the open note (or selected folder) from another tab/API, reload: no error, nothing open or selected for it, other state restored.
6. Log out and log in again (same user): empty tree state, no note open. Another user logging in on the same browser sees no state from the first user.
7. Corrupt value in the storage key: page loads normally with empty state.
8. A second tab in the same browser does not inherit the first tab's selection, open note or expanded folders.

## Pointers
- `notes/static/notes/app.js`: `state.selection`, `state.selected`, `state.expanded`, `state.current`, `loadTree` (~l.475), `openNote` (~l.181), `selectOnly`/`clearSelection`/toggle/range handlers (~l.268-461), logout draft cleanup (~l.554), draft helpers with `draftPrefix` (~l.67-95).
- `docs/project-overview.md` (Frontend behavior, Drafts), `GLOSSARY.md` (selection, anchor).
- Update `docs/project-overview.md` after implementing.

## Open questions
- Exact storage key name and whether to debounce writes (implementer's choice).
