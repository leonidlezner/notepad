// The tree operations: create a document or a folder, rename a folder, delete, move, restore, empty the bin, and the
// edit session of the inline folder input. Each one calls the api, decides what a failure means, and applies the result
// to the model, the selection, the open document and the bin, in a fixed order. Pure: it imports nothing and talks to
// the world only through the ports, so it runs under node with fakes (the real model and selection can be injected).
//
// Ports: api(method, url, data) -> { status, ok, data }; confirm(message); status(message, isError); reload() (the tree
// reload, which also reloads the bin); model and selection (the tree-model.js and tree-selection.js instances);
// doc { current(), isDirty(), confirmDiscard(), flushDraft(), open(id, options), close() }; drafts { ids(), remove(id) };
// bin { reload(), count() }; label(type); ui { focusTitle(), focusTitleIfOutsideEditor(), revealRow(type, id),
// focusRow(type, id) }; onChange({ kind }).
//
// Changes: { kind: 'edit-started', mode } | { kind: 'edit-ended', by: 'commit' | 'cancel' }. The model and the selection
// announce their own changes.
//
// Failure policy, per operation (existing behavior, pinned by tests): bulk delete, move and restore show the status and
// reload the tree; a single delete shows the status after the confirm and does not reload (the count request of a folder
// does reload); renaming, creating, emptying the bin and creating a document show the status only; an item that is
// missing locally only reloads.
export function createTreeOperations({ api, confirm, status, reload, model, selection, doc, drafts, bin, label, ui, onChange }) {
  let editing = null; // { mode: 'rename', id, parent: null, value } | { mode: 'create', id: null, parent, value }

  const ok = { ok: true };
  const fail = (reason) => ({ ok: false, reason });
  const pairs = (items) => items.map(({ type, id }) => ({ type, id }));

  // The edit session ends silently when its folder is gone or the row it belongs to is not shown any more.
  function session() {
    if (!editing) return null;
    const shown = editing.mode === 'rename'
      ? !!model.folder(editing.id)
      : editing.parent === null || selection.visibleRows().some((r) => r.type === 'folder' && r.id === editing.parent && r.open);
    if (!shown) editing = null;
    return editing;
  }

  async function settle() {
    const open = session();
    if (!open) return;
    if (open.value.trim()) await commit();
    else cancel();
  }

  function cancel() {
    const open = session();
    if (!open) return fail('none');
    editing = null;
    onChange({ kind: 'edit-ended', by: 'cancel' });
    if (open.mode === 'rename') ui.focusRow('folder', open.id);
    return ok;
  }

  async function commitRename(id, name) {
    const folder = model.folder(id);
    if (!folder) return fail('none');
    if (!name) return fail('empty');
    if (name === folder.name) return fail('unchanged');
    const result = await api('PATCH', `/api/folders/${folder.id}/`, { name });
    if (result.ok) model.renameFolder(folder.id, result.data.name);
    else status('Could not rename the folder', true);
    ui.revealRow('folder', folder.id);
    return result.ok ? ok : fail('failed');
  }

  async function commitCreate(parent, name) {
    if (!name) return fail('empty');
    const result = await api('POST', '/api/folders/', { name, parent });
    if (!result.ok) {
      status('Could not create the folder', true);
      return fail('failed');
    }
    model.addFolder(result.data);
    selection.reveal(result.data.id);
    selection.selectOnly('folder', result.data.id);
    ui.revealRow('folder', result.data.id);
    return ok;
  }

  // Ends the session first, so a second commit (the blur that follows a redraw) finds nothing to do.
  async function commit() {
    const open = session();
    if (!open) return fail('none');
    editing = null;
    onChange({ kind: 'edit-ended', by: 'commit' });
    const name = open.value.trim();
    return open.mode === 'rename' ? commitRename(open.id, name) : commitCreate(open.parent, name);
  }

  async function startRename(id) {
    await settle();
    const folder = model.folder(id);
    if (!folder) {
      await reload();
      return fail('missing');
    }
    editing = { mode: 'rename', id: folder.id, parent: null, value: folder.name };
    onChange({ kind: 'edit-started', mode: 'rename' });
    return ok;
  }

  async function createFolder() {
    const parent = selection.targetFolder();
    await settle();
    if (parent) selection.reveal(parent);
    editing = { mode: 'create', id: null, parent, value: '' };
    onChange({ kind: 'edit-started', mode: 'create' });
    return ok;
  }

  async function createDocument(type) {
    if (!doc.confirmDiscard().ok) return fail('cancelled');
    const folderId = selection.targetFolder();
    const result = await api('POST', '/api/notes/', { folder: folderId, type });
    if (!result.ok) {
      doc.flushDraft();
      status('Could not create the document', true);
      return fail('failed');
    }
    const note = result.data;
    model.addNote({ id: note.id, title: note.title, folder: note.folder, type: note.type });
    if (folderId) selection.reveal(folderId);
    selection.selectOnly('note', note.id);
    await doc.open(note.id);
    ui.focusTitleIfOutsideEditor();
    return ok;
  }

  async function renameSelected() {
    const only = selection.only();
    if (!only) return fail('none');
    if (only.type === 'note') {
      ui.focusTitle();
      return ok;
    }
    await startRename(only.id);
    return ok;
  }

  // What the editor and the drafts must forget when these notes are deleted.
  function forgetNotes(noteIds) {
    const open = doc.current();
    if (open && noteIds.includes(open.id)) doc.close();
    noteIds.forEach((id) => drafts.remove(id));
  }

  async function finishDelete() {
    await bin.reload();
    selection.clear();
    return ok;
  }

  async function deleteSeveral() {
    const items = selection.topLevel();
    const { noteIds, folderIds } = model.deleteScope(items);
    const open = doc.current();
    const hasDrafts = drafts.ids().some((id) => noteIds.includes(id)) || (open && noteIds.includes(open.id) && doc.isDirty());
    const warning = hasDrafts ? '\n\nSome of these notes have unsaved changes, which will be lost.' : '';
    if (!confirm(`Move ${noteIds.length} item(s) and ${folderIds.length} folder(s) to the bin? This includes everything inside the selected folders.${warning}`)) return fail('cancelled');
    const result = await api('POST', '/api/delete/', { items: pairs(items) });
    if (!result.ok) {
      status('Could not delete the selected items', true);
      await reload();
      return fail('failed');
    }
    forgetNotes(noteIds);
    model.removeItems(items);
    return finishDelete();
  }

  async function deleteNote(item) {
    const note = model.note(item.id);
    if (!note) {
      await reload();
      return fail('missing');
    }
    if (!confirm(`Move the ${label(note.type)} "${note.title}" to the bin?`)) return fail('cancelled');
    const result = await api('DELETE', `/api/notes/${item.id}/`);
    if (!result.ok) {
      status('Could not delete the note', true);
      return fail('failed');
    }
    forgetNotes([item.id]);
    model.removeItems([item]);
    return finishDelete();
  }

  async function deleteFolder(item) {
    const folder = model.folder(item.id);
    if (!folder) {
      await reload();
      return fail('missing');
    }
    const info = await api('GET', `/api/folders/${item.id}/`);
    if (!info.ok) {
      status('Could not delete the folder', true);
      await reload();
      return fail('failed');
    }
    const { folder_count: subfolders, note_count: notes } = info.data;
    if (!confirm(`Move the folder "${folder.name}" and everything in it to the bin?\n\n${notes} item(s) and ${subfolders} subfolder(s) will be moved.`)) return fail('cancelled');
    const result = await api('DELETE', `/api/folders/${item.id}/`);
    if (!result.ok) {
      status('Could not delete the folder', true);
      return fail('failed');
    }
    forgetNotes(model.deleteScope([item]).noteIds);
    model.removeItems([item]);
    return finishDelete();
  }

  async function deleteSelected() {
    if (selection.size > 1) return deleteSeveral();
    const item = selection.anchor();
    if (!item) return fail('none');
    return item.type === 'note' ? deleteNote(item) : deleteFolder(item);
  }

  async function move(items, target) {
    if (!items.length) return fail('empty');
    if (!model.canDrop(items, target)) return fail('refused');
    const result = await api('POST', '/api/move/', { items: pairs(items), target });
    if (!result.ok) {
      status('Could not move the selected items', true);
      await reload();
      return fail('failed');
    }
    model.moveItems(items, target);
    if (target) selection.reveal(target);
    return ok;
  }

  async function restore(type, id) {
    const open = doc.current();
    const openId = open && open.binned ? open.id : null;
    const result = await api('POST', '/api/bin/restore/', { type, id });
    if (!result.ok) {
      const missing = result.status === 404;
      status(missing ? 'Item not found in the bin' : 'Could not restore', true);
      await reload();
      return fail(missing ? 'not-found' : 'failed');
    }
    await reload();
    if (openId && model.note(openId)) {
      await doc.open(openId, { nav: 'replace' });
    } else {
      const parent = type === 'note' ? (model.note(id) || {}).folder : (model.folder(id) || {}).parent;
      if (parent) selection.reveal(parent);
      selection.selectOnly(type, id);
    }
    status('Restored', false);
    return ok;
  }

  async function emptyBin() {
    const count = bin.count();
    if (!count) return fail('empty');
    if (!confirm(`Permanently delete everything in the bin (${count} item(s))? This cannot be undone.`)) return fail('cancelled');
    const result = await api('DELETE', '/api/bin/');
    if (!result.ok) {
      status('Could not empty the bin', true);
      return fail('failed');
    }
    const open = doc.current();
    if (open && open.binned) doc.close();
    await bin.reload();
    status('Bin emptied', false);
    return ok;
  }

  return {
    editing() {
      const open = session();
      return open ? { ...open } : null;
    },
    createDocument,
    createFolder,
    renameSelected,
    deleteSelected,
    startRename,
    input(value) {
      const open = session();
      if (!open) return fail('none');
      open.value = value;
      return ok;
    },
    commit,
    cancel,
    move,
    restore,
    emptyBin,
  };
}
