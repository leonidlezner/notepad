# 4. API layering

Status: accepted

## Context
The first version had one large controller that mixed routing, validation, tree rules and queries. That made the rules hard to test and new areas hard to add.

## Decision
- `App` wires everything. `ApiGuard` wraps every JSON route: login and CSRF first, then the method check, then the handler; `ValidationFailed` becomes 400 and `NotFound` becomes 404.
- One controller per area (`TreeController`, `FolderController`, `NoteController`, `BulkController`), each with a `register(Router, ApiGuard)` method. `Input` validates request data and `Presenter` shapes the JSON.
- Rules about the folder tree live in pure classes with no database access: `FolderGraph` (depth, ancestors, descendants, cycle and depth checks, deletion order) and `BulkSelection` (which selected items really act). They are unit tested directly.
- Queries live in `FolderRepository` and `NoteRepository`, always scoped to the owner, with long `IN` lists split by `ChunkedIds`.
- `Database::transaction()` runs a callback in a transaction. Operations that read the tree and then write (create folder, move, delete) take a per-user lock first: `UserRepository::locked($owner, fn)` runs the work in a transaction that holds the lock. Saving a note locks the note row instead (`NoteRepository::findForUpdate`), so the `updated_at` check and the update cannot interleave. Repository writes are scoped to the owner and to live rows and report whether they changed anything. Validation of the body shape comes before the lookup of the item, so a bad body is 400 whether or not the item exists.
- Exceptions and other classes are one per file (PSR-4).

## Consequences
New API areas follow one recipe (controller, one line in `App::registerApi()`, repository methods, pure rule class). Tree rules can change without touching HTTP code. The cost is a few more small files.
