# 10. Soft delete and the bin

Status: accepted

## Context
Deleting a note or folder was final. A bin lets users take it back. Emptying the bin is the only way to remove data for good.

## Decision
- `folders` and `notes` get a nullable `deleted_at DATETIME(6)` (migration 004, index on `owner_id, deleted_at`). Deleting a folder sets the same `deleted_at` on it and on everything inside it that is not binned already, in one transaction under the per-user lock. Items binned earlier keep their own time.
- Every read query filters `deleted_at IS NULL`, including `FolderRepository::parents()`, so `FolderGraph` only ever sees live folders. A binned item is 404 on every normal route.
- The bin lists the top-level entries: items whose parent is not binned at the same time. Restore works on those entries and brings back everything sharing their `deleted_at`. The item returns to its original parent if it is alive and the depth limit holds, else to the top level. Restore never changes `updated_at`.
- Deleting a user still removes everything, binned rows included (foreign keys cascade, leaf folders first).

- The UI shows the bin as the lower part of the sidebar. A binned note opens read-only (`/notes/<id>/` too); only top-level entries have a Restore button.

## Consequences
Data only grows until the user empties the bin (`DELETE /api/bin/`, all or nothing, no per-item purge). Emptying removes leaf folders first, like user deletion, because MySQL stops foreign key cascades after 15 levels. `FolderGraph::deletionLevels` is not used by the app.
