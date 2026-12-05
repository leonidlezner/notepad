import { el, state, flags, hooks } from './state.js';
import { api, setStatus } from './api.js';
import { readDraft, writeDraft, removeDraft } from './drafts.js';
import { renderMarkdown } from './markdown.js';
import { viewMode } from './view-mode.js';
import { isCompact } from './layout.js';
import { closeOverlay } from './sidebar.js';
import { syncUrl, updateTitle } from './note-url.js';
import { selectOnly, clearSelection } from './selection.js';
import { initScrollSync, previewRendered, resetScroll } from './scroll-sync.js';

let autosaveTimer = null;
let openRequest = 0;

const cm = window.NotebookEditor.create({ parent: document.getElementById('editor-host'), onChange: () => onEdit() });
export const body = {
  get value() { return cm.getValue(); },
  set value(text) { cm.setValue(text); },
};

initScrollSync(cm);

export function cancelAutosave() {
  clearTimeout(autosaveTimer);
  autosaveTimer = null;
}

export function isDirty() {
  const c = state.current;
  return !!c && (el.title.value !== c.savedTitle || body.value !== c.savedBody);
}

function renderPreview() {
  el.preview.innerHTML = DOMPurify.sanitize(renderMarkdown(body.value), { FORBID_TAGS: ['style'] });
  previewRendered();
}

export function flushDraft() {
  cancelAutosave();
  const c = state.current;
  if (!c) return;
  if (isDirty()) {
    writeDraft(c.id, { title: el.title.value, body: body.value, base: c.loadedAt, savedAt: Date.now() });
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

export function refreshControls() {
  const dirty = isDirty();
  el.save.disabled = !dirty;
  el.syncScroll.disabled = !state.current || isCompact() || viewMode() !== 'split';
  for (const button of [el.viewEditor, el.viewSplit, el.viewPreview]) button.disabled = !state.current;
  const only = state.selection.size === 1 ? [...state.selection.values()][0] : null;
  el.download.disabled = !(only && only.type === 'note' && state.current && only.id === state.current.id);
  el.rename.disabled = !(only && only.type === 'folder');
  el.del.disabled = state.selection.size === 0;
  if (dirty !== flags.lastDirty) {
    flags.lastDirty = dirty;
    hooks.renderTree();
  }
}

export function onEdit() {
  renderPreview();
  updateTitle();
  if (!isDirty()) flushDraft();
  refreshControls();
  clearTimeout(autosaveTimer);
  autosaveTimer = setTimeout(flushDraft, 300);
}

function showEditor(visible) {
  el.editor.hidden = !visible;
  el.empty.hidden = visible;
}

function setReadOnly(value) {
  el.title.readOnly = value;
  cm.setReadOnly(value);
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

function loadIntoEditor(note, fields) {
  state.current = { id: note.id, loadedAt: fields.loadedAt, savedTitle: note.title, savedBody: note.body, binned: !!note.deleted_at };
  setReadOnly(!!note.deleted_at);
  el.title.value = fields.title;
  body.value = fields.body;
  flags.lastDirty = isDirty();
  showEditor(true);
  renderPreview();
  updateTitle();
  resetScroll();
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
  flushDraft();
  loadIntoEditor(note, { title: note.title, body: note.body, loadedAt: note.updated_at });
  clearSelection();
  syncUrl(nav);
  refreshControls();
  hooks.renderTree();
  hooks.renderBin();
  return true;
}

export async function openNote(id, nav = 'push') {
  closeOverlay();
  const request = ++openRequest;
  if (state.current && state.current.id === id) return true;
  const result = await api('GET', `/api/notes/${id}/`);
  if (request !== openRequest) return false;
  if (!result.ok) {
    flushDraft();
    if (result.status === 404 && await loadBinnedNote(id, nav, request)) return true;
    if (request !== openRequest) return false;
    setStatus(result.status === 404 ? 'Note not found' : 'Could not open the note', true);
    syncUrl('replace');
    await hooks.loadTree();
    return false;
  }
  const note = result.data;
  let fields = { title: note.title, body: note.body, loadedAt: note.updated_at };
  const draft = readDraft(id);
  if (draft) {
    const differs = draft.title !== note.title || draft.body !== note.body;
    const newer = draft.base === note.updated_at || draft.savedAt > Date.parse(note.updated_at);
    if (differs && newer) {
      const when = new Date(draft.savedAt).toLocaleString();
      if (confirm(`A newer unsaved version of this note was found in this browser (edited ${when}).\n\nOK: restore it\nCancel: use the saved version`)) {
        fields = { title: draft.title, body: draft.body, loadedAt: draft.base };
      } else {
        removeDraft(id);
      }
    } else {
      removeDraft(id);
    }
  }
  loadIntoEditor(note, fields);
  if (nav === 'none' || (nav === 'replace' && !state.selection.size)) selectOnly('note', id);
  syncUrl(nav);
  refreshControls();
  hooks.renderTree();
  hooks.renderBin();
  return true;
}

export async function save(force = false) {
  const c = state.current;
  if (!c || (!force && !isDirty())) return;
  flushDraft();
  const sent = { title: el.title.value, body: body.value };
  const result = await api('PUT', `/api/notes/${c.id}/`, { ...sent, updated_at: c.loadedAt, force });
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
  hooks.renderTree();
}
