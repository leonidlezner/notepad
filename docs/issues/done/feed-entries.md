# Feed entries module: the feed's rules, edit session and preview flow outside the renderer

Type: refactor (behavior-preserving)
Priority: normal

## Summary
`types/feed.js` is one 477-line closure with 14 mutable variables. The pure feed rules (parse, serialize, limits, trimming, the no-op edit, the preview decision) and the asynchronous flows (post and edit with the link preview, the busy state, the stale-answer guard) share it with the DOM, so every rule change touches the renderer and only Playwright can test the rules. Move the rules, the edit session and the flows into one pure module behind injected ports, tested through node. `types/feed.js` keeps all DOM building. No user-visible change, no change of the stored format (ADR 0014). Seventh refactor in the series; follows `open-document.js`.

## Current behavior (friction)
- `load(value)`: `''` is an empty feed; otherwise `JSON.parse`, requires `{ type: 'feed', entries: [] }` else throws; keeps entries with a string `text`, maps them to `{ id: String(e.id ?? newId()), text, created_at: String(e.created_at ?? '') }` plus `updated_at` when truthy (as a string) and `preview` when an object (passed through unchecked, rendering validates it with `validPreview`); resets `editingId`, `busy`, bumps `generation`, clears the composer.
- `serialize()`: no entries -> `''`, else `JSON.stringify({ type: 'feed', version: 1, entries })`.
- `submit()` (post): ignored when read-only, busy or the trimmed text is empty; `firstLink(text)`; when there is a link that is not a YouTube link: `busy`, fetch the preview (`fetchPreview` with a 7 s abort), and when `generation` changed meanwhile (a `load` happened) the answer is dropped; then `entries.unshift({ id: newId(), text: value.slice(0, 2000), created_at: now ISO })` plus the `preview` when there is one; clear the composer, render, focus, `host.onChange()`.
- `applyEdit(id)`: ignored when busy, the entry is gone or the trimmed draft is empty; an unchanged text only stops the edit; the preview is reused when the new first link equals `entry.preview.url`, skipped for YouTube links, otherwise fetched (`busy`; a changed `generation` or a different `editingId` afterwards drops the answer); then `entry.text = value.slice(0, 2000)`, `entry.updated_at = now ISO`, `entry.preview` set or deleted, `stopEdit`, `host.onChange()`.
- `removeEntry(id)`: ignored when read-only; asks `confirm('Delete this entry?')` (a view concern); clears `editingId` when it was the removed one; `host.onChange()`.
- Only Playwright tests cover it (`FeedUiTest`, `FeedEditUiTest`, `FeedLinkPreviewUiTest`, `FeedMarkdownUiTest`, `FeedCopyUiTest`, `FeedKeepVideosUiTest`, `FeedYoutubeUiTest`); `YoutubeIdTest` covers `youtube.js` under node.

## Desired behavior (design agreed)
- Files:
  - `public/static/notes/js/feed-entries.js`: the pure factory `createFeedEntries({ firstLink, fetchPreview, newId, now, onChange })`. It imports only `./youtube.js` (`youtubeId`), which is already pure. No DOM, `fetch` or `window`.
  - `public/static/notes/js/types/feed.js`: creates one instance per mounted feed in `mount`, supplies the ports, renders from the module's state and calls its intents.
- Ports: `firstLink(text)` -> the first http(s) link of the rendered Markdown that is not inside code, or null (needs the DOM and DOMPurify, so the view supplies it); `fetchPreview(url)` async -> a preview object or null (wraps the api call, the 7 s abort and the answer validation; it never throws for a failed request); `newId()`; `now()` -> ISO string; `onChange({ kind })`.
- Interface:
  - Queries: `entries()` (the live array; the view only reads it), `editing()` -> `{ id, draft }` or null, `busy()` -> `'posting' | 'updating' | null`, `readOnly()`, `serialize()`.
  - Intents: `load(value)` (same parse and the same thrown errors; resets the session and bumps the internal generation), `post(text)` async -> `{ ok: true } | { ok: false, reason: 'readonly' | 'busy' | 'empty' | 'stale' }`, `startEdit(id)`, `input(value)` (stores the edit draft silently), `stopEdit()`, `applyEdit()` async -> `{ ok: true } | { ok: false, reason: 'busy' | 'none' | 'empty' | 'unchanged' | 'stale' }` (`unchanged` also stops the edit), `remove(id)` (no confirm; the view asks first), `setReadOnly(bool)`.
  - Notification: `onChange({ kind: 'entries' | 'editing' | 'busy' | 'document' })`: `entries` when the list changed, `editing` when the session started, ended or moved, `busy` when it changed, and `document` whenever the stored value changed (the view then calls `host.onChange()`). A `post`, an `applyEdit` that changed something and a `remove` emit `entries` then `document`.
- Rules that move in, unchanged: the 2000-character limit applied with `slice(0, 2000)` after the trim; trimming before every check; preview reuse when the unchanged link equals the entry's preview url; no preview for YouTube links; a failed preview (`null`) posts or saves without a preview and deletes an old one on edit; the stale-answer guard (`load` during a fetch, or a different edit session, drops the result and returns `stale` without changing entries); `post` and `applyEdit` refuse while `busy`; the busy label state is exposed, the labels stay in the view.
- The view keeps: the composer (textarea, counter, post button and its labels, read-only toggling), list and item rendering with the signature reuse, the editor textarea with its Ctrl+Enter and Escape keys, the focus handling, `formatTime`, the copy button, the video player, the preview card, `validPreview`, the delete confirm, and `markdownNodes` (also behind `firstLink`).

## Scope
In: the new module, `types/feed.js`, tests, docs.
Out: any user-visible change, the stored format, the other type modules, `youtube.js`, the link-preview api and server, the feed CSS.

## Edge cases and decisions
- Behavior must stay identical, including: ids and timestamps are generated at the moment the entry is created; `post` with a link whose preview fetch fails still posts; a `load` while a post is in flight drops the entry silently (`stale`); an edit whose entry was removed meanwhile does nothing (`none`).
- `host.onChange()` is called exactly where it is today (post, applyEdit with a change, remove).
- No ADR, no new glossary term (Feed, Entry and Link preview exist).

## Rollout
1. `tests/FeedEntriesTest.php` first (node; fake `firstLink`, `fetchPreview` with deferred answers, `newId`, `now`), then `feed-entries.js`; still unused.
2. One change: `types/feed.js` switched to the module. `composer check` green. The existing UI tests are not edited.

## Acceptance criteria
- `tests/FeedEntriesTest.php` (node, skipped without node) covers at least: `load` (empty string, valid feed, wrong type or non-array entries throwing, dropped entries without text, id and created_at coercion, a generated id, `updated_at` and `preview` handling, the session reset); `serialize` (empty list as `''`, the exact JSON shape); `post` (read-only, busy, empty and whitespace, trimming, the 2000 limit, newest first, id and timestamp from the ports, no link, a YouTube link without a fetch, a link with a preview, a failed preview, `onChange` kinds in order, a `load` during the fetch gives `stale`); the edit session (`startEdit` of an unknown id, `input`, `stopEdit`, one session at a time); `applyEdit` (busy, no session, empty, unchanged stops the edit, preview reused for the same link, fetched for a new link, dropped for YouTube, deleted when the new text has no link, failed fetch, `updated_at`, stale after `load` and after a different session, `onChange` kinds); `remove` (clears the session when it removes the edited entry, unknown id, read-only); `setReadOnly`.
- The whole API and UI suites pass unchanged (`composer check`).
- `types/feed.js` no longer contains the parse, the serialize, the limit or the `generation` and `busy` variables (grep).

## Pointers
- Current code: `public/static/notes/js/types/feed.js`, `youtube.js`, `docs/adr/0014-feed-document-type.md`, `docs/adr/0015-link-preview.md`.
- Pattern to copy: `open-document.js`, `tests/OpenDocumentTest.php` (deferred answers), `tests/YoutubeIdTest.php`.
- Docs: `docs/frontend.md` (Feed bullet and modules list).

## Open questions
None.
