import { el, state } from './state.js';
import { api, setStatus } from './api.js';
import { draftIds, removeDraft } from './drafts.js';
import { ancestorsOf, descendantFolderIds, targetFolderId } from './graph.js';
import { selectOnly, clearSelection, topLevelItems } from './selection.js';
import { isDirty, confirmDiscardChanges, flushDraft } from './session.js';
import { refreshControls } from './controls.js';
import { openNote, closeEditor } from './documents.js';
import { emitAsync } from './events.js';
import { renderTree } from './tree.js';
import { loadBin } from './bin.js';
import { typeInfo } from './types/index.js';

export async function createDocument(type) {
  if (!confirmDiscardChanges()) return;
  const folderId = targetFolderId();
  const result = await api('POST', '/api/notes/', { folder: folderId, type });
  if (!result.ok) {
    flushDraft();
    setStatus('Could not create the document', true);
    return;
  }
  const note = result.data;
  state.notes.push({ id: note.id, title: note.title, folder: note.folder, type: note.type });
  if (folderId) [folderId, ...ancestorsOf(folderId)].forEach((id) => state.expanded.add(id));
  selectOnly('note', note.id);
  await openNote(note.id);
  if (!el.editor.contains(document.activeElement)) {
    el.title.focus();
    el.title.select();
  }
}

export async function createFolder() {
  const name = (prompt('Folder name:') || '').trim();
  if (!name) return;
  const parent = targetFolderId();
  const result = await api('POST', '/api/folders/', { name, parent });
  if (!result.ok) {
    setStatus('Could not create the folder', true);
    return;
  }
  state.folders.push(result.data);
  if (parent) [parent, ...ancestorsOf(parent)].forEach((id) => state.expanded.add(id));
  state.expanded.add(result.data.id);
  selectOnly('folder', result.data.id);
  refreshControls();
  renderTree();
}

export async function renameSelected() {
  const sel = state.selected;
  if (!sel || state.selection.size !== 1) return;
  if (sel.type === 'note') {
    el.title.focus();
    el.title.select();
    return;
  }
  const folder = state.folders.find((f) => f.id === sel.id);
  if (!folder) {
    await emitAsync('tree:reload');
    return;
  }
  const name = (prompt('Folder name:', folder.name) || '').trim();
  if (!name || name === folder.name) return;
  const result = await api('PATCH', `/api/folders/${folder.id}/`, { name });
  if (!result.ok) {
    setStatus('Could not rename the folder', true);
    return;
  }
  folder.name = result.data.name;
  renderTree();
}

function removeNotesLocally(ids) {
  const idSet = new Set(ids);
  if (state.current && idSet.has(state.current.id)) closeEditor();
  ids.forEach(removeDraft);
  state.notes = state.notes.filter((n) => !idSet.has(n.id));
}

async function deleteSelection() {
  const items = topLevelItems();
  const folderIds = new Set();
  items.filter((i) => i.type === 'folder').forEach((i) => descendantFolderIds(i.id).forEach((id) => folderIds.add(id)));
  const noteIds = new Set(items.filter((i) => i.type === 'note').map((i) => i.id));
  state.notes.filter((n) => folderIds.has(n.folder)).forEach((n) => noteIds.add(n.id));
  const hasDrafts = draftIds().some((id) => noteIds.has(id)) || (state.current && noteIds.has(state.current.id) && isDirty());
  const warning = hasDrafts ? '\n\nSome of these notes have unsaved changes, which will be lost.' : '';
  if (!confirm(`Move ${noteIds.size} item(s) and ${folderIds.size} folder(s) to the bin? This includes everything inside the selected folders.${warning}`)) return;
  const result = await api('POST', '/api/delete/', { items: items.map(({ type, id }) => ({ type, id })) });
  if (!result.ok) {
    setStatus('Could not delete the selected items', true);
    await emitAsync('tree:reload');
    return;
  }
  removeNotesLocally([...noteIds]);
  state.folders = state.folders.filter((f) => !folderIds.has(f.id));
  await loadBin();
  clearSelection();
  refreshControls();
  renderTree();
}

export async function deleteSelected() {
  if (state.selection.size > 1) {
    await deleteSelection();
    return;
  }
  const sel = state.selected;
  if (!sel) return;
  if (sel.type === 'note') {
    const note = state.notes.find((n) => n.id === sel.id);
    if (!note) {
      await emitAsync('tree:reload');
      return;
    }
    if (!confirm(`Move the ${typeInfo(note.type).label} "${note.title}" to the bin?`)) return;
    const result = await api('DELETE', `/api/notes/${sel.id}/`);
    if (!result.ok) {
      setStatus('Could not delete the note', true);
      return;
    }
    removeNotesLocally([sel.id]);
  } else {
    const folder = state.folders.find((f) => f.id === sel.id);
    if (!folder) {
      await emitAsync('tree:reload');
      return;
    }
    const info = await api('GET', `/api/folders/${sel.id}/`);
    if (!info.ok) {
      setStatus('Could not delete the folder', true);
      await emitAsync('tree:reload');
      return;
    }
    const { folder_count: subfolders, note_count: notes } = info.data;
    if (!confirm(`Move the folder "${folder.name}" and everything in it to the bin?\n\n${notes} item(s) and ${subfolders} subfolder(s) will be moved.`)) return;
    const result = await api('DELETE', `/api/folders/${sel.id}/`);
    if (!result.ok) {
      setStatus('Could not delete the folder', true);
      return;
    }
    const folderIds = new Set(descendantFolderIds(sel.id));
    removeNotesLocally(state.notes.filter((n) => folderIds.has(n.folder)).map((n) => n.id));
    state.folders = state.folders.filter((f) => !folderIds.has(f.id));
  }
  await loadBin();
  clearSelection();
  refreshControls();
  renderTree();
}
