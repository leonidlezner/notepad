# Select the open note (not the folder) after page reload

Type: bug
Priority: not stated (normal)

## Summary
When a note is open but a folder is the selected item, a page reload keeps the folder selected. The open note should be the selection instead.

## Current behavior
1. Open note A (URL `/notes/<id>/`).
2. Click a folder F in the tree (F is selected, A stays open in the editor).
3. Reload the page.
Actual: A is reopened, but F is still selected (highlighted). Expected: A is selected.
Cause: `restoreView()` in `view-state.js` restores the stored `selection`/`anchor` independently of the restored note.

## Desired behavior
On reload, if a note is restored (from the URL or the stored view), the selection is replaced by exactly that note, and it is the anchor. Any stored selection (a folder, several items) is dropped. The folders containing the note still expand.

## Scope
In: selection restore on reload in `restoreView`; also when the note comes from the URL and differs from the stored one.
Out: changing what a click does in the tree while the page is live; the sessionStorage format; the multi-selection behavior without a restored note.

## Edge cases and decisions
- Multi-selection (folder plus notes) with a note open: after reload only the note is selected.
- Note id in URL differs from the stored note: the URL note is the only selection.
- No note restored (nothing open, or the note is deleted, missing or foreign, "Note not found"): stored selection is restored as today (e.g. folder-only selection stays selected).
- Soft-deleted notes are not in the tree and so count as missing.
- Saved view after restore should reflect the new selection (`saveView` runs afterwards).
- Drafts and unsaved edits are unaffected.

## Acceptance criteria
API level: none (frontend only, no API change); existing API tests must stay green.
UI level (Playwright):
- Open note A in folder X, select folder F, reload: only A's row is selected; F is not; A is open in the editor.
- Select several items (folder + notes) with A open, reload: only A is selected.
- Open `/notes/<B>/` while the stored view has note A and folder F selected: only B is selected.
- Folder F selected and no note open, reload: F stays selected.
- Stored note deleted before reload (nothing opens): the stored selection is restored as before and no error is shown.
- Ancestor folders of the selected note are expanded after reload.
- Toolbar state after reload matches a selected single note (e.g. Download enabled).

## Pointers
- `public/static/notes/js/view-state.js` (`restoreView`, `saveView`), `main.js` line ~26 (`restoreView(urlNoteId)`).
- `docs/project-overview.md` ("Note URL and title", selection and view restore), ADR 0009.
- Existing UI tests in `tests/Ui/` on reload and restore; update `project-overview.md` for the behavior.

## Open questions
None.
