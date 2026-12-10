// The local copy of the folders and notes, with the rules that keep it in step with the server: the folder order, which
// drops are allowed and what a delete takes with it. Pure: no DOM, storage or events, so it runs under node.
// Every operation returns whether it changed something and then calls `onChange()` once, synchronously.
import { ancestorsOf, descendantFolderIds } from './tree-graph.js';

// Same order as the server: by name, ties keep their (creation) order.
const byName = (a, b) => a.name.localeCompare(b.name, undefined, { sensitivity: 'base' });

export function createTreeModel({ onChange = () => {} } = {}) {
  let folders = [];
  let notes = [];

  const changed = (did) => {
    if (did) onChange();
    return did;
  };

  function deleteScope(items) {
    const folderIds = new Set();
    items.filter((i) => i.type === 'folder' && folders.some((f) => f.id === i.id))
      .forEach((i) => descendantFolderIds(folders, i.id).forEach((id) => folderIds.add(id)));
    const noteIds = new Set(items.filter((i) => i.type === 'note' && notes.some((n) => n.id === i.id)).map((i) => i.id));
    notes.filter((n) => folderIds.has(n.folder)).forEach((n) => noteIds.add(n.id));
    return { noteIds: [...noteIds], folderIds: [...folderIds] };
  }

  return {
    folders: () => folders,
    notes: () => notes,
    folder: (id) => folders.find((f) => f.id === id),
    note: (id) => notes.find((n) => n.id === id),
    childrenOf: (parentId) => ({
      folders: folders.filter((f) => f.parent === parentId),
      notes: notes.filter((n) => n.folder === parentId),
    }),
    ancestorsOf: (id) => ancestorsOf(folders, id),
    descendantFolderIds: (id) => descendantFolderIds(folders, id),
    notesInFolders: (folderIds) => {
      const ids = new Set(folderIds);
      return notes.filter((n) => ids.has(n.folder));
    },
    // A folder cannot go into itself or one of its own subfolders.
    canDrop: (items, targetFolderId) => targetFolderId === null
      || !items.some((i) => i.type === 'folder' && descendantFolderIds(folders, i.id).includes(targetFolderId)),
    deleteScope,

    load(tree) {
      folders = [...tree.folders];
      notes = [...tree.notes];
      return changed(true);
    },
    addFolder(folder) {
      folders.push(folder);
      folders.sort(byName);
      return changed(true);
    },
    renameFolder(id, name) {
      const folder = folders.find((f) => f.id === id);
      if (!folder || folder.name === name) return false;
      folder.name = name;
      folders.sort(byName);
      return changed(true);
    },
    addNote(note) {
      notes.push(note);
      return changed(true);
    },
    setNote(id, fields) {
      const note = notes.find((n) => n.id === id);
      if (!note || Object.entries(fields).every(([key, value]) => note[key] === value)) return false;
      Object.assign(note, fields);
      return changed(true);
    },
    moveItems(items, targetFolderId) {
      let did = false;
      items.forEach((item) => {
        if (item.type === 'folder') {
          const folder = folders.find((f) => f.id === item.id);
          if (folder && folder.parent !== targetFolderId) {
            folder.parent = targetFolderId;
            did = true;
          }
        } else {
          const note = notes.find((n) => n.id === item.id);
          if (note && note.folder !== targetFolderId) {
            note.folder = targetFolderId;
            did = true;
          }
        }
      });
      return changed(did);
    },
    removeItems(items) {
      const { noteIds, folderIds } = deleteScope(items);
      if (!noteIds.length && !folderIds.length) return false;
      const dead = new Set(noteIds);
      const deadFolders = new Set(folderIds);
      notes = notes.filter((n) => !dead.has(n.id));
      folders = folders.filter((f) => !deadFolders.has(f.id));
      return changed(true);
    },
  };
}
