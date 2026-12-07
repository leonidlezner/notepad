# Feed document type

Type: change
Status: wireframes for review (no code yet)

## Summary
A third document type, the **Feed** (ADR 0014): a composer on top, a list of entries below, like a social feed. Prototype: text entries only. Later: URLs, YouTube videos, maps.

## Decisions
- Name: Feed (type id `feed`), item: Entry, action: Post (`GLOSSARY.md`).
- Stored as JSON in `body` (ADR 0014); posting and deleting are edits saved with Save / Ctrl+S; drafts and conflicts as for notes.
- Entry: plain text, max 2,000 characters, newest first, timestamp. Delete with confirm. No edit, search or pagination.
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

## Open layout questions for review
1. Composer on top and fixed while the list scrolls, or scrolls away with the list? (Wireframe 1 assumes fixed.)
2. Timestamp style: relative ("Today 14:32") as drawn, or always full date?
3. Delete: always-visible 🗑 as drawn, or only on hover (desktop)?
4. Toolbar icon for "New feed": a list/rss-like icon, as drawn (🗒).

## Out of scope
Edit entries, URLs, YouTube, maps, images, search, pagination, reordering, Markdown in entries.
