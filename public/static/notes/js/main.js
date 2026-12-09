import { el, state, flags } from './state.js';
import { api, setStatus } from './api.js';
import { draftIds, liveDraftIds, removeDraft, removeOrphanDrafts } from './drafts.js';
import { clearSelection } from './selection.js';
import { onEdit, flushDraft, cancelAutosave, confirmDiscardChanges } from './session.js';
import { refreshControls } from './controls.js';
import { save } from './save.js';
import { openNote, closeEditor, cancelPendingOpen } from './documents.js';
import { on } from './events.js';
import { downloadNote } from './download.js';
import { renderTree } from './tree.js';
import { noteIdFromPath, arrivedAt, undoMove } from './note-url.js';
import { restoreView, clearView } from './view-state.js';
import { initCreateMenu } from './toolbar.js';
import { initContextMenu } from './context-menu.js';
import { initBin, loadBin } from './bin.js';
import { initDividers } from './dividers.js';
import { initSidebar, isOverlayOpen, closeOverlay } from './sidebar.js';
import { createDocument, createFolder, renameSelected, deleteSelected } from './actions.js';

async function loadTree() {
  const result = await api('GET', '/api/tree/');
  if (!result.ok) {
    setStatus('Could not load notes', true);
    return;
  }
  state.folders = result.data.folders;
  state.notes = result.data.notes;
  removeOrphanDrafts();
  await loadBin();
  const urlNoteId = flags.viewRestored ? null : noteIdFromPath();
  const restoreNoteId = flags.viewRestored ? null : restoreView(urlNoteId);
  renderTree();
  refreshControls();
  if (restoreNoteId) await openNote(restoreNoteId, 'replace');
  else if (urlNoteId) await openNote(urlNoteId, 'replace');
}

on('tree:reload', loadTree);

el.title.addEventListener('input', onEdit);
el.save.addEventListener('click', () => save());
el.download.addEventListener('click', downloadNote);
el.rename.addEventListener('click', renameSelected);
el.del.addEventListener('click', deleteSelected);

function deselectAll() {
  if (!state.selection.size) return;
  clearSelection();
  refreshControls();
  renderTree();
}

el.tree.addEventListener('click', (event) => {
  if (!event.target.closest('.row')) deselectAll();
});

document.addEventListener('keydown', (event) => {
  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
    event.preventDefault();
    void save();
  } else if (event.key === 'Escape' && isOverlayOpen()) {
    closeOverlay();
  } else if (event.key === 'Escape') {
    const inField = event.target.closest && event.target.closest('#title, .type-content');
    if (!inField) deselectAll();
  } else if (event.key === 'F2') {
    event.preventDefault();
    void renameSelected();
  }
});

window.addEventListener('popstate', async () => {
  cancelPendingOpen();
  const moved = arrivedAt();
  const id = noteIdFromPath();
  const currentId = state.current ? state.current.id : null;
  if (id === currentId) return;
  if (!confirmDiscardChanges()) {
    undoMove(moved);
    return;
  }
  if (!id) {
    closeEditor();
    renderTree();
    return;
  }
  await openNote(id, 'none');
});

window.addEventListener('beforeunload', (event) => {
  if (flags.loggingOut) return;
  flushDraft();
  if (liveDraftIds().length) {
    event.preventDefault();
    event.returnValue = '';
  }
});

el.logout.addEventListener('submit', (event) => {
  flushDraft();
  const ids = draftIds();
  const live = liveDraftIds();
  if (live.length && !confirm(`You have ${live.length} unsaved draft(s) in this browser. They will be deleted when you log out.\n\nLog out anyway?`)) {
    event.preventDefault();
    return;
  }
  flags.loggingOut = true;
  cancelAutosave();
  ids.forEach(removeDraft);
  clearView();
});

initCreateMenu(createDocument, createFolder);
initContextMenu();
initSidebar();
initBin();
initDividers();
refreshControls();
void loadTree();
