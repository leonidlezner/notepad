# Preview mode in the compact layout

Type: change
Priority: not stated (normal)

## Summary
In the compact layout (window < 768px) the user can switch between editor-only and preview-only. Split view stays wide-only.

## Current behavior
`view-mode.js` `show()` forces `editor` when `isCompact()`. `editor.js` `refreshControls` disables the three view buttons and the sync-scroll button in compact. ADR 0008 states this ("Compact forces the editor-only view ... buttons are disabled"). On a phone the preview cannot be seen.

## Desired behavior
- Compact offers two modes: Editor and Preview. Their buttons are enabled (when a note is open, as on wide).
- The Split button and the sync-scroll button are hidden in compact (not just disabled). They reappear on wide.
- Compact has its own per-user preference `notebook:<userId>:view-mode-compact` (`editor` or `preview`; anything else or missing means `editor`). The wide preference `notebook:<userId>:view-mode` is never changed by choices made in compact, and vice versa.
- Compact shows its own mode, wide shows the wide mode; crossing the breakpoint switches between them.
- Focus moves to the editor only when switching to Editor (existing behavior for non-preview modes), not to Preview.

## Scope
In: `view-mode.js`, `editor.js` refreshControls, `style.css` (hide split and sync-scroll buttons in compact), ADR 0008 update, `docs/project-overview.md`.
Out: split in compact, changes to wide behavior, backend/API.

## Edge cases and decisions
- Crossing the breakpoint is a pure layout change: editor content, dirty state and drafts untouched. Wide -> compact shows the compact preference (default editor); compact -> wide shows the wide preference.
- Choosing Preview in compact does not change the wide mode.
- No note open: view buttons stay disabled as today.
- The hidden buttons must not be reachable by keyboard (use `hidden`/`display:none`).
- The 40px tap targets in compact still apply to the visible buttons.

## Acceptance criteria
UI level (viewport < 768px, note open):
- Editor and Preview buttons are enabled; Split and sync-scroll buttons are not visible.
- Clicking Preview hides the editor host, shows the rendered preview, Preview is aria-pressed. Clicking Editor reverses it and focuses the editor.
- With wide key `split` and no compact key: compact shows editor (Editor pressed); after resizing to wide, split is shown.
- With compact key `preview`: compact shows preview on load; the wide key is untouched.
- Choosing Preview in compact stores `preview` in the compact key only; resizing to wide still shows the wide mode.
- A corrupt compact value means editor.
- At >= 768px: all three view buttons and sync-scroll visible and behave as before.
- Resizing across the breakpoint keeps unsaved editor text and dirty dot.
- Preview content updates with the current (unsaved) editor text.
API level: no change (no backend impact); existing API suite stays green.
Update the existing UI tests that assert the disabled buttons in compact.

## Pointers
- `public/static/notes/js/view-mode.js`, `layout.js`, `editor.js` (lines ~62-63), `state.js` (`el.view*`), `style.css` (lines ~112-113 and the compact `@media` block)
- `docs/adr/0008-compact-layout.md` (line "Compact forces the editor-only view" must be changed, or a new ADR superseding it), `docs/issues/done/mobile-collapsible-sidebar.md`, `tests/Ui/`

## Open questions
None.
