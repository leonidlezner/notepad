import { state } from './state.js';

export function ancestorsOf(folderId) {
  const ids = [];
  const seen = new Set([folderId]);
  let folder = state.folders.find((f) => f.id === folderId);
  while (folder && folder.parent && !seen.has(folder.parent)) {
    seen.add(folder.parent);
    ids.push(folder.parent);
    folder = state.folders.find((f) => f.id === folder.parent);
  }
  return ids;
}

export function descendantFolderIds(folderId) {
  const ids = [folderId];
  const seen = new Set(ids);
  for (let i = 0; i < ids.length; i++) {
    state.folders.filter((f) => f.parent === ids[i] && !seen.has(f.id)).forEach((f) => {
      seen.add(f.id);
      ids.push(f.id);
    });
  }
  return ids;
}

export function targetFolderId() {
  const sel = state.selected;
  if (!sel) return null;
  if (sel.type === 'folder') return sel.id;
  const note = state.notes.find((n) => n.id === sel.id);
  return note ? note.folder : null;
}
