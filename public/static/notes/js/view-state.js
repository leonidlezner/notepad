import { flags, viewKey, expandedKey } from './state.js';
import { selection } from './selection.js';
import { model } from './model.js';
import { doc } from './document.js';

// The open note and selection live in sessionStorage: they survive a reload but are not shared between tabs.
// The expanded folders are a per-user preference in localStorage.
export function saveView() {
  if (!flags.viewRestored || flags.loggingOut) return;
  try {
    const snapshot = selection.snapshot();
    const view = {
      selection: snapshot.selection,
      anchor: snapshot.anchor,
      note: doc.current() ? doc.current().id : null,
    };
    if (!view.selection.length && !view.note) sessionStorage.removeItem(viewKey);
    else sessionStorage.setItem(viewKey, JSON.stringify(view));
    if (snapshot.expanded.length || localStorage.getItem(expandedKey) !== null) {
      localStorage.setItem(expandedKey, JSON.stringify(snapshot.expanded));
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
  const noteIds = new Set(model.notes().map((n) => n.id));
  const list = (value) => (Array.isArray(value) ? value : []);
  const stored = typeof view.note === 'string' && noteIds.has(view.note) ? view.note : null;
  const noteId = urlNoteId ? (noteIds.has(urlNoteId) ? urlNoteId : null) : stored;
  const item = noteId ? { type: 'note', id: noteId } : null;
  selection.restore({
    selection: item ? [item] : list(view.selection),
    anchor: item || view.anchor,
    expanded: readExpanded(),
  });
  return noteId;
}
