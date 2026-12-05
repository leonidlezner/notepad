import { state, flags, viewKey, expandedKey } from './state.js';
import { ancestorsOf } from './graph.js';
import { keyOf, isSelected } from './selection.js';

// The open note and selection live in sessionStorage: they survive a reload but are not shared between tabs.
// The expanded folders are a per-user preference in localStorage.
export function saveView() {
  if (!flags.viewRestored || flags.loggingOut) return;
  try {
    const view = {
      selection: [...state.selection.values()],
      anchor: state.selected,
      note: state.current ? state.current.id : null,
    };
    if (!view.selection.length && !view.note) sessionStorage.removeItem(viewKey);
    else sessionStorage.setItem(viewKey, JSON.stringify(view));
    if (state.expanded.size || localStorage.getItem(expandedKey) !== null) {
      localStorage.setItem(expandedKey, JSON.stringify([...state.expanded]));
    }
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

function readExpanded() {
  try {
    const ids = JSON.parse(localStorage.getItem(expandedKey));
    return Array.isArray(ids) ? ids : [];
  } catch (error) {
    return [];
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
export function restoreView(urlNoteId = null) {
  const view = readView() || {};
  flags.viewRestored = true;
  const folderIds = new Set(state.folders.map((f) => f.id));
  readExpanded().filter((id) => folderIds.has(id)).forEach((id) => state.expanded.add(id));
  const noteIds = new Set(state.notes.map((n) => n.id));
  const exists = (item) => item && typeof item === 'object'
    && ((item.type === 'folder' && folderIds.has(item.id)) || (item.type === 'note' && noteIds.has(item.id)));
  const list = (value) => (Array.isArray(value) ? value : []);
  list(view.selection).filter(exists).forEach((item) => state.selection.set(keyOf(item.type, item.id), { type: item.type, id: item.id }));
  state.selected = exists(view.anchor) && isSelected(view.anchor.type, view.anchor.id)
    ? { type: view.anchor.type, id: view.anchor.id }
    : null;
  const stored = typeof view.note === 'string' && noteIds.has(view.note) ? view.note : null;
  const noteId = urlNoteId ? (noteIds.has(urlNoteId) ? urlNoteId : null) : stored;
  if (noteId) {
    state.selection.clear();
    state.selection.set(keyOf('note', noteId), { type: 'note', id: noteId });
    state.selected = { type: 'note', id: noteId };
  }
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
