import { el, flags } from './state.js';
import { api, setStatus } from './api.js';
import { draftIds, liveDraftIds, removeDraft, removeOrphanDrafts } from './drafts.js';
import { selection } from './selection.js';
import { model } from './model.js';
import { refreshControls } from './controls.js';
import { doc } from './document.js';
import { on, emit } from './events.js';
import { downloadNote } from './download.js';
import { renderTree } from './tree.js';
import { noteIdFromPath, arrivedAt, undoMove } from './note-url.js';
import { restoreView, clearView } from './view-state.js';
import { initCreateMenu } from './toolbar.js';
import { initContextMenu } from './context-menu.js';
import { initBin, loadBin } from './bin.js';
import { initDividers } from './dividers.js';
import { initSidebar, isOverlayOpen, closeOverlay } from './sidebar.js';
import { ops } from './operations.js';

async function loadTree() {
  const result = await api('GET', '/api/tree/');
  if (!result.ok) {
    setStatus('Could not load notes', true);
    return;
  }
  // The bin first: loading the model redraws the tree, which must not show a state the bin has not caught up with.
  await loadBin();
  model.load(result.data);
  removeOrphanDrafts();
  const urlNoteId = flags.viewRestored ? null : noteIdFromPath();
  const restoreNoteId = flags.viewRestored ? null : restoreView(urlNoteId);
  renderTree();
  refreshControls();
  if (restoreNoteId) await doc.open(restoreNoteId, { nav: 'replace' });
  else if (urlNoteId) await doc.open(urlNoteId, { nav: 'replace' });
}

on('tree:reload', loadTree);

el.title.addEventListener('input', () => emit('document:edited'));
el.save.addEventListener('click', () => void doc.save());
el.download.addEventListener('click', downloadNote);
el.rename.addEventListener('click', () => void ops.renameSelected());
el.del.addEventListener('click', () => void ops.deleteSelected());

function deselectAll() {
  selection.clear();
}

el.tree.addEventListener('click', (event) => {
  if (!event.target.closest('.row')) deselectAll();
});

document.addEventListener('keydown', (event) => {
  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
    event.preventDefault();
    void doc.save();
  } else if (event.key === 'Escape' && isOverlayOpen()) {
    closeOverlay();
  } else if (event.key === 'Escape') {
    const inField = event.target.closest && event.target.closest('#title, .type-content, #tree input');
    if (!inField) deselectAll();
  }
});

window.addEventListener('popstate', async () => {
  doc.cancelPending();
  const moved = arrivedAt();
  const id = noteIdFromPath();
  const currentId = doc.current() ? doc.current().id : null;
  if (id === currentId) return;
  if (!doc.confirmDiscard().ok) {
    undoMove(moved);
    return;
  }
  if (!id) {
    doc.close();
    renderTree();
    return;
  }
  await doc.open(id, { nav: 'none' });
});

window.addEventListener('beforeunload', (event) => {
  if (flags.loggingOut) return;
  doc.flushDraft();
  if (liveDraftIds().length) {
    event.preventDefault();
    event.returnValue = '';
  }
});

el.logout.addEventListener('submit', (event) => {
  doc.flushDraft();
  const ids = draftIds();
  const live = liveDraftIds();
  if (live.length && !confirm(`You have ${live.length} unsaved draft(s) in this browser. They will be deleted when you log out.\n\nLog out anyway?`)) {
    event.preventDefault();
    return;
  }
  flags.loggingOut = true;
  ids.forEach(removeDraft);
  clearView();
});

initCreateMenu(ops.createDocument, ops.createFolder);
initContextMenu();
initSidebar();
initBin({ restore: ops.restore, emptyBin: ops.emptyBin });
initDividers();
refreshControls();
void loadTree();
