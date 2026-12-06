// Opening and closing documents: loading a note (or a binned one, read-only) into the type module that owns its
// content, with the draft prompt, the URL and last-request-wins handling.
import { el, state, flags } from './state.js';
import { api, setStatus } from './api.js';
import { readDraft, removeDraft } from './drafts.js';
import { closeOverlay } from './sidebar.js';
import { syncUrl, updateTitle } from './note-url.js';
import { selectOnly, clearSelection } from './selection.js';
import { typeInfo } from './types/index.js';
import { prepareType, switchTo, activeRecord, setContentReadOnly } from './type-host.js';
import { cancelAutosave, flushDraft, isDirty } from './session.js';
import { refreshControls } from './controls.js';
import { emit, emitAsync } from './events.js';

let openRequest = 0;

function showEditor(visible) {
  el.editor.hidden = !visible;
  el.empty.hidden = visible;
  el.toolbarType.hidden = !visible;
}

function setReadOnly(value) {
  el.title.readOnly = value;
  setContentReadOnly(value);
  el.binBanner.hidden = !value;
}

// Every open request takes a number; an answer that arrives after a newer request (or a close) started is dropped.
export function cancelPendingOpen() {
  openRequest++;
}

export function closeEditor() {
  cancelPendingOpen();
  cancelAutosave();
  state.current = null;
  setReadOnly(false);
  flags.lastDirty = false;
  showEditor(false);
  updateTitle();
  syncUrl('replace');
  refreshControls();
}

// `record` comes from prepareType(). Returns false, leaving everything as it was, when the module cannot load the
// body (a module's load() must throw before it changes anything). The saved body is taken in the module's canonical
// form, so a module that rewrites its content on load does not show the document as changed.
function loadIntoEditor(record, note, fields) {
  const previous = activeRecord();
  switchTo(record);
  try {
    record.module.load(note.body);
  } catch {
    switchTo(previous);
    setStatus(`Could not open this ${typeInfo(note.type).label}`, true);
    return false;
  }
  state.current = { id: note.id, type: note.type, loadedAt: fields.loadedAt, savedTitle: note.title, savedBody: note.body, binned: !!note.deleted_at };
  state.current.savedBody = record.module.getValue();
  if (fields.body !== note.body) {
    try {
      record.module.load(fields.body);
    } catch {
      removeDraft(note.id);
      fields = { title: note.title, body: note.body, loadedAt: note.updated_at };
      state.current.loadedAt = fields.loadedAt;
      setStatus('Could not restore the unsaved draft', true);
    }
  }
  setReadOnly(!!note.deleted_at);
  el.title.value = fields.title;
  flags.lastDirty = isDirty();
  showEditor(true);
  record.module.resize();
  updateTitle();
  return true;
}

// Shows a note from the bin, read-only. The bin read route answers 404 for live, missing and foreign notes alike.
export async function openBinnedNote(id, nav = 'push') {
  closeOverlay();
  return loadBinnedNote(id, nav, ++openRequest);
}

async function loadBinnedNote(id, nav, request) {
  if (state.current && state.current.id === id && state.current.binned) return true;
  const result = await api('GET', `/api/bin/notes/${id}/`);
  if (request !== openRequest) return false;
  if (!result.ok) return false;
  const note = result.data;
  const record = await prepareType(note.type);
  if (request !== openRequest) return false;
  if (!record) return false;
  flushDraft();
  if (!loadIntoEditor(record, note, { title: note.title, body: note.body, loadedAt: note.updated_at })) return false;
  clearSelection();
  syncUrl(nav);
  refreshControls();
  emit('tree:render');
  emit('bin:render');
  return true;
}

// The unsaved draft of a note, when it is newer and different and the user wants it back; otherwise the saved version.
function fieldsWithDraft(note) {
  const saved = { title: note.title, body: note.body, loadedAt: note.updated_at };
  const draft = readDraft(note.id);
  if (!draft) return saved;
  const differs = draft.title !== note.title || draft.body !== note.body;
  const newer = draft.base === note.updated_at || draft.savedAt > Date.parse(note.updated_at);
  if (differs && newer) {
    const when = new Date(draft.savedAt).toLocaleString();
    if (confirm(`A newer unsaved version of this note was found in this browser (edited ${when}).\n\nOK: restore it\nCancel: use the saved version`)) {
      return { title: draft.title, body: draft.body, loadedAt: draft.base };
    }
  }
  removeDraft(note.id);
  return saved;
}

export async function openNote(id, nav = 'push') {
  closeOverlay();
  const request = ++openRequest;
  if (state.current && state.current.id === id && !state.current.binned) return true;
  const result = await api('GET', `/api/notes/${id}/`);
  if (request !== openRequest) return false;
  if (!result.ok) {
    flushDraft();
    if (result.status === 404 && await loadBinnedNote(id, nav, request)) return true;
    if (request !== openRequest) return false;
    setStatus(result.status === 404 ? 'Note not found' : 'Could not open the note', true);
    syncUrl('replace');
    await emitAsync('tree:reload');
    return false;
  }
  const note = result.data;
  const record = await prepareType(note.type);
  if (request !== openRequest) return false;
  if (!record) {
    syncUrl('replace');
    return false;
  }
  if (!loadIntoEditor(record, note, fieldsWithDraft(note))) {
    syncUrl('replace');
    return false;
  }
  if (nav === 'none' || (nav === 'replace' && !state.selection.size)) selectOnly('note', id);
  syncUrl(nav);
  refreshControls();
  emit('tree:render');
  emit('bin:render');
  return true;
}
