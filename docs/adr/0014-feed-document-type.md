# 14. The feed document type

Status: accepted

## Context
A third document type (ADR 0012): a feed with a composer on top and a list of entries below, like a social feed. The prototype has text entries only; URLs, videos and maps are planned.

## Decision
- **Stored as JSON in `body`**, like Excalidraw: `{"type": "feed", "version": 1, "entries": [{"id", "text", "created_at", "updated_at"?}]}` (`updated_at` only on an edited entry; no `version` change), newest first. The tree, bin, restore, drafts, conflict check and note URLs work unchanged. Posting or deleting an entry is an edit that Save writes. The server only checks the outer shape (empty, or a JSON object with `"type": "feed"` and a list `entries`).
- **Entry:** plain text, at most 2,000 characters, line breaks kept, no Markdown and no link detection yet. A later entry kind adds a `kind` field; entries without one are text.

## Considered options
A separate `entries` table with one API call per entry fits a feed better (post without Save, no whole-document conflicts, pagination). It breaks the host contract (Save, drafts, conflicts) and needs a second save path. Dropped for the prototype; revisit when entries carry media or a feed grows large.

## Consequences
The whole feed is one text, limited by the 2 MB request limit and the 5 MB draft quota. A long feed means a large save and conflicts at document level.
