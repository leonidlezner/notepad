> Historical: the original requirements of the first version. The app has changed since (for example, items can now be moved). The current state is in `project-overview.md`.

# Notebook MVP requirements

A notebook app with a VS Code-style UI.

## Accounts
- Login with username and password. Accounts are created by an admin. There is no signup page.
- Everything requires login. Each user sees only their own notes and folders.

## Data
- `Folder`: UUID, name, optional parent folder (nested), owner.
- `Note`: UUID, title, body, optional folder (top level allowed), owner, `updated_at` (used for conflict checks).
- Duplicate titles are allowed. The tree sorts by title, then creation time.
- URLs and the API identify notes by UUID, never by title.

## UI
- Left: tree of folders and notes. Right: a single editor.
- The editor has a single-line title field above a Markdown body, with a live preview.
- The top-left toolbar has Save and New (note and folder).
- Clicking a note in the tree opens it. One note is open at a time, with no tabs.
- New creates an "Untitled" note on the server straight away, in the selected folder. With a note selected it goes in that note's folder, and with nothing selected it goes at the root.
- Folders can be renamed in the tree.
- Notes and folders can be deleted. Deleting a folder also deletes its contents, after a confirmation that states how many items go.
- There is no moving of notes or folders. An item's location is fixed at creation.
- Ctrl/Cmd+S triggers Save.
- The Markdown preview must sanitize raw HTML.

## Saving
- Save is manual and writes the title and body together.
- If the server copy changed since the note was loaded, the save is rejected and the user is warned.
- Autosave goes to browser storage, with draft keys that include the user ID.
- When a note is opened and a newer browser draft exists, ask the user whether to use it.
- Dirty notes show a dot in the tree. Closing the tab shows a "leave page?" warning.
- Opening another note or creating a new note while the current one has unsaved changes is treated like closing the tab. The user must confirm, and the autosaved browser copy is deleted. Cancelling keeps the current note, its changes and its draft.
- Logout deletes that user's drafts, and warns first if unsaved drafts exist.

## Tech
- Server-rendered pages, vanilla JS and JSON endpoints, with no build step.
- Runs locally only. Deployment and production settings are out of scope.
