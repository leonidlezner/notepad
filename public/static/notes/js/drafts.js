import { userId } from './identity.js';
import { setStatus } from './api.js';
import { model } from './model.js';

const draftPrefix = `notebook:${userId}:draft:`;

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

// Drafts of notes the user can still see: only these are worth a warning (the others are removed when the tree loads).
export function liveDraftIds() {
  const known = new Set(model.notes().map((n) => n.id));
  return draftIds().filter((id) => known.has(id));
}

export function removeOrphanDrafts() {
  const known = new Set(model.notes().map((n) => n.id));
  draftIds().filter((id) => !known.has(id)).forEach(removeDraft);
}
