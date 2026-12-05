import { el, state, flags, hooks } from './state.js';
import { api, setStatus } from './api.js';
import { readDraft, writeDraft, removeDraft } from './drafts.js';
import { closeOverlay } from './sidebar.js';
import { syncUrl, updateTitle } from './note-url.js';
import { selectOnly, clearSelection } from './selection.js';
import { knownType, loadType, typeInfo } from './types/index.js';
import { buildTypeToolbar } from './toolbar.js';

let autosaveTimer = null;
let openRequest = 0;

// The host: it keeps what every document type shares (title, dirty state, drafts, save, conflicts, read-only bin
// view, URL) and delegates the content to the active type module. See types/markdown.js for the module contract.
const mounted = new Map(); // type -> { module, container, toolbar }
const mounting = new Map(); // type -> Promise of the same
let active = null;

const host = {
  onChange: () => onEdit(),
  refreshToolbar: () => active && active.toolbar.refresh(),
};

// Resolves after the next paint (or after 100 ms where the page is not being painted).
const afterFrame = () => new Promise((resolve) => {
  const timer = setTimeout(resolve, 100);
  requestAnimationFrame(() => {
    clearTimeout(timer);
    resolve();
  });
});

async function mountType(type) {
  const module = await loadType(type);
  const container = document.createElement('div');
  container.className = 'type-content';
  container.dataset.type = type;
  container.hidden = true;
  el.documentContent.appendChild(container);
  const toolbar = buildTypeToolbar(module.toolbar || []);
  const record = { type, module, container, toolbar };
  await module.mount(container, host);
  mounted.set(type, record);
  // CodeMirror estimates the height of a document it receives right after it was created (so scroll positions
  // drift while it measures); a frame between mounting and loading gives it the real metrics first.
  await afterFrame();
  return record;
}

// Mounts the type's module on first use (nothing changes on screen). Returns null, with a status message, when the
// type is unknown or its module cannot be loaded.
async function prepareType(type) {
  if (!knownType(type)) {
    setStatus('Unsupported document type', true);
    return null;
  }
  try {
    let record = mounted.get(type);
    if (!record) {
      if (!mounting.has(type)) mounting.set(type, mountType(type).finally(() => mounting.delete(type)));
      record = await mounting.get(type);
    }
    return record;
  } catch {
    setStatus('Could not load the editor for this document', true);
    return null;
  }
}

// Shows a mounted type's content area and toolbar elements (null: none).
function switchTo(record) {
  for (const other of mounted.values()) other.container.hidden = other !== record;
  el.toolbarType.replaceChildren(...(record ? record.toolbar.elements : []));
  el.download.title = record ? typeInfo(record.type).downloadTitle : 'Download';
  active = record;
  if (record) record.toolbar.refresh();
}

const content = () => (active ? active.module.getValue() : '');

export function activeDownload() {
  return active ? active.module.download() : null;
}

export function cancelAutosave() {
  clearTimeout(autosaveTimer);
  autosaveTimer = null;
}

export function isDirty() {
  const c = state.current;
  return !!c && !!active && (el.title.value !== c.savedTitle || content() !== c.savedBody);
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

export function refreshControls() {
  const dirty = isDirty();
  el.save.disabled = !dirty;
  const only = state.selection.size === 1 ? [...state.selection.values()][0] : null;
  el.download.disabled = !(only && only.type === 'note' && state.current && only.id === state.current.id);
  el.rename.disabled = !(only && only.type === 'folder');
  el.del.disabled = state.selection.size === 0;
  if (dirty !== flags.lastDirty) {
    flags.lastDirty = dirty;
    hooks.renderTree();
  }
  host.refreshToolbar();
}

export function onEdit() {
  updateTitle();
  if (!isDirty()) flushDraft();
  refreshControls();
  clearTimeout(autosaveTimer);
  autosaveTimer = setTimeout(flushDraft, 300);
}

function showEditor(visible) {
  el.editor.hidden = !visible;
  el.empty.hidden = visible;
  el.toolbarType.hidden = !visible;
}

function setReadOnly(value) {
  el.title.readOnly = value;
  if (active) active.module.setReadOnly(value);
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
  const previous = active;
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
  const record = await prepareType(note.type);
  if (request !== openRequest) return false;
  if (!record) {
    syncUrl('replace');
    return false;
  }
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
  if (!loadIntoEditor(record, note, fields)) {
    syncUrl('replace');
    return false;
  }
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
  const sent = { title: el.title.value, body: content() };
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
