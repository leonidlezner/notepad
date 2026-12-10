// The one tree operations instance (see tree-operations.js) with its browser ports. Changes of the edit session are
// announced with the `operations:changed` event; tree.js draws the edit row and answers it.
import { el } from './state.js';
import { api, setStatus } from './api.js';
import { draftIds, removeDraft } from './drafts.js';
import { model } from './model.js';
import { selection } from './selection.js';
import { doc } from './document.js';
import { emit, emitAsync } from './events.js';
import { loadBin, binCount } from './bin.js';
import { typeInfo } from './types/index.js';
import { createTreeOperations } from './tree-operations.js';

const rowFor = (type, id) => el.tree.querySelector(`.row[data-type="${type}"][data-id="${CSS.escape(id)}"]`);

const ui = {
  focusTitle() {
    el.title.focus();
    el.title.select();
  },
  focusTitleIfOutsideEditor() {
    if (!el.editor.contains(document.activeElement)) ui.focusTitle();
  },
  revealRow(type, id) {
    const row = rowFor(type, id);
    if (row) row.scrollIntoView({ block: 'nearest' });
  },
  focusRow(type, id) {
    const row = rowFor(type, id);
    if (row) row.focus();
  },
};

const instance = createTreeOperations({
  api,
  confirm: (message) => window.confirm(message),
  status: setStatus,
  reload: () => emitAsync('tree:reload'),
  model,
  selection,
  doc,
  drafts: { ids: draftIds, remove: removeDraft },
  bin: { reload: loadBin, count: binCount },
  label: (type) => typeInfo(type).label,
  ui,
  onChange: (change) => emit('operations:changed', change),
});

// What the old flows ended with: a redraw once the request is done.
const thenRedraw = (call) => async (...args) => {
  const result = await call(...args);
  emit('tree:render');
  return result;
};

export const ops = {
  ...instance,
  commit: thenRedraw(instance.commit),
  restore: thenRedraw(instance.restore),
  emptyBin: thenRedraw(instance.emptyBin),
};
