import { el, state } from './state.js';
import { ancestorsOf } from './graph.js';

export const keyOf = (type, id) => `${type}:${id}`;
export const isSelected = (type, id) => state.selection.has(keyOf(type, id));

export function selectOnly(type, id) {
  state.selection = new Map([[keyOf(type, id), { type, id }]]);
  state.selected = { type, id };
}

export function clearSelection() {
  state.selection = new Map();
  state.selected = null;
}

export function pruneSelection() {
  const exists = (item) => (item.type === 'folder'
    ? state.folders.some((f) => f.id === item.id)
    : state.notes.some((n) => n.id === item.id));
  for (const [key, item] of state.selection) {
    if (!exists(item)) state.selection.delete(key);
  }
  if (state.selected && !isSelected(state.selected.type, state.selected.id)) {
    state.selected = state.selection.size ? [...state.selection.values()].pop() : null;
  }
}

export function updateSelectionClasses() {
  el.tree.querySelectorAll('.row').forEach((row) => {
    row.classList.toggle('selected', isSelected(row.dataset.type, row.dataset.id));
  });
}

// Selected items that are not inside another selected folder.
export function topLevelItems() {
  const folderIds = new Set([...state.selection.values()].filter((i) => i.type === 'folder').map((i) => i.id));
  const insideSelected = (folderId) => [folderId, ...ancestorsOf(folderId)].some((id) => folderIds.has(id));
  return [...state.selection.values()].filter((item) => {
    if (item.type === 'folder') {
      const folder = state.folders.find((f) => f.id === item.id);
      return !(folder && folder.parent && insideSelected(folder.parent));
    }
    const note = state.notes.find((n) => n.id === item.id);
    return !(note && note.folder && insideSelected(note.folder));
  });
}

export function toggleSelection(type, id) {
  const key = keyOf(type, id);
  if (state.selection.has(key)) {
    state.selection.delete(key);
    state.selected = state.selection.size ? [...state.selection.values()].pop() : null;
  } else {
    state.selection.set(key, { type, id });
    state.selected = { type, id };
  }
}

// Returns false when the target row is not visible (nothing changed).
export function selectRange(type, id, additive) {
  const anchor = state.selected || { type, id };
  let from = state.visible.findIndex((r) => r.type === anchor.type && r.id === anchor.id);
  const to = state.visible.findIndex((r) => r.type === type && r.id === id);
  if (from < 0) from = to;
  if (to < 0) return false;
  const [start, end] = from <= to ? [from, to] : [to, from];
  const next = additive ? new Map(state.selection) : new Map();
  state.visible.slice(start, end + 1).forEach((r) => next.set(keyOf(r.type, r.id), { type: r.type, id: r.id }));
  state.selection = next;
  // The anchor stays where it was so the range can be adjusted.
  state.selected = anchor.id === id && anchor.type === type ? { type, id } : anchor;
  return true;
}
