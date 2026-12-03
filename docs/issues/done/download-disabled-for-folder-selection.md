# Download button stays active when a folder is selected

Type: bug
Priority: normal

## Summary
The toolbar Download button is enabled whenever a note is open. Selecting a folder (or several items) doesn't close the open note, so Download stays active while the selection is a folder. The user expects Download to apply only to a single selected note.

## Current behavior
Steps: open a note, then click a folder in the tree (or Cmd/Ctrl-click to add items).
- Actual: Download stays enabled and downloads the still-open note's text.
- Expected: Download is disabled.
Cause: `refreshControls()` in `editor.js` sets `el.download.disabled = !state.current`. It ignores `state.selection`.
Happens every time. Not browser-specific.

## Desired behavior
Download is enabled only when the selection is exactly one item, that item is a note, and it is the open note (`state.current`). In every other case it is disabled:
- a folder is selected (alone or in a multi-selection),
- several notes are selected,
- the selection is empty (Escape, or Cmd/Ctrl-click toggled the note off),
- no note is open.

## Scope
In: the enabled/disabled state of the Download button, `refreshControls` logic, tests, docs.
Out: downloading a folder (zip etc.). Changing Save, scroll-sync or view-mode buttons (they keep depending on the open note only). Changing what the editor shows when a folder is selected. The download file content and naming.

## Edge cases and decisions
- A folder click leaves the previous note open in the editor (unchanged); only Download is disabled.
- Selecting the open note again re-enables Download.
- Cmd/Ctrl-click toggling a note doesn't open it, so Download stays disabled unless the selected note is the open one.
- A reload restores selection and open note; the button state must follow the same rule after restore.
- The control state must update on every selection change (click, toggle, shift-range, Escape, drag and drop, delete) via `refreshControls`.
- The keyboard/other triggers of `downloadNote` must not bypass the check (only the button calls it today, `main.js` line 32).
- Unsaved edits are still included when Download is enabled (existing behavior).

## Acceptance criteria
API level: none (the download is built in the browser; no API change).
UI level (Playwright, `tests/Ui/`):
1. Open a note: Download is enabled (selected note = open note).
2. Click a folder: Download is disabled; the editor still shows the note.
3. Click the open note again: Download is enabled.
4. Cmd/Ctrl-click a second note (or a folder) so two items are selected: disabled.
5. Escape clears the selection: disabled.
6. Cmd/Ctrl-click the open note to deselect it: disabled.
7. Reload with a folder selected and a note open: disabled; with just the note selected: enabled.
8. Save, scroll-sync and view-mode buttons keep their current states in all of the above.
9. Existing download tests (file name, content with unsaved edits) still pass.

## Pointers
- `public/static/notes/js/editor.js`: `refreshControls` (line ~55-68; `rename` and `del` already use `state.selection`).
- `public/static/notes/js/state.js`: `el.download`, `state.selection` (Map of id to `{type, ...}`), `state.current`.
- `public/static/notes/js/download.js`, `main.js` (click wiring).
- `docs/project-overview.md`, "Download" bullet: says "enabled while a note is open"; update it. Update `GLOSSARY.md` only if a term changes.
- Existing UI tests for download in `tests/Ui/`.

## Open questions
None.
