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
  if (mode === 'push') history.pushState({ i: index() + 1 }, '', path);
  else history.replaceState({ i: index() }, '', path);
  known = index();
}

// Every entry this page pushes carries its position, so a popstate tells how far the user moved and a cancelled
// navigation can be undone without adding an entry.
let known = history.state?.i ?? 0;
const index = () => history.state?.i ?? 0;

// Called first thing on popstate: how many entries the user moved (negative: back).
export function arrivedAt() {
  const delta = index() - known;
  known = index();
  return delta;
}

// Goes back to where the user was before a popstate that is being refused.
export function undoMove(delta) {
  if (!delta) return;
  known -= delta;
  history.go(-delta);
}

export function updateTitle() {
  document.title = state.current ? `${el.title.value.trim() || 'Untitled'} – Notebook` : 'Notebook';
}
