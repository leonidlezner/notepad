# Glossary

- **Selection**: the set of tree items (folders and notes) currently highlighted. Built with a plain click (one item), Cmd/Ctrl-click (toggle), Shift-click (range) and Escape (clear).
- **Anchor**: the last item clicked without Shift. It is the start of a Shift range and the target for New note and New folder.
- **Top-level items**: the selected items that are not inside another selected folder. Move and delete act on these, because a folder carries its contents.
- **Move**: changing a note's folder or a folder's parent by drag and drop. A move is not an edit: a note's `updated_at` stays the same.
- **Drop target**: a folder row, or the empty space below the tree (the top level).
