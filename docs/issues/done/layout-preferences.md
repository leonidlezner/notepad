# Layout preferences and dividers: one preference module and one divider module

Type: refactor (behavior-preserving)
Priority: normal

## Summary
Six per-user layout settings (sidebar width, editor | preview split, bin layout, sidebar collapsed, view mode with its compact twin, scroll sync) are each read and written with their own `try/catch` in five modules, and the divider gesture (mouse drag, arrow keys, double-click reset) is written three times (`dividers.js` once for the sidebar and the pane divider, `bin.js` again for the bin). Replace both with two small deep modules that are tested through node. No user-visible change. Fifth refactor after the tree selection, tree model, open document and tree operations modules.

## Current behavior (friction)
- `localStorage` try/catch with its own format in `dividers.js` (number), `bin.js` (JSON `{collapsed, height}` validated), `sidebar.js` (`collapsed` / `open`), `view-mode.js` (enum, two keys), `scroll-sync.js` (`1` / `0`).
- Key constants in `state.js` used by one module each (`sidebarWidthKey`, `splitKey`, `binKey`, `sidebarKey`); `view-mode.js` and `scroll-sync.js` build their keys from `userId` themselves (inconsistent).
- `dividers.js` `wire()` (mousedown, `mousemove` and `mouseup` on the document, ArrowLeft/ArrowRight, dblclick reset, store on mouse up / key / reset) is repeated in `bin.js` for the vertical bin divider (no dblclick; ArrowUp grows, ArrowDown shrinks; limit derived from the sidebar height), each with its own `KEY_STEP = 20` and min/max constants.
- Only Playwright tests cover the clamp and persistence rules (`SidebarDividerUiTest`, `PaneDividerUiTest`, `BinLayoutUiTest`, `BinCompactUiTest`, `SidebarToggleUiTest`, `ViewModeUiTest`, `MobilePreviewModeUiTest`, `ScrollSyncUiTest`).

## Desired behavior (design agreed)
- Files:
  - `public/static/notes/js/preference.js`: pure. `createPreference({ storage, key, fallback, parse, serialize })` -> `{ get(), set(value) }` plus small helpers for the formats: a finite number, an enum with a fallback, a flag with its two stored words, a validated JSON object. No imports. `storage` is a port with `getItem(key)` / `setItem(key, value)` (`localStorage` in the browser, an in-memory object in node).
  - `public/static/notes/js/prefs.js`: browser file; builds every layout preference once with `userId` and `localStorage` and exports them (`prefs.sidebarWidth`, `prefs.split`, `prefs.bin`, `prefs.sidebarCollapsed`, `prefs.viewMode`, `prefs.viewModeCompact`, `prefs.scrollSync`). It is the one place that lists every stored layout setting, its key and its default.
  - `public/static/notes/js/divider.js`: `wireDivider(element, config, { root })`; imports nothing; `root` is the event target for `mousemove` / `mouseup` (the `document`; node's `EventTarget` in tests).
- Preference rules: `get()` reads storage on the first call and caches the value (today's modules read once at load); `set(value)` caches it and writes it through; a failing `getItem` or `setItem` is swallowed (the value then is the fallback, or just not remembered); an unparsable or invalid stored value gives the fallback.
- Keys and value formats do not change (users keep their settings): `notebook:<userId>:sidebar-width` (number), `:split` (number, the editor share), `:bin` (JSON `{ "collapsed": bool, "height": number|null }`, height must be finite and at least 60 else null), `:sidebar` (`collapsed` or `open`), `:view-mode` (`editor` | `split` | `preview`, fallback `split`), `:view-mode-compact` (`preview`, anything else is `editor`), `:scroll-sync` (`1` / `0`; anything but `0` is on). The constants leave `state.js` (`sidebarWidthKey`, `splitKey`, `binKey`, `sidebarKey`); `viewKey`, `expandedKey`, `draftPrefix` stay (other storage shapes).
- Divider rules: `config = { axis, keys: [shrinkKey, growKey], step, size: { read(), write(value), store() }, fromPointer(pointer, grab), reset, grabFrom? }`. `grabFrom()` (optional) gives the coordinate the grab offset is measured from at mouse down; the default is the divider's own start edge (the bin measures from the top of the bin, not of its divider). Mouse down (prevented) takes `grab` = pointer minus the element's start edge on the axis; every `mousemove` on `root` calls `size.write(fromPointer(pointer, grab))`; `mouseup` removes both listeners and calls `size.store()` once (not on each move). A key in `keys` (prevented) calls `size.write(size.read() + direction * step)` then `store()`. A `dblclick` calls `reset()` then `store()` only when `reset` is given; without `reset` there is no `dblclick` handler (the bin). Clamping is done by the caller's `write`. Both axes use the pointer's `clientX` or `clientY`.
- Callers: `dividers.js` keeps the sidebar (clamp to 160..60% of the window, default 280, applied as `style.width`, not in the compact layout) and the pane divider (`initPaneDivider({ panes, divider, editorHost })` stays the export `types/markdown.js` calls; ratio clamped 0.2..0.8, default 0.5, applied as `--split-editor` / `--split-preview`); `bin.js` keeps the list, the collapse toggle and `applyLayout` and configures its divider with `wireDivider` (`ArrowUp` grows, `ArrowDown` shrinks, minimum 60, limit sidebar height minus 60, no reset); `sidebar.js`, `view-mode.js` and `scroll-sync.js` use their preference.

## Scope
In: the three new files, the five modules above, `state.js` (the four constants), tests, docs.
Out: any user-visible change, the drafts (`drafts.js`) and the view state (`view-state.js`: `sessionStorage` view, expanded folders), the compact-layout breakpoint (`layout.js`), CSS, the divider markup, logout behavior (it does not clear layout preferences), api or server changes.

## Edge cases and decisions
- Behavior must stay identical, including: sizes are stored on mouse up, on a key press and on a reset, never during a drag; the bin divider has no double-click reset and its arrow keys are inverted; clamps use the same numbers and rounding (`Math.round` for pixels, none for the split ratio); a blocked storage means defaults and nothing remembered; `view-mode` writes the wide or the compact key depending on the layout at the time of the change and never the other.
- The pane divider state is one value shared by all mounts (read once), as today.
- Module-level reads at import time stay lazy (first `get()`), which is later than today but before the first use; the UI tests pin the resulting layout.
- No ADR. New glossary term: **Layout preference**.

## Rollout
1. `tests/PreferenceTest.php` and `tests/DividerTest.php` first (node), then `preference.js` and `divider.js`; still unused.
2. One change: `prefs.js`, the five callers, the four constants removed from `state.js`. `composer check` green. The existing UI tests are not edited; if one reads a removed internal, flag it.

## Acceptance criteria
- `tests/PreferenceTest.php` (node, skipped without node): number, enum, flag and JSON preferences, each with a valid value, a missing value, an invalid value and a storage that throws on read and on write; the cache (storage read once, `set` visible to `get`, written through); the exact stored strings for every format listed above; the bin layout validation (non-object, wrong types, height below 60).
- `tests/DividerTest.php` (node, skipped without node; `EventTarget` stand-ins for the element and `root`, scripted events with `clientX` / `clientY`, a `preventDefault` spy): mouse down takes the grab offset on both axes; moves write `fromPointer` results; `mouseup` stores once and detaches (later moves do nothing); no store during moves; keys step in both directions on both axes and ignore other keys; keys are prevented; `dblclick` resets and stores when `reset` exists and nothing happens when it does not; mouse down is prevented.
- The whole API and UI suites pass unchanged (`composer check`).
- `sidebarWidthKey`, `splitKey`, `binKey` and `sidebarKey` no longer exist (grep); no module outside `prefs.js` writes the six layout keys; `bin.js` and `dividers.js` no longer contain their own mouse and key divider loops.

## Pointers
- Current code: `dividers.js`, `bin.js` (`readLayout`, `saveLayout`, `setHeight`, `initBin`), `sidebar.js`, `view-mode.js`, `scroll-sync.js` (`readEnabled`, `setEnabled`), `state.js`, `types/markdown.js` (`initPaneDivider`).
- Pattern to copy: `tests/TreeModelTest.php`, `tests/ScrollMapTest.php` (node harness).
- Docs: `docs/frontend.md` (modules list, the divider, sidebar, view-mode, scroll-sync and bin bullets), `GLOSSARY.md`.

## Open questions
None.
