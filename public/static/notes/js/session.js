// The open document's editing session: whether it differs from the saved version, its autosaved draft and the
// discard prompt.
import { el, state } from './state.js';
import { writeDraft, removeDraft } from './drafts.js';
import { updateTitle } from './note-url.js';
import { selectOnly } from './selection.js';
import { activeRecord, content } from './type-host.js';
import { on, emit } from './events.js';

let autosaveTimer = null;

export function cancelAutosave() {
  clearTimeout(autosaveTimer);
  autosaveTimer = null;
}

export function isDirty() {
  const c = state.current;
  return !!c && !!activeRecord() && (el.title.value !== c.savedTitle || content() !== c.savedBody);
}

export function flushDraft() {
  cancelAutosave();
  const c = state.current;
  if (!c) return;
  if (isDirty()) {
    writeDraft(c.id, { title: el.title.value, body: content(), base: c.loadedAt, savedAt: Date.now() });
  } else {
    removeDraft(c.id);
  }
}

export function confirmDiscardChanges() {
  const c = state.current;
  if (!c || !isDirty()) return true;
  if (!confirm(`The note "${c.savedTitle}" has unsaved changes. They will be lost, including the autosaved copy in this browser.\n\nContinue without saving?`)) {
    return false;
  }
  cancelAutosave();
  removeDraft(c.id);
  return true;
}

// The title field or the content changed.
export function onEdit() {
  updateTitle();
  // After a click on empty tree space nothing is selected; editing the open note selects it again.
  if (state.current && !state.current.binned && !state.selection.size) {
    selectOnly('note', state.current.id);
    emit('tree:render');
  }
  if (!isDirty()) flushDraft();
  emit('controls:refresh');
  clearTimeout(autosaveTimer);
  autosaveTimer = setTimeout(flushDraft, 300);
}

on('document:edited', onEdit);
