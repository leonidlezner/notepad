# Dissolve state.js into single-owner declarations

Type: refactor (behavior-preserving, no new logic)
Priority: low

## Summary
After the earlier refactors `state.js` held only identity (`userId`, `csrfToken`, `draftPrefix`), two single-owner variables (`state.bin`, `state.drag`) and 26 DOM handles (`el`), 15 of which have one user. Give each module its own handles and variables and shrink the shared file to what is really shared.

## Done
- `identity.js`: `userId`, `csrfToken` (used by `api.js`, `prefs.js`, `view-state.js`, `drafts.js`).
- `dom.js`: `el` with only the shared handles: `tree`, `sidebar`, `editor`, `title`, `toolbarType`, `save`, `download`, `rename`, `del`. Resolved at import time like before.
- Moved to their owner as top-level constants: the sidebar toggle and backdrop (`sidebar.js`), the sidebar divider (`dividers.js`), the create slot (`toolbar.js`), the document content slot (`type-host.js`), the status line (`api.js`), the logout form (`main.js`), the binned banner and the empty state (`document.js`), the seven bin handles (`bin.js`). `draftPrefix` is private to `drafts.js`. `state.bin` is a private variable of `bin.js`, `state.drag` of `dragdrop.js`.
- Deleted: `state.js`, the dead `el.toolbar`.

## Verification
No logic moved, so no new tests: ESLint (no unused or undefined names), a grep showing no reference to `state.js`, and the whole API and UI suites (`composer check`).

## Docs
`docs/frontend.md` modules list; `docs/development.md` (the stale `hooks` sentence). ADR 0005 still says shared mutable flags live in a `flags` object; ADRs are a record, so it is not edited.
