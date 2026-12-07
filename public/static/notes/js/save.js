// Saving the open document, with the conflict dialog.
import { el, state, flags } from './state.js';
import { api, setStatus } from './api.js';
import { content } from './type-host.js';
import { isDirty, flushDraft } from './session.js';
import { refreshControls } from './controls.js';
import { emit } from './events.js';

export async function save(force = false) {
  const c = state.current;
  if (!c || flags.saving || (!force && !isDirty())) return;
  flushDraft();
  const sent = { title: el.title.value, body: content() };
  flags.saving = true;
  refreshControls();
  let result;
  try {
    result = await api('PUT', `/api/notes/${c.id}/`, { ...sent, updated_at: c.loadedAt, force });
  } finally {
    flags.saving = false;
    refreshControls();
  }
  if (state.current !== c) return;

  if (result.status === 409) {
    if (confirm('This note was changed on the server (another tab or device) after you opened it.\n\nOK: overwrite the server version with yours\nCancel: keep editing without saving')) {
      await save(true);
    } else {
      setStatus('Not saved: the note changed on the server', true);
    }
    return;
  }
  if (!result.ok) {
    setStatus('Save failed', true);
    return;
  }
  const note = result.data;
  c.loadedAt = note.updated_at;
  c.savedTitle = note.title;
  c.savedBody = note.body;
  if (el.title.value === sent.title) el.title.value = note.title;
  const entry = state.notes.find((n) => n.id === note.id);
  if (entry) entry.title = note.title;
  flushDraft();
  setStatus('Saved');
  refreshControls();
  emit('tree:render');
}
