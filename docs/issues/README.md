# Issue briefs

Change and bug briefs written by the `issue-manager` agent: summary, current and desired behavior, scope, edge cases and acceptance criteria. New briefs are written here. When the change is done and merged, the brief moves to `done/`.

Open:
- `deselect-by-clicking-empty-tree-space.md`: a click on empty tree space clears the selection.

Done (all in `done/`):
- `empty-note-leaves-preview-mode.md`: opening an empty note in Preview only switches to Split (or the editor in the compact layout).
- `folder-toggle-chevron-only.md`: folders expand only via the chevron or a double-click.
- `folder-dblclick-not-toggling.md`: double-click fix for Firefox (click count instead of `dblclick`).
- `restore-view-on-reload.md`: restore open note, selection and expanded folders after a reload.
- `stale-dirty-dot-after-revert.md`: clear the dirty dot and draft when a note is reverted to its saved text.
- `download-keep-file-extension.md`: don't append `.md` when the title already has an extension.
- `view-modes.md`: editor only, split and preview only.
- `download-disabled-for-folder-selection.md`: Download is enabled only for the open note when it is the only selection.
- `mobile-collapsible-sidebar.md`: collapsible sidebar and the compact layout below 768px (ADR 0008).
- `mobile-preview-mode.md`: editor and preview, no split, in the compact layout.
- `note-url-and-page-title.md`: `/notes/<id>/` URLs, history handling and the page title (ADR 0009).
- `select-open-note-on-reload.md`: the open note is the only selection after a reload.
- `trash-bin.md`: soft delete, the bin, restore and read-only binned notes (ADR 0010); Empty bin was added afterwards.
- `preview-code-syntax-highlighting.md`: highlighted fenced code in the preview (ADR 0011).
- `document-types-and-excalidraw.md`: document types with one frontend module each (ADR 0012) and Excalidraw drawings as the second type (ADR 0013).

The first five briefs were written for the Django version, so their file paths are outdated; see the status line in each file.
