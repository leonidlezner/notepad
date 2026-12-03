# Dirty dot stays after reverting a note to its saved text

> Status: done. Written against the Django version of the app, so the file paths below (`notes/static/notes/app.js`, `notes/test_ui.py`, ...) refer to the old code. Today the frontend is in `public/static/notes/js/` and the UI tests in `tests/Ui/`.


Type: bug
Priority: not stated explicitly (treated as normal/high; user confirmed the summary)

## Summary
After editing a note and then undoing the edit so the content equals the saved version, the tree still shows the "unsaved" dot. Save is disabled, so the user cannot clear the mark and thinks the note is stuck.

## Current behavior
Steps:
1. Open an empty note (saved title/body).
2. Type text in the body. The note gets a dirty dot.
3. Delete the text so the note is empty again.
4. Actual: the dot stays and Save is disabled.
5. Expected: the dot disappears.

Likely cause (from code, not yet verified in the browser): in `notes/static/notes/app.js`, `refreshControls()` re-renders the tree only when `isDirty()` changes. `renderTree()` also marks a note with a dot if `draftIds()` contains it (localStorage draft). The draft is removed only later, in `flushDraft()` (300 ms debounce from `onEdit`). When it is removed, nothing re-renders the tree, so the stale dot stays.

## Desired behavior
When title and body equal the last saved values, the note is not dirty:
- The tree dot disappears (without needing another action).
- The autosaved draft for the note is removed.
- Save stays disabled (nothing to save). The user confirmed this is correct.

## Scope
In: dot clearing and draft cleanup after the content is reverted to the saved state, for both title and body.
Out: enabling Save on a clean note, changes to conflict, draft restore or leave-page logic.

## Edge cases and decisions
- Applies to the title field as well as the body.
- Reverting to a state that differs from saved (even by whitespace) stays dirty.
- A note with a draft that was restored from a previous session and then reverted to saved text should also lose its dot and draft.
- The "leave page?" warning and the logout draft warning (`draftIds().length`) must not trigger for a reverted note.

## Acceptance criteria
API/logic level: no server change expected. Existing API tests in `notes/tests.py` must still pass.
UI level (add to `notes/test_ui.py`, Playwright):
- Open an empty note, type body text: the tree row shows the dot and Save is enabled.
- Clear the text: within about 1 s the tree row has no dot, Save is disabled, and no draft key remains in localStorage.
- Same test for typing then reverting the title.
- After the revert, switching to another note shows no discard confirm dialog and reloading the page gives no "leave page?" or restore prompt.
- Typing a different text still shows the dot and enables Save, and saving works.

## Pointers
- `notes/static/notes/app.js`: `isDirty` (~l.96), `flushDraft` (~l.105), `refreshControls` (~l.129), `onEdit` (~l.141), `renderTree` dirtyIds (~l.274), `makeRow` dot (~l.302).
- `docs/mvp-requirements.md` l.28-32: manual save, dirty notes show a dot, leave-page warning.
- `notes/test_ui.py`: UI tests.

## Open questions
None.
