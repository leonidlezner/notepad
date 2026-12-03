import { state, flags, viewKey } from './state.js';
import { ancestorsOf } from './graph.js';
import { keyOf, isSelected } from './selection.js';

// The view (open note, selection, expanded folders) lives in sessionStorage: it survives a reload but is not shared between tabs.
export function saveView() {
  if (!flags.viewRestored || flags.loggingOut) return;
  try {
    const view = {
      expanded: [...state.expanded],
      selection: [...state.selection.values()],
      anchor: state.selected,
      note: state.current ? state.current.id : null,
    };
    if (!view.expanded.length && !view.selection.length && !view.note) sessionStorage.removeItem(viewKey);
    else sessionStorage.setItem(viewKey, JSON.stringify(view));
  } catch (error) {
    // Storage may be full or blocked; the view just won't be restored.
  }
}

function readView() {
  try {
    const view = JSON.parse(sessionStorage.getItem(viewKey));
    return view && typeof view === 'object' ? view : null;
  } catch (error) {
    return null;
  }
}

export function clearView() {
  try {
    sessionStorage.removeItem(viewKey);
  } catch {
    // Storage may be blocked; there is nothing to clear then.
  }
}

// Applies the stored view once, after the first tree load. Returns the id of the note to reopen.
export function restoreView() {
  const view = readView();
  flags.viewRestored = true;
  if (!view) return null;
  const folderIds = new Set(state.folders.map((f) => f.id));
  const noteIds = new Set(state.notes.map((n) => n.id));
  const exists = (item) => item && typeof item === 'object'
    && ((item.type === 'folder' && folderIds.has(item.id)) || (item.type === 'note' && noteIds.has(item.id)));
  const list = (value) => (Array.isArray(value) ? value : []);
  list(view.expanded).filter((id) => folderIds.has(id)).forEach((id) => state.expanded.add(id));
  list(view.selection).filter(exists).forEach((item) => state.selection.set(keyOf(item.type, item.id), { type: item.type, id: item.id }));
  state.selected = exists(view.anchor) && isSelected(view.anchor.type, view.anchor.id)
    ? { type: view.anchor.type, id: view.anchor.id }
    : null;
  const noteId = typeof view.note === 'string' && noteIds.has(view.note) ? view.note : null;
  const expandWithAncestors = (folderId) => {
    if (folderId) [folderId, ...ancestorsOf(folderId)].forEach((id) => state.expanded.add(id));
  };
  const folderOf = (id) => (state.notes.find((n) => n.id === id) || {}).folder;
  state.selection.forEach((item) => {
    if (item.type === 'folder') ancestorsOf(item.id).forEach((id) => state.expanded.add(id));
    else expandWithAncestors(folderOf(item.id));
  });
  if (noteId) expandWithAncestors(folderOf(noteId));
  return noteId;
}
