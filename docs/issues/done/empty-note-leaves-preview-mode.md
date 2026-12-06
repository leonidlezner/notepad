# Opening an empty note in preview-only mode leaves the preview

Type: bug
Priority: not stated (normal)

## Summary
In Preview only mode, a new (empty) note shows an empty page and the user cannot edit.

## Current behavior
1. Open a note with the view mode set to Preview only.
2. Click New note. The note opens empty, the view stays Preview only: blank page, no editor.
Expected: the user can type at once.

## Desired behavior
When a Markdown note with an empty body opens (a new note or an existing empty one) while the view mode is Preview only:
- Normal layout: switch to Split and focus the editor.
- Compact layout (<768px, no split): switch to the editor.
The switch is stored as the new view mode (`notebook:<userId>:view-mode`), like a click on the button.

## Scope
In: Markdown notes with an empty body, from Preview only.
Out: Editor only and Split stay as they are; non-empty notes; drawings; binned notes (read-only); notes that become empty while editing.

## Edge cases and decisions
- Whitespace-only body: decide as "empty" only if the body is the empty string, unless the implementer finds trimming is already used elsewhere (then match it).
- Binned empty note: read-only, no switch.
- Reload on an empty note in Preview only: same rule applies when it reopens.

## Acceptance criteria
- UI: set Preview only, click New note: Split is active (`#btn-view-split` `aria-pressed=true`), the editor is visible and focused, typing works.
- UI: in Preview only, open an existing empty note: same.
- UI: in Preview only, open a non-empty note: stays Preview only.
- UI: in Editor only, a new note stays Editor only.
- UI: at <768px in preview, a new note switches to the editor.
- UI: after the switch and a reload, the stored mode is Split.
- API: no change.

## Pointers
- `public/static/notes/js/view-mode.js`, `types/markdown.js` (open/load), `documents.js`, `actions.js` (create note).
- `docs/frontend.md` "View modes", `docs/issues/done/view-modes.md`, `mobile-preview-mode.md`.

## Open questions
None.
