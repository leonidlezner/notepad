// The one open document instance (see open-document.js) with its browser ports, and the subscriber that does what the
// module leaves to the page: the selection, the URL, the page title, the sidebar overlay, the tree reload and the redraws.
import { el } from './dom.js';
import { api, setStatus } from './api.js';
import { readDraft, writeDraft, removeDraft } from './drafts.js';
import { closeOverlay } from './sidebar.js';
import { syncUrl, updateTitle } from './note-url.js';
import { selection } from './selection.js';
import { model } from './model.js';
import { typeInfo } from './types/index.js';
import { prepareType, switchTo, activeRecord, content, setContentReadOnly } from './type-host.js';
import { on, emit, emitAsync } from './events.js';
import { createOpenDocument } from './open-document.js';

const binBanner = document.getElementById('bin-banner');
const emptyState = document.getElementById('empty');

const editor = {
  prepare: prepareType,
  // Switches to the type and loads the body; a type module that cannot load it leaves everything as it was.
  mount(record, body) {
    const previous = activeRecord();
    switchTo(record);
    try {
      record.module.load(body);
    } catch (error) {
      switchTo(previous);
      throw error;
    }
    return record.module.getValue();
  },
  title: () => el.title.value,
  setTitle: (value) => {
    el.title.value = value;
  },
  content,
  setReadOnly(value) {
    el.title.readOnly = value;
    setContentReadOnly(value);
    binBanner.hidden = !value;
  },
  show(visible) {
    el.editor.hidden = !visible;
    emptyState.hidden = visible;
    el.toolbarType.hidden = !visible;
    const record = activeRecord();
    if (visible && record) record.module.resize();
  },
};

function handle(change) {
  switch (change.kind) {
    case 'opened':
      updateTitle(true);
      if (change.binned) selection.clear();
      else if (change.nav === 'none' || (change.nav === 'replace' && !selection.size)) selection.selectOnly('note', change.id);
      syncUrl(change.nav, change.id);
      emit('controls:refresh');
      emit('tree:render');
      emit('bin:render');
      emit('document:changed');
      break;
    case 'closed':
      updateTitle(false);
      syncUrl('replace', null);
      emit('controls:refresh');
      emit('document:changed');
      break;
    case 'dirty':
      emit('tree:render');
      emit('controls:refresh');
      break;
    case 'saving':
      emit('controls:refresh');
      break;
    case 'saved': {
      const saved = instance.current();
      if (saved) model.setNote(saved.id, { title: saved.savedTitle });
      emit('controls:refresh');
      emit('tree:render');
      break;
    }
    case 'failed':
      if (change.during !== 'open') break;
      syncUrl('replace', (instance.current() || {}).id || null);
      break;
    default:
  }
}

const instance = createOpenDocument({
  api,
  drafts: { read: readDraft, write: writeDraft, remove: removeDraft },
  confirm: (message) => window.confirm(message),
  status: setStatus,
  label: (type) => typeInfo(type).label,
  editor,
  schedule: (fn, ms) => setTimeout(fn, ms),
  cancel: (handle_) => clearTimeout(handle_),
  now: () => Date.now(),
  onChange: handle,
});

// A failed open (not found, or a server error) reloads the tree and waits for it before it answers. A stale call, which a
// newer open replaced, reloads nothing and waits for nothing.
async function openAndReload(id, options) {
  closeOverlay();
  const result = await instance.open(id, options);
  if (!result.ok && (result.reason === 'missing' || result.reason === 'failed')) await emitAsync('tree:reload');
  return result;
}

export const doc = {
  ...instance,
  open: openAndReload,
  openBinned: (id, options) => {
    closeOverlay();
    return instance.openBinned(id, options);
  },
};

// The title field or the content of the open document changed.
on('document:edited', () => {
  if (!instance.edited().ok) return;
  updateTitle(true);
  const current = instance.current();
  if (!current.binned && !selection.size) selection.selectOnly('note', current.id);
  emit('controls:refresh');
});
