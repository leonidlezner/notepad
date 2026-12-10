// Folder tree helpers over a plain folders array ({ id, parent }). Pure; both loops stop on a parent cycle.
export function ancestorsOf(folders, folderId) {
  const ids = [];
  const seen = new Set([folderId]);
  let folder = folders.find((f) => f.id === folderId);
  while (folder && folder.parent && !seen.has(folder.parent)) {
    seen.add(folder.parent);
    ids.push(folder.parent);
    folder = folders.find((f) => f.id === folder.parent);
  }
  return ids;
}

// The folder itself first, then its subfolders breadth first.
export function descendantFolderIds(folders, folderId) {
  const ids = [folderId];
  const seen = new Set(ids);
  for (let i = 0; i < ids.length; i++) {
    folders.filter((f) => f.parent === ids[i] && !seen.has(f.id)).forEach((f) => {
      seen.add(f.id);
      ids.push(f.id);
    });
  }
  return ids;
}
