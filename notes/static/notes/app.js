(() => {
  'use strict';

  const userId = document.body.dataset.userId;
  const csrfToken = document.querySelector('#logout-form [name=csrfmiddlewaretoken]').value;
  const draftPrefix = `notebook:${userId}:draft:`;

  const $ = (id) => document.getElementById(id);
  const el = {
    save: $('btn-save'), newNote: $('btn-new-note'), newFolder: $('btn-new-folder'),
    rename: $('btn-rename'), del: $('btn-delete'), status: $('status'),
    tree: $('tree'), editor: $('editor'), empty: $('empty'),
    title: $('title'), preview: $('preview'),
    logout: $('logout-form'),
  };

  const cm = window.NotebookEditor.create({ parent: $('editor-host'), onChange: () => onEdit() });
  el.body = {
    get value() { return cm.getValue(); },
    set value(text) { cm.setValue(text); },
  };

  const state = {
    folders: [],
    notes: [],
    expanded: new Set(),
    selected: null, // { type: 'folder' | 'note', id }
    current: null, // { id, loadedAt, savedTitle, savedBody }
  };

  let autosaveTimer = null;
  let statusTimer = null;
  let lastDirty = false;
  let loggingOut = false;

  // ---------- API ----------

  async function api(method, url, data) {
    const options = { method, headers: { 'X-CSRFToken': csrfToken } };
    if (data !== undefined) {
      options.headers['Content-Type'] = 'application/json';
      options.body = JSON.stringify(data);
    }
    const response = await fetch(url, options);
    if (response.status === 401) {
      window.location.href = '/accounts/login/';
      throw new Error('not authenticated');
    }
    const json = response.status === 204 ? null : await response.json().catch(() => null);
    return { status: response.status, ok: response.ok, data: json };
  }

  function setStatus(message, isError = false) {
    clearTimeout(statusTimer);
    el.status.textContent = message;
    el.status.className = isError ? 'error' : '';
    if (message) statusTimer = setTimeout(() => setStatus(''), 4000);
  }

  // ---------- Drafts (browser storage) ----------

  function readDraft(noteId) {
    try {
      return JSON.parse(localStorage.getItem(draftPrefix + noteId));
    } catch {
      return null;
    }
  }

  function writeDraft(noteId, draft) {
    try {
      localStorage.setItem(draftPrefix + noteId, JSON.stringify(draft));
    } catch {
      setStatus('Could not autosave to the browser', true);
    }
  }

  function removeDraft(noteId) {
    try {
      localStorage.removeItem(draftPrefix + noteId);
    } catch { /* ignore */ }
  }

  function draftIds() {
    const ids = [];
    try {
      for (let i = 0; i < localStorage.length; i++) {
        const key = localStorage.key(i);
        if (key.startsWith(draftPrefix)) ids.push(key.slice(draftPrefix.length));
      }
    } catch { /* ignore */ }
    return ids;
  }

  function removeOrphanDrafts() {
    const known = new Set(state.notes.map((n) => n.id));
    draftIds().filter((id) => !known.has(id)).forEach(removeDraft);
  }

  // ---------- Editor state ----------

  function isDirty() {
    const c = state.current;
    return !!c && (el.title.value !== c.savedTitle || el.body.value !== c.savedBody);
  }

  function renderPreview() {
    el.preview.innerHTML = DOMPurify.sanitize(marked.parse(el.body.value));
  }

  function flushDraft() {
    clearTimeout(autosaveTimer);
    autosaveTimer = null;
    const c = state.current;
    if (!c) return;
    if (isDirty()) {
      writeDraft(c.id, { title: el.title.value, body: el.body.value, base: c.loadedAt, savedAt: Date.now() });
    } else {
      removeDraft(c.id);
    }
  }

  function confirmDiscardChanges() {
    const c = state.current;
    if (!c || !isDirty()) return true;
    if (!confirm(`The note "${c.savedTitle}" has unsaved changes. They will be lost, including the autosaved copy in this browser.\n\nContinue without saving?`)) {
      return false;
    }
    clearTimeout(autosaveTimer);
    autosaveTimer = null;
    removeDraft(c.id);
    return true;
  }

  function refreshControls() {
    const dirty = isDirty();
    el.save.disabled = !dirty;
    const sel = state.selected;
    el.rename.disabled = !(sel && sel.type === 'folder');
    el.del.disabled = !sel;
    if (dirty !== lastDirty) {
      lastDirty = dirty;
      renderTree();
    }
  }

  function onEdit() {
    renderPreview();
    if (!isDirty()) flushDraft();
    refreshControls();
    clearTimeout(autosaveTimer);
    autosaveTimer = setTimeout(flushDraft, 300);
  }

  function showEditor(visible) {
    el.editor.hidden = !visible;
    el.empty.hidden = visible;
  }

  function closeEditor() {
    clearTimeout(autosaveTimer);
    autosaveTimer = null;
    state.current = null;
    lastDirty = false;
    showEditor(false);
    refreshControls();
  }

  function loadIntoEditor(note, fields) {
    state.current = { id: note.id, loadedAt: fields.loadedAt, savedTitle: note.title, savedBody: note.body };
    el.title.value = fields.title;
    el.body.value = fields.body;
    lastDirty = isDirty();
    showEditor(true);
    renderPreview();
  }

  async function openNote(id) {
    if (state.current && state.current.id === id) return;
    const result = await api('GET', `/api/notes/${id}/`);
    if (!result.ok) {
      flushDraft();
      setStatus('Could not open the note', true);
      await loadTree();
      return;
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
    refreshControls();
    renderTree();
  }

  // ---------- Saving ----------

  async function save(force = false) {
    const c = state.current;
    if (!c || (!force && !isDirty())) return;
    flushDraft();
    const sent = { title: el.title.value, body: el.body.value };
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
    renderTree();
  }

  // ---------- Tree ----------

  function ancestorsOf(folderId) {
    const ids = [];
    let folder = state.folders.find((f) => f.id === folderId);
    while (folder && folder.parent) {
      ids.push(folder.parent);
      folder = state.folders.find((f) => f.id === folder.parent);
    }
    return ids;
  }

  function descendantFolderIds(folderId) {
    const ids = [folderId];
    for (let i = 0; i < ids.length; i++) {
      state.folders.filter((f) => f.parent === ids[i]).forEach((f) => ids.push(f.id));
    }
    return ids;
  }

  function targetFolderId() {
    const sel = state.selected;
    if (!sel) return null;
    if (sel.type === 'folder') return sel.id;
    const note = state.notes.find((n) => n.id === sel.id);
    return note ? note.folder : null;
  }

  function renderTree() {
    el.tree.textContent = '';
    if (!state.folders.length && !state.notes.length) {
      const hint = document.createElement('div');
      hint.className = 'empty-tree';
      hint.textContent = 'No notes yet.';
      el.tree.appendChild(hint);
      return;
    }
    const dirtyIds = new Set(draftIds());
    if (state.current) {
      if (isDirty()) dirtyIds.add(state.current.id);
      else dirtyIds.delete(state.current.id);
    }

    const list = document.createElement('ul');
    const addLevel = (parentId, depth, container) => {
      state.folders.filter((f) => f.parent === parentId).forEach((folder) => {
        const open = state.expanded.has(folder.id);
        container.appendChild(makeRow('folder', folder.id, folder.name, depth, false, open));
        if (open) addLevel(folder.id, depth + 1, container);
      });
      state.notes.filter((n) => n.folder === parentId).forEach((note) => {
        container.appendChild(makeRow('note', note.id, note.title, depth, dirtyIds.has(note.id)));
      });
    };
    addLevel(null, 0, list);
    el.tree.appendChild(list);
  }

  const ICON_PATHS = {
    chevron: '<path d="m9 18 6-6-6-6"/>',
    folder: '<path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"/>',
    'folder-open': '<path d="m6 14 1.5-2.9A2 2 0 0 1 9.24 10H20a2 2 0 0 1 1.94 2.5l-1.54 6a2 2 0 0 1-1.95 1.5H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h3.9a2 2 0 0 1 1.69.9l.81 1.2a2 2 0 0 0 1.67.9H18a2 2 0 0 1 2 2v2"/>',
    note: '<path d="M6 22a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h8a2.4 2.4 0 0 1 1.704.706l3.588 3.588A2.4 2.4 0 0 1 20 8v12a2 2 0 0 1-2 2z"/><path d="M14 2v5a1 1 0 0 0 1 1h5"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/>',
  };

  function makeIcon(name, extraClass) {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('width', '16');
    svg.setAttribute('height', '16');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '2');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('class', `icon icon-${name}${extraClass ? ' ' + extraClass : ''}`);
    svg.innerHTML = ICON_PATHS[name];
    return svg;
  }

  function makeRow(type, id, text, depth, dirty, open) {
    const li = document.createElement('li');
    const row = document.createElement('div');
    row.className = 'row';
    row.style.setProperty('--depth', depth);
    if (state.selected && state.selected.type === type && state.selected.id === id) row.classList.add('selected');
    if (type === 'folder') {
      const chevron = makeIcon('chevron', open ? 'expanded' : '');
      chevron.addEventListener('click', (event) => {
        event.stopPropagation();
        toggleFolder(id);
      });
      row.appendChild(chevron);
      row.appendChild(makeIcon(open ? 'folder-open' : 'folder'));
    } else {
      row.appendChild(makeIcon('note'));
    }
    const label = document.createElement('span');
    label.className = 'label';
    label.textContent = text;
    row.appendChild(label);
    if (dirty) {
      const dot = document.createElement('span');
      dot.className = 'dot';
      dot.title = 'Unsaved changes';
      dot.textContent = '•';
      row.appendChild(dot);
    }
    row.addEventListener('click', (event) => {
      // Selecting re-renders the tree, so the browser may not fire dblclick on the new row; use the click count instead.
      if (type === 'folder' && event.detail === 2) {
        toggleFolder(id);
        return;
      }
      onRowClick(type, id);
    });
    li.appendChild(row);
    return li;
  }

  function toggleFolder(id) {
    if (state.expanded.has(id)) state.expanded.delete(id);
    else state.expanded.add(id);
    renderTree();
  }

  async function onRowClick(type, id) {
    const opensOtherNote = type === 'note' && !(state.current && state.current.id === id);
    if (opensOtherNote && !confirmDiscardChanges()) return;
    state.selected = { type, id };
    refreshControls();
    renderTree();
    if (type === 'note') await openNote(id);
  }

  async function loadTree() {
    const result = await api('GET', '/api/tree/');
    if (!result.ok) {
      setStatus('Could not load notes', true);
      return;
    }
    state.folders = result.data.folders;
    state.notes = result.data.notes;
    removeOrphanDrafts();
    renderTree();
  }

  // ---------- Actions ----------

  async function createNote() {
    if (!confirmDiscardChanges()) return;
    const folderId = targetFolderId();
    const result = await api('POST', '/api/notes/', { folder: folderId });
    if (!result.ok) {
      flushDraft();
      setStatus('Could not create the note', true);
      return;
    }
    const note = result.data;
    state.notes.push({ id: note.id, title: note.title, folder: note.folder });
    if (folderId) [folderId, ...ancestorsOf(folderId)].forEach((id) => state.expanded.add(id));
    state.selected = { type: 'note', id: note.id };
    await openNote(note.id);
    el.title.focus();
    el.title.select();
  }

  async function createFolder() {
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
    state.selected = { type: 'folder', id: result.data.id };
    refreshControls();
    renderTree();
  }

  async function renameSelected() {
    const sel = state.selected;
    if (!sel) return;
    if (sel.type === 'note') {
      el.title.focus();
      el.title.select();
      return;
    }
    const folder = state.folders.find((f) => f.id === sel.id);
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

  async function deleteSelected() {
    const sel = state.selected;
    if (!sel) return;
    if (sel.type === 'note') {
      const note = state.notes.find((n) => n.id === sel.id);
      if (!confirm(`Delete the note "${note.title}"?`)) return;
      const result = await api('DELETE', `/api/notes/${sel.id}/`);
      if (!result.ok) {
        setStatus('Could not delete the note', true);
        return;
      }
      removeNotesLocally([sel.id]);
    } else {
      const folder = state.folders.find((f) => f.id === sel.id);
      const info = await api('GET', `/api/folders/${sel.id}/`);
      if (!info.ok) {
        setStatus('Could not delete the folder', true);
        await loadTree();
        return;
      }
      const { folder_count: subfolders, note_count: notes } = info.data;
      if (!confirm(`Delete the folder "${folder.name}" and everything in it?\n\n${notes} note(s) and ${subfolders} subfolder(s) will be deleted permanently.`)) return;
      const result = await api('DELETE', `/api/folders/${sel.id}/`);
      if (!result.ok) {
        setStatus('Could not delete the folder', true);
        return;
      }
      const folderIds = new Set(descendantFolderIds(sel.id));
      removeNotesLocally(state.notes.filter((n) => folderIds.has(n.folder)).map((n) => n.id));
      state.folders = state.folders.filter((f) => !folderIds.has(f.id));
    }
    state.selected = null;
    refreshControls();
    renderTree();
  }

  function removeNotesLocally(ids) {
    const idSet = new Set(ids);
    if (state.current && idSet.has(state.current.id)) closeEditor();
    ids.forEach(removeDraft);
    state.notes = state.notes.filter((n) => !idSet.has(n.id));
  }

  // ---------- Events ----------

  el.title.addEventListener('input', onEdit);
  el.save.addEventListener('click', () => save());
  el.newNote.addEventListener('click', createNote);
  el.newFolder.addEventListener('click', createFolder);
  el.rename.addEventListener('click', renameSelected);
  el.del.addEventListener('click', deleteSelected);

  document.addEventListener('keydown', (event) => {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
      event.preventDefault();
      save();
    } else if (event.key === 'F2') {
      event.preventDefault();
      renameSelected();
    }
  });

  window.addEventListener('beforeunload', (event) => {
    if (loggingOut) return;
    flushDraft();
    if (draftIds().length) {
      event.preventDefault();
      event.returnValue = '';
    }
  });

  el.logout.addEventListener('submit', (event) => {
    flushDraft();
    const ids = draftIds();
    if (ids.length && !confirm(`You have ${ids.length} unsaved draft(s) in this browser. They will be deleted when you log out.\n\nLog out anyway?`)) {
      event.preventDefault();
      return;
    }
    loggingOut = true;
    clearTimeout(autosaveTimer);
    ids.forEach(removeDraft);
  });

  refreshControls();
  loadTree();
})();
