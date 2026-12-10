import { el, state } from './state.js';
import { api, setStatus } from './api.js';
import { draftIds, removeDraft } from './drafts.js';
import { model } from './model.js';
import { selection } from './selection.js';
import { isDirty, confirmDiscardChanges, flushDraft } from './session.js';
import { openNote, closeEditor } from './documents.js';
import { emitAsync } from './events.js';
import { loadBin } from './bin.js';
import { typeInfo } from './types/index.js';
import { startCreate, startRename } from './inline-edit.js';

export async function createDocument(type) {
  if (!confirmDiscardChanges()) return;
  const folderId = selection.targetFolder();
  const result = await api('POST', '/api/notes/', { folder: folderId, type });
  if (!result.ok) {
    flushDraft();
    setStatus('Could not create the document', true);
    return;
  }
  const note = result.data;
  model.addNote({ id: note.id, title: note.title, folder: note.folder, type: note.type });
  if (folderId) selection.reveal(folderId);
  selection.selectOnly('note', note.id);
  await openNote(note.id);
  if (!el.editor.contains(document.activeElement)) {
    el.title.focus();
    el.title.select();
  }
}

export function createFolder() {
  return startCreate(selection.targetFolder());
}

export async function renameSelected() {
  const sel = selection.only();
  if (!sel) return;
  if (sel.type === 'note') {
    el.title.focus();
    el.title.select();
    return;
  }
  await startRename(sel.id);
}

// What the editor and the drafts must forget when these notes are deleted.
function forgetNotes(ids) {
  if (state.current && ids.includes(state.current.id)) closeEditor();
  ids.forEach(removeDraft);
}

async function deleteSelection() {
  const items = selection.topLevel();
  const { noteIds, folderIds } = model.deleteScope(items);
  const hasDrafts = draftIds().some((id) => noteIds.includes(id)) || (state.current && noteIds.includes(state.current.id) && isDirty());
  const warning = hasDrafts ? '\n\nSome of these notes have unsaved changes, which will be lost.' : '';
  if (!confirm(`Move ${noteIds.length} item(s) and ${folderIds.length} folder(s) to the bin? This includes everything inside the selected folders.${warning}`)) return;
  const result = await api('POST', '/api/delete/', { items: items.map(({ type, id }) => ({ type, id })) });
  if (!result.ok) {
    setStatus('Could not delete the selected items', true);
    await emitAsync('tree:reload');
    return;
  }
  forgetNotes(noteIds);
  model.removeItems(items);
  await loadBin();
  selection.clear();
}

export async function deleteSelected() {
  if (selection.size > 1) {
    await deleteSelection();
    return;
  }
  const sel = selection.anchor();
  if (!sel) return;
  if (sel.type === 'note') {
    const note = model.note(sel.id);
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
    forgetNotes([sel.id]);
    model.removeItems([sel]);
  } else {
    const folder = model.folder(sel.id);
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
    forgetNotes(model.deleteScope([sel]).noteIds);
    model.removeItems([sel]);
  }
  await loadBin();
  selection.clear();
}
