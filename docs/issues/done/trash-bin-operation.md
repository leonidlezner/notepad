# One "bin these items" operation on the server

Type: refactor (behavior-preserving, one race closed)
Priority: low

## Summary
Moving items to the bin is implemented three times: `DELETE /api/notes/<id>/` (`NoteController::delete`), `DELETE /api/folders/<id>/` (`FolderController::delete`) and `POST /api/delete/` (`BulkController::delete`). Restore and empty already sit behind `TrashService`; delete does not. Add one `TrashService::bin()` that owns the lock, the selection resolve, the shared timestamp and both deletes, and have the three endpoints call it. No API change.

## Current behavior (friction)
- `BulkController::delete`: under `UserRepository::locked()`: `FolderGraph::fromParents(folders->parents())`, `BulkSelection::resolve(...)` (404 when any requested item is missing, foreign or binned, so nothing is binned), one `Database::now()` for both repositories, `notes->delete(selection->notes keys, $at)`, `folders->delete(selection->folders, $at)`. Response `{ "deleted": { "folders": count(selection->folders), "notes": count(selection->notes) } }` (the top-level selected items).
- `NoteController::delete` / `FolderController::delete`: `own()` (the live item or 404) BEFORE the lock, then inside the lock `notes->delete($owner, [$id])` / `folders->delete($owner, [$id])` (the timestamp defaults to now inside the repository). Response 204, no body. A check-then-act gap: the existence check is not inside the lock.
- `FolderRepository::delete` expands the subtree itself (it builds the graph again: a bulk delete builds it twice) and bins the folders and the notes inside them with one timestamp; items already in the bin keep their own time.
- `TrashService` holds `restore` and `empty` under the lock, `Trash` the pure restore rules.

## Desired behavior (design agreed)
- `TrashService::bin(int $owner, array $folderIds, array $noteIds): array{folders: int, notes: int}`:
  - runs inside `UserRepository::locked($owner, ...)`;
  - builds the graph from `FolderRepository::parents()`, resolves with `BulkSelection::resolve($graph, $notes->byIds($owner, $noteIds), $folderIds, $noteIds)` (throws `NotFound` for any missing, foreign or already binned item; nothing is binned then);
  - takes one `Database::now()` (the service gets the `PDO` or a clock; keep `Database::now($pdo)` usage as today) and calls `notes->delete($owner, array_keys($selection->notes), $at)` then `folders->delete($owner, $selection->folders, $at)`;
  - returns `['folders' => count($selection->folders), 'notes' => count($selection->notes)]`.
- `BulkController::delete`: `Input::items` as today, `trash->bin(...)`, the same JSON response. `NoteController::delete`: `trash->bin($owner, [], [$id])`, 204. `FolderController::delete`: `trash->bin($owner, [$id], [])`, 204. The controllers receive `TrashService` (constructed in `App::registerApi()` like `BinController`'s). The id is lower-cased and validated as today (a malformed id is 404 as today).
- The only behavior change: the single endpoints' existence check now runs inside the lock (a repeat delete of a binned item is still 404; under a true race the second of two concurrent deletes of one item answers 404 instead of 204).
- Out: the optional `$at` argument of the repositories' `delete` (their tests call it without it), the endpoints, their responses, `docs/api.md`, the client (it keeps its three delete paths).

## Scope
In: `src/TrashService.php`, `src/BulkController.php`, `src/NoteController.php`, `src/FolderController.php`, `src/App.php` (wiring), tests, docs.
Out: any API or client change, the repositories, `FolderGraph`, `BulkSelection`, `Trash`, create paths, restore and empty.

## Edge cases and decisions
- The check order of the security rules must hold: 401, 403, 405, validation, then 404; another user's item is 404 exactly like a missing one.
- A request that fails with 404 bins nothing (all or nothing) and leaves no partial state.
- Notes inside a selected folder are not counted as selected (they go with the folder), as today.
- `QueryCountApiTest` pins the number of statements of a bulk delete: it must not increase (it may decrease; if a pinned count drops, update the pinned number in that test and say so in the report).
- No ADR (ADR 0004 and 0010 already describe the layering and the soft delete). The glossary sentence for `Trash / TrashService` and `docs/project-overview.md` mention the new responsibility.

## Rollout
1. A new DB-backed test class (in-process, like `BinRepositoryTest`) for `TrashService::bin`, written first by the tester and failing because the method is missing; then `bin()`.
2. The three controllers switch to it. The existing delete tests are the acceptance suite and stay unedited: `SoftDeleteApiTest`, `BulkDeleteApiTest`, `DeepDeleteApiTest`, `SiblingsSurviveDeleteApiTest`, `BinLargeSubtreeApiTest`, `BinLockApiTest`, `QueryCountApiTest`, `NoteApiTest`, `FolderApiTest`.

## Acceptance criteria
- New tests for `TrashService::bin`: a note; several notes; a folder with subfolders and notes (everything binned with one identical timestamp, counts are the top-level selected items); a folder and a note inside it selected together (the note is not counted); a note and a folder together; an item already in the bin keeps its own time (and is NotFound when requested); a missing, a foreign (other owner) and a malformed-but-valid-uuid unknown id give `NotFound` and bin nothing, including when mixed with valid items (atomic); an empty selection returns zeros and changes nothing; the per-user lock is taken (use the same technique as `BinLockApiTest` / `UserRepositoryLockedTest`).
- A new API test for the single endpoints: repeat delete of a binned note and of a binned folder answers 404; a foreign item answers 404; the check order is unchanged (401 without login, 403 without CSRF, 405 for a wrong method).
- The whole API and UI suites pass (`composer check`), with the existing delete tests unedited (except a lowered pinned query count, if any, reported).
- `NoteController` and `FolderController` no longer call `notes->delete` / `folders->delete`; `BulkController` no longer builds the graph, resolves or takes the timestamp (grep).

## Pointers
- Current code: `src/BulkController.php`, `src/NoteController.php`, `src/FolderController.php`, `src/TrashService.php`, `src/FolderRepository.php` (`delete`), `src/NoteRepository.php` (`delete`), `src/BulkSelection.php`, `src/App.php` (`registerApi`).
- Tests: `tests/BinLockApiTest.php`, `tests/BinRepositoryTest.php`, `tests/QueryCountApiTest.php`, `tests/NoteCreateLockApiTest.php`.
- Docs: `GLOSSARY.md` (Trash / TrashService), `docs/project-overview.md` (tree rules bullet).

## Open questions
None.
