import { draftPrefix, state } from './state.js';
import { setStatus } from './api.js';

export function readDraft(noteId) {
  try {
    return JSON.parse(localStorage.getItem(draftPrefix + noteId));
  } catch {
    return null;
  }
}

export function writeDraft(noteId, draft) {
  try {
    localStorage.setItem(draftPrefix + noteId, JSON.stringify(draft));
  } catch {
    setStatus('Could not autosave to the browser', true);
  }
}

export function removeDraft(noteId) {
  try {
    localStorage.removeItem(draftPrefix + noteId);
  } catch { /* ignore */ }
}

export function draftIds() {
  const ids = [];
  try {
    for (let i = 0; i < localStorage.length; i++) {
      const key = localStorage.key(i);
      if (key.startsWith(draftPrefix)) ids.push(key.slice(draftPrefix.length));
    }
  } catch { /* ignore */ }
  return ids;
}

export function removeOrphanDrafts() {
  const known = new Set(state.notes.map((n) => n.id));
  draftIds().filter((id) => !known.has(id)).forEach(removeDraft);
}
