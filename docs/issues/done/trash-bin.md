# Trash bin (soft delete for notes and folders)

Type: change
Priority: normal (not stated as urgent). Branch `feature/trash-bin` exists.

## Summary
Deleting a note or folder moves it to a bin instead of destroying it. The bin is a panel in the lower part of the sidebar. Items can be opened read-only and restored. The MVP has no "empty bin" and no hard delete (comes later), so nothing is ever removed for good except by deleting the user.

## Current behavior
- Every delete is a hard `DELETE`: `NoteController::delete` and `FolderController::delete` (single), `BulkController::delete` (`POST /api/delete/`, used by UI multi-select). Folder deletes run level by level via `FolderGraph::deletionLevels` under the per-user lock (`UserRepository::lock`) inside `Database::transaction()`.
- `FolderRepository::delete` and `NoteRepository::delete` run `DELETE FROM ...`. The foreign keys cascade (`migrations/001_initial.sql`).
- The UI (`actions.js`) confirms with "Delete ... cannot be undone" / "will be deleted permanently" and removes the items locally. `removeNotesLocally` closes the editor if the open note is among them (URL goes to `/` via `closeEditor` -> `syncUrl('replace')`) and calls `removeDraft` for each note.
- There is no way to get a deleted item back.

## Desired behavior
**Soft delete.** All existing delete paths mark items as deleted and keep the rows: single note, single folder, bulk `/api/delete/`, UI multi-select delete. UI confirmations say "Move to bin" and no longer say "permanently" or "cannot be undone".

**Bin.** Lists only top-level binned items: items whose parent was not binned in the same delete. One bin entry per item the user actually deleted. Inner items of a binned folder stay attached to it and are hidden.

**Restore.** Per item. It restores the item and everything inside it (the items sharing its `deleted_at`). The item returns to its original parent if that parent is alive, otherwise to the top level. Restore never fails because of the parent. Names and titles are not unique, so there are no name conflicts.

**Frozen.** A binned item behaves like a missing item (404) on every existing route: read, rename, save, move, delete, creating something inside a binned folder. Another user's item stays 404 too.

**Read-only view.** Clicking a binned note in the bin opens it read-only in the editor, with a banner "Deleted – Restore". `/notes/<id>/` for a binned note opens that read-only view. Another user's link still shows "Note not found".

## Scope
In:
- Backend: migration 004, soft-delete queries, a bin list route, a restore route, a route to read a binned note, and an `deleted_at IS NULL` filter on all existing queries.
- UI: the bin panel, read-only note view, "Move to bin" confirmations, restore button.
- Tests for each step, docs: `docs/api.md`, `docs/project-overview.md`, new `docs/adr/0010-soft-delete.md`, `GLOSSARY.md` terms (Bin, Restore, Soft delete).
- Delivery in two steps, each with its own tests (TDD, the tester writes failing tests first): (1) backend: migration, queries, API, API tests; (2) UI: UI tests, then implementation.

Out:
- "Empty bin" button and any hard delete or purge (later).
- Drag-to-bin.
- Restoring several items at once, a retention period or automatic purge.
- Searching the bin.
- Editing a binned note without restoring it.

## Edge cases and decisions
- **Data model:** nullable `deleted_at DATETIME(6)` on `folders` and `notes`, index `(owner_id, deleted_at)` on both, as migration `004_*.sql` (existing: 001, 002, 003). Existing rows get `NULL`.
- **Folder delete:** the folder and its whole subtree (subfolders and notes) get the same `deleted_at`, in one transaction under the per-user lock. Use one timestamp value for the whole operation. Bulk delete uses one timestamp for the whole request.
- **Bulk delete:** `BulkSelection::resolve` only sees alive items, so a binned item in the request gives 404 and nothing changes (all or nothing). Duplicate ids and items inside another selected folder keep today's behavior (only top-level items act, counts count top-level items).
- **Which items are "top level" in the bin:** a folder is listed if its `parent_id` is NULL or its parent has a different `deleted_at` (or is alive). A note is listed if its `folder_id` is NULL or its folder has a different `deleted_at` (or is alive). Define this rule once in the repository and test it.
- **Nested deletes of already-binned items:** deleting a folder that contains an earlier-binned note or subfolder does not touch the earlier item. It keeps its older `deleted_at`, so it stays a separate bin entry (and is still listed, because its parent's `deleted_at` differs). Restoring it later goes to the original parent if alive, which is the folder that is itself binned, so it goes to the top level. Restoring the folder restores only items with the folder's own `deleted_at`.
- **Restore with a binned parent:** restoring a note or folder whose parent is still binned (a different, older or newer, delete) puts it at the top level. Restore never fails for this reason. The parent link (`folder_id` / `parent_id`) is kept when the parent is alive; when the parent is not alive, set it to NULL on restore (so the alive tree stays consistent and `FolderGraph` sees no dangling parent).
- **Restore must not change `notes.updated_at`** (same rule as a move, see AGENTS.md). Soft delete must not change it either.
- **Restore depth:** restoring a folder to the top level or under an alive parent must respect `FolderGraph::MAX_DEPTH` (64). A subtree restored under an alive parent can only exceed 64 if the parent's depth changed since the delete (the parent was moved deeper). Decision to confirm in implementation: fall back to the top level when restoring under the original parent would exceed the limit, so restore still never fails.
- **`FolderGraph` and cycle protections:** `FolderRepository::parents()` returns only alive folders, so `FolderGraph` never sees binned folders. A folder with an alive parent chain is unaffected. The cycle and depth protections (`ancestors`, `descendants`, `depth`, `checkMove`, `deletionLevels`) stay unchanged and keep their tests. Because alive folders can never have a binned parent (a delete marks the whole subtree; restore detaches from binned parents), `parents()` must never contain a parent id that is missing from its keys; add a test for this invariant. Soft delete no longer needs `deletionLevels` for cascade-depth reasons (no `DELETE` runs), but the descendants are still needed; keep using `FolderGraph::descendants` (cycle safe).
- **Counts for the delete confirmation:** `GET /api/folders/<id>/` returns `folder_count` and `note_count` from alive items only (`withCounts` uses `parents()` and `countInFolders`, both must filter). Binned inner items are not counted. The UI computes multi-select counts from `state` (alive items only), which stays correct.
- **Bin counts:** the header shows the number of bin entries (top-level binned items), not the total number of inner items.
- **User deletion:** `bin/delete-user.php` removes the user and everything including binned items (foreign key cascade, `ON DELETE CASCADE` from `users`). No change needed; add a test that binned rows are gone after the user is deleted. Other users' bins are unaffected.
- **Concurrency:** delete and restore take the per-user lock inside `Database::transaction()`, like move and delete. Two concurrent deletes of overlapping selections must not give a half-marked subtree; the second sees the items as binned (404) or alive. Restore racing with a move or create must not produce an item below a binned parent: restore re-reads the alive graph under the lock.
- **Huge subtrees:** marking and restoring must use chunked `IN` lists (`ChunkedIds`) and bulk `UPDATE`s, not per-item queries. A subtree of 64 levels, and one with more than 1000 items, must work (bulk requests are limited to 1000 selected items, not the subtree size). Restore selects the subtree by `owner_id` and `deleted_at` (index `(owner_id, deleted_at)`), not by recursion.
- **Creating in a binned folder:** `POST /api/folders/` with a binned `parent` and `POST /api/notes/` with a binned `folder` give 404, because `find` filters `deleted_at IS NULL`. `/api/move/` with a binned `target` gives 404 (`FolderGraph::has` on alive parents only).
- **Order of checks** for new routes: login (401), CSRF (403), method (405), validation (400), then 404. Another user's binned item is 404, exactly like a missing one.
- **Drafts:** drafts of deleted notes are still removed from `localStorage` on delete (the "unsaved changes will be lost" warning stays). Restore does not bring drafts back. A binned note opened read-only creates no draft and cannot be dirty.
- **Orphan draft cleanup** (`removeOrphanDrafts` in `loadTree`) uses the alive tree, so drafts of binned notes are cleaned up as before.
- **Open note deleted:** closing the editor and URL `/` as today. Deleting a note while viewing a binned one is not possible (no delete on binned items).
- **Restore of the open binned note:** the banner "Restore" restores it, the editor switches to normal editable mode (reload the note from the server, since `updated_at` is unchanged), the note reappears in the tree and the bin entry disappears. If the restore returns 404 (for example the item was restored elsewhere), show an error and refresh tree and bin.
- **Selection and expanded state:** binned items cannot be selected in the tree or part of the multi-selection. After a delete the selection is cleared as today. After a restore, the item is selected? Not required; the restored folder's ancestors need no auto-expansion. Stored view state (`view-state.js`) skips items that are not alive, as it already does for missing ids; a stored open note that is binned is not reopened as editable.
- **Note URL on load:** `main.js` `loadTree` takes `urlNoteId` and `restoreView` checks it against the alive `noteIds`; if not found it shows "Note not found". It must additionally look the note up in the bin (via the new read route) before giving up, and open the read-only view if it is binned and the user's own. `note-url.js` itself needs no change (`/notes/<id>/` stays the URL).
- **Tree/bin consistency after reload:** reloading the page shows the same alive tree and the same bin entries as before. A delete followed by a reload shows the item only in the bin; a restore followed by a reload shows it only in the tree. The tree and the bin are loaded from the server; the bin list and tree must come from a consistent state (separate requests are acceptable; after each delete or restore the UI refreshes both).
- **Compact layout (< 768px):** the bin lives inside the sidebar overlay (see ADR 0008). Opening a binned note closes the overlay like opening a normal note. Restore button stays reachable by touch.
- **Bin UI storage:** split position (divider) and collapsed state are per user in `localStorage` under new `notebook:<userId>:...` keys (logout wipes them via `Clear-Site-Data`, like the other preferences). Corrupt or out-of-range values are ignored (clamp the split so the tree keeps a minimum height). Empty bin shows "Bin is empty" and collapses to the header.
- **Bin row label:** shows the note title or folder name with a note or folder icon (labels via `textContent`), and a Restore button with `aria-label`/`title`. Inner items are not shown. Sort like the tree (name/title, then creation time) or by `deleted_at` descending; implementation may choose, tests only require a stable, documented order (recommended: most recently deleted first).

## Acceptance criteria
### API level (PHPUnit in `tests/`, in-process, `notebook_test`)
Routes below are proposals; the final names are set in `docs/api.md` (`GET /api/bin/`, `POST /api/bin/restore/` with `{"type", "id"}` or per-item routes, and a read route for a binned note such as `GET /api/bin/notes/<id>/`). Whatever the names, all follow the check order 401, 403, 405, 400, 404.
1. Migration 004 adds `deleted_at DATETIME(6) NULL` and an `(owner_id, deleted_at)` index to `folders` and `notes`; `bin/migrate.php --test` applies it; existing rows have `NULL`.
2. `DELETE /api/notes/<id>/` answers 204; the row still exists with `deleted_at` set; `GET /api/notes/<id>/`, `PUT`, `DELETE` on it, and `GET /api/tree/` no longer include it (404 / absent).
3. `DELETE /api/folders/<id>/` answers 204; the folder and all subfolders and notes get the same `deleted_at`; none appears in `/api/tree/`; `GET`, `PATCH`, `DELETE` on the folder or any inner item give 404.
4. `POST /api/delete/` answers `200 {"deleted": {"folders": n, "notes": n}}` with the same counts as today; marks the subtrees as above; all or nothing; a binned item in the request gives 404 and changes nothing; a missing or foreign item gives 404 and changes nothing.
5. `GET /api/folders/<id>/` counts (`folder_count`, `note_count`) ignore binned items inside the folder.
6. `/api/move/` ignores binned items as sources (404) and binned folders as `target` (404). A move never changes `updated_at`. Creating a folder or note inside a binned folder gives 404.
7. `GET` on the bin list answers the user's top-level binned items only, with type, id, name or title, original parent id, and `deleted_at`; inner items of a binned folder are not listed; an earlier-binned note inside a later-binned folder is listed separately; other users' items are never listed; empty bin answers an empty list; unauthenticated gives 401.
8. Restore of a note or folder: answers 200 with the restored item (shape documented); everything inside it that shares its `deleted_at` is restored; items with an older `deleted_at` stay binned; the item returns to its original parent if alive, else the top level; the result appears in `/api/tree/` and disappears from the bin list; a note's `updated_at` is unchanged after delete and restore.
9. Restore errors: not binned (alive) item, unknown id, other user's item all give 404; invalid UUID or type gives 400 before 404; wrong method 405; missing CSRF 403; no session 401. Restoring twice gives 404 the second time.
10. Restore when the original parent is binned (older or newer delete) gives the top level and never fails. Restore under the original parent never exceeds depth 64 (falls back per the decision above).
11. Reading a binned note through the bin read route returns title, body, `updated_at` and a deleted marker; a note that is alive or foreign gives 404; the existing `GET /api/notes/<id>/` stays 404 for binned notes.
12. `FolderGraph` and `BulkSelection` unit tests still pass unchanged (their inputs are alive data only). Add tests for `parents()` and `all()` filtering, and a test that cyclic or 64-deep data is still handled.
13. Large subtree test: a 64-level folder chain with notes, and a tree with more than 1000 items under one folder, can be deleted and restored in one call each without error.
14. Concurrency/lock: delete and restore take `UserRepository::lock` (a test or code assertion in line with the existing lock tests for move and delete).
15. Deleting the user (`UserRepository::delete`) removes binned rows too.
16. No hard delete remains in any HTTP route; there is no route that removes bin items for good.

### UI level (PHPUnit + Playwright in `tests/Ui/`, fixtures through PDO)
1. Deleting a note, a folder, or a multi-selection asks "Move to bin" (text does not say "permanently" or "cannot be undone"); after confirm the items vanish from the tree and appear in the bin; Cancel changes nothing.
2. The bin is below the tree in the sidebar, with a draggable divider and a header showing the number of entries. A deleted folder is one entry, not one per inner item. The header toggles collapse; the empty bin shows "Bin is empty" and collapses to the header.
3. Split position and collapsed state survive a reload and are per user (a second user does not see them); a corrupt stored value is ignored.
4. The Restore button on a bin row restores the item: it reappears in the tree at its original place (or at the top level if the parent is binned) and leaves the bin; a folder comes back with its contents. Both tree and bin are correct after a reload.
5. Clicking a binned note opens it read-only (editor and title not editable, Save disabled, no dirty dot) with a banner "Deleted – Restore"; the banner's Restore makes the note editable and puts it in the tree. The URL `/notes/<id>/` matches while viewing it.
6. Opening `/notes/<id>/` of a binned own note loads the read-only view; of another user's note it shows "Note not found" and the URL becomes `/`. Reload while viewing a binned note keeps the read-only view.
7. Deleting the open note closes the editor and sets the URL to `/`; its draft is removed from `localStorage`; the unsaved-changes warning in the confirmation still shows for dirty notes.
8. Bin items cannot be dragged into the tree, selected in the tree, renamed or deleted; there is no way in the UI to delete from the bin permanently.
9. Compact layout (viewport < 768px): the bin is inside the sidebar overlay; opening a binned note closes the overlay; Restore works.
10. A folder delete confirmation counts only alive notes and subfolders; deleting a folder that contains an earlier-binned note leaves that note as its own bin entry.

## Pointers
- Migrations: `migrations/001_initial.sql` (schema, cascading foreign keys), `002_sessions.sql`, `003_login_attempt_indexes.sql`; new one is `004_*.sql`. Applied by `bin/migrate.php` (`Migrator`).
- Queries to change (add `deleted_at IS NULL`): `FolderRepository::all`, `find`, `parents`, `setParent`; `NoteRepository::all`, `find`, `byIds`, `setFolder`, `countInFolders`. Replace `delete` in both with a soft delete (`UPDATE ... SET deleted_at = ?`), add bin list and restore queries. `rename` and `save` take only ids and rely on the controllers' `own()` lookup, which uses `find`.
- Controllers: `FolderController` (`delete`, `withCounts`, `create`), `NoteController` (`delete`, `create`), `BulkController` (`delete` uses `deletionLevels`; `move`), `TreeController::show`. A new `BinController` follows ADR 0004 (`register(Router, ApiGuard)`, one line in `App::registerApi()`); shapes go in `Presenter`, validation in `Input`.
- Pure classes: `src/FolderGraph.php` (`MAX_DEPTH`, `descendants`, `deletionLevels`, cycle-safe loops), `src/BulkSelection.php` (`resolve` throws `NotFound` for items not in the alive graph).
- `UserRepository::lock` and `Database::transaction` for the lock rule.
- Frontend: `public/static/notes/js/actions.js` (`deleteSelected`, `deleteSelection`, `removeNotesLocally`, confirmation texts), `main.js` (`loadTree`, startup, `popstate`), `editor.js` (`openNote`, `closeEditor`, `refreshControls`, `loadIntoEditor`; needs a read-only mode and banner), `tree.js` (`renderTree`; the bin should be a new module, e.g. `bin.js`, imports acyclic as in ADR 0005, using `hooks` from `state.js`), `view-state.js` (`restoreView`, only existing ids are restored), `note-url.js` (`noteIdFromPath`, `syncUrl`), `sidebar.js` and `layout.js` (compact overlay, ADR 0008), `state.js` (keys such as `viewKey`, `expandedKey`; add new per-user keys for the bin).
- Docs to update: `docs/api.md` (new routes, changed delete semantics and 404 rules), `docs/project-overview.md` (data model, routes table, frontend behavior, tests count, "Known gaps": no hard delete or empty bin yet), new `docs/adr/0010-soft-delete.md` (soft delete, same-`deleted_at` subtree marking, restore rule, why no cascade), `GLOSSARY.md` (Bin, Restore, Soft delete), `docs/adr/0004-api-layering.md` list of controllers if a `BinController` is added. Security rules in `docs/adr/0003-security-model.md` and `AGENTS.md` (404 for foreign items, check order) must not regress.
- `docs/mvp-requirements.md` was not re-read for this brief; check it for requirements about deleting that this change replaces.

## Open questions
- Exact route names and response shapes for the bin list, restore and binned-note read are left to the backend step (document them in `docs/api.md` first and let the tester write tests against that contract).
- Restore depth fallback (top level when restoring would exceed 64 levels) is the proposed rule; the user did not discuss it explicitly.
- Bin sort order (recommended: most recently deleted first) was not specified by the user.
