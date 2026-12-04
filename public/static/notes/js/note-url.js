// A note has its own URL, /notes/<id>/. The page title follows the open note.
import { state, el } from './state.js';

const pathPattern = /^\/notes\/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\/$/i;

export function noteIdFromPath() {
  const match = pathPattern.exec(location.pathname);
  return match ? match[1].toLowerCase() : null;
}

function pathFor(id) {
  return id ? `/notes/${id}/` : '/';
}

// mode: 'push' adds a history entry, 'replace' rewrites the current one, 'none' leaves the URL alone (popstate already moved it).
export function syncUrl(mode) {
  const path = pathFor(state.current ? state.current.id : null);
  if (mode === 'none' || location.pathname === path) return;
  history[mode === 'push' ? 'pushState' : 'replaceState'](null, '', path);
}

export function updateTitle() {
  document.title = state.current ? `${el.title.value.trim() || 'Untitled'} – Notebook` : 'Notebook';
}
