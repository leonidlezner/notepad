# Feed document type

Type: change
Status: wireframes for review (no code yet)

## Summary
A third document type, the **Feed** (ADR 0014): a composer on top, a list of entries below, like a social feed. Prototype: text entries only. Later: URLs, YouTube videos, maps.

## Decisions
- Name: Feed (type id `feed`), item: Entry, action: Post (`GLOSSARY.md`).
- Stored as JSON in `body` (ADR 0014); posting and deleting are edits saved with Save / Ctrl+S; drafts and conflicts as for notes.
- Entry: plain text, max 2,000 characters, newest first, timestamp. Delete with confirm. Entries can be edited in place (see "Editing entries"). No search or pagination.
- Ctrl/Cmd+Enter posts; empty or whitespace-only cannot be posted.
- Server validates only the outer shape. New toolbar button "New feed".

## Wireframes

### 1. Desktop, feed with entries
```
+--------------------------------------------------------------------------------------+
| [☰] [💾] [⬇] | [📁+] [📝+] [✏+] [🗒+ Feed]  ...  Saved          alice   [Log out]      |
+------------------+-------------------------------------------------------------------+
| ▾ 📁 Projects    | [ Title: Ideas feed                                            ]  |
|     📝 Plan      | +---------------------------------------------------------------+ |
|   🗒 Ideas feed •|   +-----------------------------------------------------------+   |
|   📝 Todo        |   | What's on your mind?                                      |   |
|                  |   |                                                           |   |
|                  |   +-----------------------------------------------------------+   |
|                  |   1,980 left                         Ctrl+Enter     [  Post  ]    |
|                  |  ---------------------------------------------------------------  |
|                  |   +-----------------------------------------------+   |
|                  |   |  Try the new editor layout on a tablet.      |   |
|                  |   |                                               |   |
|                  |   |  Today 14:32                            [🗑]  |   |
|                  |   +-----------------------------------------------+   |
|                  |                                                       |
|                  |   +-----------------------------------------------+   |
|                  |   |  Idea: weekly review note.                    |   |
|                  |   |  Second line of the same entry.               |   |
|                  |   |                                               |   |
|                  |   |  Today 09:10                            [🗑]  |   |
|                  |   +-----------------------------------------------+   |
|                  |                                                       |
|  ---- Bin (0) -- |                                                                   |
+------------------+-------------------------------------------------------------------+
```
- Entries are cards (16 px padding, 16 px between cards). The date and the delete button are in a footer row below the text.
- The feed column is centered, max width about 640 px. The composer stays on top; the list scrolls under it.
- Counter shows remaining characters, only when under 200 left (otherwise hidden). Post is disabled while the text is empty.
- `•` in the tree = unsaved (posting made the feed dirty). Save is in the toolbar as usual.

### 2. Empty feed
```
|   +-----------------------------------------------------------+   |
|   | What's on your mind?                                      |   |
|   +-----------------------------------------------------------+   |
|                                                [  Post  ] (off)   |
|  ---------------------------------------------------------------  |
|                                                                   |
|                  No entries yet.                                  |
|                  Write something above and post it.               |
```

### 3. Delete confirm (native confirm, like other destructive actions)
```
        +------------------------------------+
        | Delete this entry?                 |
        |                  [Cancel]  [  OK ] |
        +------------------------------------+
```
The entry is removed from the list and the feed becomes dirty; it is gone for good once saved.

### 4. Compact (phone) layout
```
+-------------------------------+
| [☰] [💾] ...           alice  |
+-------------------------------+
| Title: Ideas feed             |
| +---------------------------+ |
| | What's on your mind?      | |
| |                           | |
| +---------------------------+ |
|                   [  Post  ]  |
| +---------------------------+ |
| | Try the new editor        | |
| | layout on a tablet.       | |
| |                           | |
| | Today 14:32          [🗑] | |
| +---------------------------+ |
|                               |
| +---------------------------+ |
| | Idea: weekly review note. | |
| |                           | |
| | Today 09:10          [🗑] | |
| +---------------------------+ |
+-------------------------------+
```
Sidebar is the existing overlay. The feed uses the full width with 12 px padding. The delete button is always visible (no hover on touch). Ctrl+Enter hint hidden.

### 5. Binned feed (read-only)
```
| [ Restore banner: This feed is in the bin.            [Restore] ]  |
| [ Title: Ideas feed (read-only)                                ]  |
|   (no composer)                                                   |
|  ---------------------------------------------------------------  |
|   Today 14:32                                                     |
|   Try the new editor layout on a tablet.          (no delete)     |
```

## Editing entries (wireframes for review, no code yet)

Decisions: a pencil `.feed-edit` (aria-label "Edit entry") in the footer next to delete turns that card's text into a textarea in place. Buttons **Update** and **Cancel** (not "Save": that means saving the document). Ctrl/Cmd+Enter updates, Escape cancels. Update is disabled for empty or whitespace-only text; same 2,000 limit and counter as the composer. Update keeps the entry's position, sets `updated_at` on the entry and shows "· edited" after the date; the document becomes dirty (normal Save). Unchanged text just closes the editor (no edit). One entry in edit mode at a time; starting another edit, opening another document or reloading drops the unsent text silently (no draft). A binned feed has no pencil.

### 6. Entry, normal and editing (desktop)
```
 Normal                                               Editing
+-----------------------------------------------+    +-----------------------------------------------+
|  Try the new editor layout on a tablet.       |    | +-------------------------------------------+ |
|                                               |    | | Try the new editor layout on a tablet.|   | |
|  Today 14:32 · edited               [✎]  [🗑] |    | |                                           | |
+-----------------------------------------------+    | +-------------------------------------------+ |
                                                     |  1,960 left            [ Cancel ]  [ Update ] |
                                                     +-----------------------------------------------+
```
- The textarea has the card's text width and grows to fit (min. 3 rows). The card keeps its place in the list; other cards stay unchanged and usable.
- While editing, the footer shows the date on the left (with "edited" if it was) and the counter. The pencil and delete are hidden for that card, replaced by Cancel and Update.
- The counter follows the composer rule: shown only with 200 or fewer characters left.

### 7. Editing, compact (phone)
```
+-------------------------------+
| +---------------------------+ |
| | Try the new editor        | |
| | layout on a tablet.   |   | |
| +---------------------------+ |
|  1,960 left                   |
|        [ Cancel ]  [ Update ] |
+-------------------------------+
```
Normal state on a phone: pencil and delete always visible (no hover on touch), as in wireframe 4. The buttons wrap under the counter when the width is short.

### 8. Binned feed
No pencil and no delete (as in wireframe 5).

## Open questions for the edit UI
1. Pencil and delete always visible (as drawn), or the pencil also hidden until hover on desktop?
2. "· edited" shown for any edit, as drawn, or with the edit time ("edited 15:10")?
3. Should clicking the text itself (double-click) also start editing, besides the pencil?

## Earlier open layout questions

1. Composer on top and fixed while the list scrolls, or scrolls away with the list? (Wireframe 1 assumes fixed.)
2. Timestamp style: relative ("Today 14:32") as drawn, or always full date?
3. Delete: always-visible 🗑 as drawn, or only on hover (desktop)?
4. Toolbar icon for "New feed": a list/rss-like icon, as drawn (🗒).

## Out of scope
URLs, YouTube, maps, images, search, pagination, reordering, Markdown in entries.
