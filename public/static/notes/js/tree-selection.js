// The tree's selection, anchor, expanded folders and visible order, with the rules that tie them together.
// Pure: no DOM, storage or events, so it runs under node. `read()` returns the current { folders, notes }; the order of
// both lists is the render order. `onChange({ selection, expanded, quiet })` (the new selection items and expanded ids)
// is called synchronously after an intent that changed something; queries never call it.
const keyOf = (type, id) => `${type}:${id}`;

function ancestorsOf(folders, folderId) {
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

export function createTreeSelection({ read, onChange = () => {} }) {
  let selection = new Map(); // key -> { type, id }
  let anchor = null; // the last item clicked without Shift, or the last remaining item after a toggle-off
  const expanded = new Set();

  // Drops selected items that no longer exist; the anchor falls back to the last selected item.
  function reconcile() {
    const { folders, notes } = read();
    const folderIds = new Set(folders.map((f) => f.id));
    const noteIds = new Set(notes.map((n) => n.id));
    for (const [key, item] of selection) {
      if (!(item.type === 'folder' ? folderIds : noteIds).has(item.id)) selection.delete(key);
    }
    if (anchor && !selection.has(keyOf(anchor.type, anchor.id))) {
      anchor = selection.size ? [...selection.values()].pop() : null;
    }
  }

  const fingerprint = () => ({
    selection: `${[...selection.keys()].join('|')}#${anchor ? keyOf(anchor.type, anchor.id) : ''}`,
    expanded: [...expanded].sort().join('|'),
  });

  // Runs an intent; notifies once when the selection or the expanded folders differ afterwards.
  function intent(change, quiet = false) {
    const before = fingerprint();
    reconcile();
    change();
    const after = fingerprint();
    if (before.selection === after.selection && before.expanded === after.expanded) return false;
    onChange({ selection: [...selection.values()], expanded: [...expanded], quiet });
    return true;
  }

  function visibleRows() {
    reconcile();
    const { folders, notes } = read();
    const rows = [];
    const addLevel = (parentId, depth) => {
      folders.filter((f) => f.parent === parentId).forEach((folder) => {
        const open = expanded.has(folder.id);
        rows.push({ type: 'folder', id: folder.id, depth, open });
        if (open) addLevel(folder.id, depth + 1);
      });
      notes.filter((n) => n.folder === parentId).forEach((note) => {
        rows.push({ type: 'note', id: note.id, depth, open: false });
      });
    };
    addLevel(null, 0);
    return rows;
  }

  function selectOnlyNow(type, id) {
    selection = new Map([[keyOf(type, id), { type, id }]]);
    anchor = { type, id };
  }

  function toggleNow(type, id) {
    const key = keyOf(type, id);
    if (selection.has(key)) {
      selection.delete(key);
      anchor = selection.size ? [...selection.values()].pop() : null;
    } else {
      selection.set(key, { type, id });
      anchor = { type, id };
    }
  }

  function rangeNow(type, id, additive) {
    const rows = visibleRows();
    const start = anchor || { type, id };
    let from = rows.findIndex((r) => r.type === start.type && r.id === start.id);
    const to = rows.findIndex((r) => r.type === type && r.id === id);
    if (from < 0) from = to;
    if (to < 0) return;
    const [low, high] = from <= to ? [from, to] : [to, from];
    const next = additive ? new Map(selection) : new Map();
    rows.slice(low, high + 1).forEach((r) => next.set(keyOf(r.type, r.id), { type: r.type, id: r.id }));
    selection = next;
    // The anchor stays where it was so the range can be adjusted.
    anchor = start.id === id && start.type === type ? { type, id } : start;
  }

  function revealNow(folderId) {
    const { folders } = read();
    if (!folders.some((f) => f.id === folderId)) return;
    [folderId, ...ancestorsOf(folders, folderId)].forEach((id) => expanded.add(id));
  }

  return {
    get size() {
      reconcile();
      return selection.size;
    },
    items() {
      reconcile();
      return [...selection.values()];
    },
    only() {
      reconcile();
      return selection.size === 1 ? [...selection.values()][0] : null;
    },
    has(type, id) {
      reconcile();
      return selection.has(keyOf(type, id));
    },
    anchor() {
      reconcile();
      return anchor;
    },
    // Selected items that are not inside another selected folder.
    topLevel() {
      reconcile();
      const { folders, notes } = read();
      const selectedFolders = new Set([...selection.values()].filter((i) => i.type === 'folder').map((i) => i.id));
      const insideSelected = (folderId) => [folderId, ...ancestorsOf(folders, folderId)].some((id) => selectedFolders.has(id));
      return [...selection.values()].filter((item) => {
        if (item.type === 'folder') {
          const folder = folders.find((f) => f.id === item.id);
          return !(folder && folder.parent && insideSelected(folder.parent));
        }
        const note = notes.find((n) => n.id === item.id);
        return !(note && note.folder && insideSelected(note.folder));
      });
    },
    // The folder where new items go: the anchor folder, the folder of the anchor note, or null for the top level.
    targetFolder() {
      reconcile();
      if (!anchor) return null;
      if (anchor.type === 'folder') return anchor.id;
      const note = read().notes.find((n) => n.id === anchor.id);
      return note ? note.folder : null;
    },
    isExpanded(id) {
      return expanded.has(id);
    },
    visibleRows,
    snapshot() {
      reconcile();
      return { selection: [...selection.values()], anchor, expanded: [...expanded] };
    },

    selectOnly: (type, id) => intent(() => selectOnlyNow(type, id)),
    toggle: (type, id) => intent(() => toggleNow(type, id)),
    range: (type, id, additive = false) => intent(() => rangeNow(type, id, additive)),
    click(type, id, { shift = false, additive = false } = {}) {
      if (shift) return intent(() => rangeNow(type, id, additive));
      if (additive) return intent(() => toggleNow(type, id));
      return intent(() => selectOnlyNow(type, id));
    },
    // Right-click and drag start: an item outside the selection becomes the selection, one inside keeps it.
    ensure(type, id, { quiet = false } = {}) {
      return intent(() => {
        if (!selection.has(keyOf(type, id))) selectOnlyNow(type, id);
      }, quiet);
    },
    clear: () => intent(() => {
      selection = new Map();
      anchor = null;
    }),
    reveal: (folderId) => intent(() => revealNow(folderId)),
    toggleExpanded: (folderId) => intent(() => {
      if (!read().folders.some((f) => f.id === folderId)) return;
      if (expanded.has(folderId)) expanded.delete(folderId);
      else expanded.add(folderId);
    }),
    // Replaces the selection and the expanded folders; unknown ids are dropped and the ancestors of the selected items are revealed.
    restore: (stored) => intent(() => {
      const { folders, notes } = read();
      const folderIds = new Set(folders.map((f) => f.id));
      const noteIds = new Set(notes.map((n) => n.id));
      const exists = (item) => item && typeof item === 'object'
        && ((item.type === 'folder' && folderIds.has(item.id)) || (item.type === 'note' && noteIds.has(item.id)));
      const list = (value) => (Array.isArray(value) ? value : []);
      selection = new Map();
      list(stored && stored.selection).filter(exists).forEach((item) => selection.set(keyOf(item.type, item.id), { type: item.type, id: item.id }));
      const wanted = stored && stored.anchor;
      if (exists(wanted) && selection.has(keyOf(wanted.type, wanted.id))) anchor = { type: wanted.type, id: wanted.id };
      else anchor = selection.size ? [...selection.values()].pop() : null;
      expanded.clear();
      list(stored && stored.expanded).filter((id) => folderIds.has(id)).forEach((id) => expanded.add(id));
      selection.forEach((item) => {
        if (item.type === 'folder') ancestorsOf(folders, item.id).forEach((id) => expanded.add(id));
        else {
          const note = notes.find((n) => n.id === item.id);
          if (note && note.folder) [note.folder, ...ancestorsOf(folders, note.folder)].forEach((id) => expanded.add(id));
        }
      });
    }),
  };
}
