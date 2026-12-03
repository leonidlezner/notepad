# View modes: editor only, split, preview only

Type: change
Priority: not stated (normal)

## Summary
The note area always shows the editor and the preview side by side. The user wants three views, chosen with three toolbar buttons: editor only, editor and preview (split, today's behavior), preview only.

## Desired behavior
- Three icon buttons in the toolbar, as a group right after the scroll-sync button: `#btn-view-editor`, `#btn-view-split`, `#btn-view-preview`. Each has `aria-label` and `title`; the active one has `aria-pressed="true"`, the others `"false"`.
- Split: both panes visible (today). Editor only: `#preview` hidden, editor takes the full width. Preview only: `#editor-host` hidden, preview takes the full width. The title input stays visible in all views.
- Default is split when nothing is stored or the stored value is invalid. Otherwise the stored view is restored on load.
- Storage: `localStorage`, one global value per user, key `notebook:<userId>:view-mode`, values `editor`, `split`, `preview`. A failing storage is ignored (the choice is just not remembered).
- With no note open the three buttons are disabled; the stored mode is still applied to the layout, so it is in effect when the first note opens.
- The scroll-sync button is disabled outside split view (its stored on/off state is untouched, `aria-pressed` keeps showing it) and works again in split view.
- Hiding is done with a CSS class on `#panes` (no inline styles, CSP). The preview keeps rendering while hidden.
- Focus: switching to editor only or split puts focus in the editor; switching to preview only leaves focus on the clicked button.

## Scope
In: frontend only (`templates/index.php`, `public/static/notes/style.css`, a new ES module in `public/static/notes/js/`), docs (`docs/project-overview.md`, `GLOSSARY.md` for "view mode"), UI tests.
Out: backend, API, database, ADR, keyboard shortcuts, per-note view, mobile layout.

## Acceptance criteria
- Fresh browser: split view, split button pressed.
- Each button shows the right panes and sets `aria-pressed` correctly; the stored value changes.
- The choice survives a reload; an invalid stored value falls back to split.
- Scroll-sync button is disabled in editor only and preview only, enabled in split (with a note open).
- Existing UI and API tests still pass.
