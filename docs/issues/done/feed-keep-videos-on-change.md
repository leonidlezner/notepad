# Feed keeps playing videos when other entries change

Type: bug
Priority: normal (not stated as urgent)

## Summary
In a feed document, YouTube videos reload (and a playing video restarts) whenever any entry is posted, deleted or edited.

## Current behavior
Steps: open a feed with an entry containing a YouTube link (shown as `div.feed-video > iframe`), play the video, then post a new entry (or delete/edit another one).
Actual: the video restarts/reloads. `render()` in `public/static/notes/js/types/feed.js` calls `list.replaceChildren()` and rebuilds every `li.feed-entry` on every change (post, delete, edit start, update, cancel), so all iframes are destroyed and recreated.
Expected: the video keeps playing. Happens every time.

## Desired behavior
Entries not affected by a change keep their DOM nodes, so their iframes are never recreated. Only the affected entries are added, removed or re-rendered.

## Scope
In: post, delete, start edit, update and cancel on other entries must not reload any video of an unaffected entry.
Out: scroll position, focus and text selection guarantees (user said videos only). Behavior when opening or switching documents (a full rebuild and video reload is fine). No change to the API, link preview or ADR 0015 rules.

## Edge cases and decisions
- The entry being edited (the one holding the video) may reload: entering edit mode, Update and Cancel may recreate its video.
- Deleting the entry with the video removes it, naturally.
- Newest-first order and existing edit-draft, focus-after-cancel and read-only (bin) behavior stay as they are.
- Entries whose text/preview did not change must not be re-rendered; a changed entry may be re-rendered.
- Link-preview cards (non-video) may follow the same approach but are not required.

## Acceptance criteria
UI level (Playwright, `tests/Ui/`):
- Feed with a YouTube entry A: mark the iframe node (e.g. set a JS property on it). Post a new entry: the same iframe node still exists in the DOM with the marker, and its `src` is unchanged.
- Same check after deleting another entry, after starting an edit on another entry, and after Update and Cancel on another entry.
- Editing the video entry itself: no requirement on iframe identity; the entry still shows the video after Update/Cancel.
- Deleting the video entry removes its iframe; the empty state and entry order still work.
- Opening/reloading the document still shows all videos.
API level: no API change; existing feed API tests must keep passing.
Update `docs/frontend.md` and `docs/project-overview.md` if the rendering approach is described there.

## Pointers
- `public/static/notes/js/types/feed.js`: `render()` (about line 185), `renderEditor`, `startEdit`, `stopEdit`, `applyEdit`, `removeEntry`, `videoPlayer` (line ~57).
- `docs/adr/0015-link-preview.md`, `docs/issues/feed-document.md` (wireframes).
- Existing feed UI tests in `tests/Ui/`. Frontend has no build step and no inline scripts (CSP).

## Open questions
None.
