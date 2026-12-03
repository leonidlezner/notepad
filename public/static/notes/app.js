(() => {
  'use strict';

  const userId = document.body.dataset.userId;
  const csrfToken = document.querySelector('#logout-form [name=csrf_token]').value;
  const draftPrefix = `notebook:${userId}:draft:`;
  const viewKey = `notebook:${userId}:ui`;

  const $ = (id) => document.getElementById(id);
  const el = {
    save: $('btn-save'), download: $('btn-download'), newNote: $('btn-new-note'), newFolder: $('btn-new-folder'),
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
    selected: null, // the last-clicked item (anchor): { type: 'folder' | 'note', id }
    selection: new Map(), // key `${type}:${id}` -> { type, id }
    visible: [], // rows in render order, for Shift ranges
    drag: null, // { items } while dragging
    current: null, // { id, loadedAt, savedTitle, savedBody }
  };

  let autosaveTimer = null;
  let statusTimer = null;
  let lastDirty = false;
  let loggingOut = false;

  // ---------- API ----------

  async function api(method, url, data) {
    const options = { method, headers: { 'X-CSRF-Token': csrfToken } };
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
    el.download.disabled = !state.current;
    const only = state.selection.size === 1 ? [...state.selection.values()][0] : null;
    el.rename.disabled = !(only && only.type === 'folder');
    el.del.disabled = state.selection.size === 0;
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

  // ---------- Download ----------

  // A title that already ends in a short extension (report.txt) is used as the file name.
  const HAS_EXTENSION = /[^.]\.[A-Za-z0-9]{1,5}$/;
  const RESERVED_NAMES = /^(con|prn|aux|nul|com[1-9]|lpt[1-9])$/i;

  function fileNameFor(title) {
    let name = title
      .replace(/[\/\\:*?"<>|\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/g, '')
      .replace(/\s+/g, ' ')
      .trim()
      .replace(/^\.+|\.+$/g, '')
      .trim();
    name = name.slice(0, 100).trim().replace(/\.+$/, '');
    if (!name) name = 'Untitled';
    if (RESERVED_NAMES.test(name.split('.')[0])) name = `_${name}`;
    return HAS_EXTENSION.test(name) ? name : `${name}.md`;
  }

  function downloadNote() {
    if (!state.current) return;
    const blob = new Blob([el.body.value], { type: 'text/markdown;charset=utf-8' });
    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.download = fileNameFor(el.title.value);
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(link.href), 1000);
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
    const seen = new Set([folderId]);
    let folder = state.folders.find((f) => f.id === folderId);
    while (folder && folder.parent && !seen.has(folder.parent)) {
      seen.add(folder.parent);
      ids.push(folder.parent);
      folder = state.folders.find((f) => f.id === folder.parent);
    }
    return ids;
  }

  function descendantFolderIds(folderId) {
    const ids = [folderId];
    const seen = new Set(ids);
    for (let i = 0; i < ids.length; i++) {
      state.folders.filter((f) => f.parent === ids[i] && !seen.has(f.id)).forEach((f) => {
        seen.add(f.id);
        ids.push(f.id);
      });
    }
    return ids;
  }

  const keyOf = (type, id) => `${type}:${id}`;
  const isSelected = (type, id) => state.selection.has(keyOf(type, id));

  function selectOnly(type, id) {
    state.selection = new Map([[keyOf(type, id), { type, id }]]);
    state.selected = { type, id };
  }

  function clearSelection() {
    state.selection = new Map();
    state.selected = null;
  }

  function pruneSelection() {
    const exists = (item) => (item.type === 'folder'
      ? state.folders.some((f) => f.id === item.id)
      : state.notes.some((n) => n.id === item.id));
    for (const [key, item] of state.selection) {
      if (!exists(item)) state.selection.delete(key);
    }
    if (state.selected && !isSelected(state.selected.type, state.selected.id)) {
      state.selected = state.selection.size ? [...state.selection.values()].pop() : null;
    }
  }

  function updateSelectionClasses() {
    el.tree.querySelectorAll('.row').forEach((row) => {
      row.classList.toggle('selected', isSelected(row.dataset.type, row.dataset.id));
    });
  }

  // Selected items that are not inside another selected folder.
  function topLevelItems() {
    const folderIds = new Set([...state.selection.values()].filter((i) => i.type === 'folder').map((i) => i.id));
    const insideSelected = (folderId) => [folderId, ...ancestorsOf(folderId)].some((id) => folderIds.has(id));
    return [...state.selection.values()].filter((item) => {
      if (item.type === 'folder') {
        const folder = state.folders.find((f) => f.id === item.id);
        return !(folder && folder.parent && insideSelected(folder.parent));
      }
      const note = state.notes.find((n) => n.id === item.id);
      return !(note && note.folder && insideSelected(note.folder));
    });
  }

  function targetFolderId() {
    const sel = state.selected;
    if (!sel) return null;
    if (sel.type === 'folder') return sel.id;
    const note = state.notes.find((n) => n.id === sel.id);
    return note ? note.folder : null;
  }

  // The view (open note, selection, expanded folders) lives in sessionStorage: it survives a reload but is not shared between tabs.
  let viewRestored = false;

  function saveView() {
    if (!viewRestored || loggingOut) return;
    try {
      const view = {
        expanded: [...state.expanded],
        selection: [...state.selection.values()],
        anchor: state.selected,
        note: state.current ? state.current.id : null,
      };
      if (!view.expanded.length && !view.selection.length && !view.note) sessionStorage.removeItem(viewKey);
      else sessionStorage.setItem(viewKey, JSON.stringify(view));
    } catch (error) {
      // Storage may be full or blocked; the view just won't be restored.
    }
  }

  function readView() {
    try {
      const view = JSON.parse(sessionStorage.getItem(viewKey));
      return view && typeof view === 'object' ? view : null;
    } catch (error) {
      return null;
    }
  }

  // Applies the stored view once, after the first tree load. Returns the id of the note to reopen.
  function restoreView() {
    const view = readView();
    viewRestored = true;
    if (!view) return null;
    const folderIds = new Set(state.folders.map((f) => f.id));
    const noteIds = new Set(state.notes.map((n) => n.id));
    const exists = (item) => item && typeof item === 'object'
      && ((item.type === 'folder' && folderIds.has(item.id)) || (item.type === 'note' && noteIds.has(item.id)));
    const list = (value) => (Array.isArray(value) ? value : []);
    list(view.expanded).filter((id) => folderIds.has(id)).forEach((id) => state.expanded.add(id));
    list(view.selection).filter(exists).forEach((item) => state.selection.set(keyOf(item.type, item.id), { type: item.type, id: item.id }));
    state.selected = exists(view.anchor) && isSelected(view.anchor.type, view.anchor.id)
      ? { type: view.anchor.type, id: view.anchor.id }
      : null;
    const noteId = typeof view.note === 'string' && noteIds.has(view.note) ? view.note : null;
    const expandWithAncestors = (folderId) => {
      if (folderId) [folderId, ...ancestorsOf(folderId)].forEach((id) => state.expanded.add(id));
    };
    const folderOf = (id) => (state.notes.find((n) => n.id === id) || {}).folder;
    state.selection.forEach((item) => {
      if (item.type === 'folder') ancestorsOf(item.id).forEach((id) => state.expanded.add(id));
      else expandWithAncestors(folderOf(item.id));
    });
    if (noteId) expandWithAncestors(folderOf(noteId));
    return noteId;
  }

  function renderTree() {
    el.tree.textContent = '';
    state.visible = [];
    pruneSelection();
    saveView();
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
    row.dataset.type = type;
    row.dataset.id = id;
    row.draggable = true;
    state.visible.push({ type, id });
    if (isSelected(type, id)) row.classList.add('selected');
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
      const additive = event.ctrlKey || event.metaKey;
      if (event.shiftKey) {
        selectRange(type, id, additive);
      } else if (additive) {
        toggleSelection(type, id);
      } else if (type === 'folder' && event.detail === 2) {
        // Selecting re-renders the tree, so the browser may not fire dblclick on the new row; use the click count instead.
        toggleFolder(id);
      } else {
        onRowClick(type, id);
      }
    });
    row.addEventListener('dragstart', (event) => onDragStart(event, type, id));
    row.addEventListener('dragend', onDragEnd);
    if (type === 'folder') {
      row.addEventListener('dragover', (event) => onFolderDragOver(event, row, id));
      row.addEventListener('dragleave', () => row.classList.remove('drop-target'));
      row.addEventListener('drop', (event) => onDrop(event, id));
    }
    li.appendChild(row);
    return li;
  }

  function toggleFolder(id) {
    if (state.expanded.has(id)) state.expanded.delete(id);
    else state.expanded.add(id);
    renderTree();
  }

  function toggleSelection(type, id) {
    const key = keyOf(type, id);
    if (state.selection.has(key)) {
      state.selection.delete(key);
      state.selected = state.selection.size ? [...state.selection.values()].pop() : null;
    } else {
      state.selection.set(key, { type, id });
      state.selected = { type, id };
    }
    refreshControls();
    renderTree();
  }

  function selectRange(type, id, additive) {
    const anchor = state.selected || { type, id };
    let from = state.visible.findIndex((r) => r.type === anchor.type && r.id === anchor.id);
    let to = state.visible.findIndex((r) => r.type === type && r.id === id);
    if (from < 0) from = to;
    if (to < 0) return;
    const [start, end] = from <= to ? [from, to] : [to, from];
    const next = additive ? new Map(state.selection) : new Map();
    state.visible.slice(start, end + 1).forEach((r) => next.set(keyOf(r.type, r.id), { type: r.type, id: r.id }));
    state.selection = next;
    // The anchor stays where it was so the range can be adjusted.
    state.selected = anchor.id === id && anchor.type === type ? { type, id } : anchor;
    refreshControls();
    renderTree();
  }

  async function onRowClick(type, id) {
    const opensOtherNote = type === 'note' && !(state.current && state.current.id === id);
    if (opensOtherNote && !confirmDiscardChanges()) return;
    selectOnly(type, id);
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
    const restoreNoteId = viewRestored ? null : restoreView();
    renderTree();
    if (restoreNoteId) await openNote(restoreNoteId);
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
    selectOnly('note', note.id);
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
    selectOnly('folder', result.data.id);
    refreshControls();
    renderTree();
  }

  async function renameSelected() {
    const sel = state.selected;
    if (!sel || state.selection.size !== 1) return;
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

  function pluralize(count, word) {
    return `${count} ${word}${count === 1 ? '' : 's'}`;
  }

  async function deleteSelection() {
    const items = topLevelItems();
    const folderIds = new Set();
    items.filter((i) => i.type === 'folder').forEach((i) => descendantFolderIds(i.id).forEach((id) => folderIds.add(id)));
    const noteIds = new Set(items.filter((i) => i.type === 'note').map((i) => i.id));
    state.notes.filter((n) => folderIds.has(n.folder)).forEach((n) => noteIds.add(n.id));
    const hasDrafts = draftIds().some((id) => noteIds.has(id)) || (state.current && noteIds.has(state.current.id) && isDirty());
    const warning = hasDrafts ? '\n\nSome of these notes have unsaved changes, which will be lost.' : '';
    if (!confirm(`Delete ${pluralize(noteIds.size, 'note')} and ${pluralize(folderIds.size, 'folder')}? This includes everything inside the selected folders and cannot be undone.${warning}`)) return;
    const result = await api('POST', '/api/delete/', { items: items.map(({ type, id }) => ({ type, id })) });
    if (!result.ok) {
      setStatus('Could not delete the selected items', true);
      await loadTree();
      return;
    }
    removeNotesLocally([...noteIds]);
    state.folders = state.folders.filter((f) => !folderIds.has(f.id));
    clearSelection();
    refreshControls();
    renderTree();
  }

  async function deleteSelected() {
    if (state.selection.size > 1) {
      await deleteSelection();
      return;
    }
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
    clearSelection();
    refreshControls();
    renderTree();
  }

  // ---------- Drag and drop ----------

  function onDragStart(event, type, id) {
    if (!isSelected(type, id)) {
      selectOnly(type, id);
      updateSelectionClasses();
      refreshControls();
    } else {
      state.selected = { type, id };
    }
    const items = topLevelItems();
    state.drag = { items };
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', 'notebook-items');
    if (state.selection.size > 1) {
      const badge = document.createElement('div');
      badge.className = 'drag-badge';
      badge.textContent = `${state.selection.size} items`;
      document.body.appendChild(badge);
      event.dataTransfer.setDragImage(badge, 0, 0);
      setTimeout(() => badge.remove(), 0);
    }
  }

  function clearDropMarks() {
    el.tree.classList.remove('drop-root');
    el.tree.querySelectorAll('.drop-target').forEach((row) => row.classList.remove('drop-target'));
  }

  function onDragEnd() {
    state.drag = null;
    clearDropMarks();
  }

  function canDropInto(folderId) {
    if (!state.drag) return false;
    if (folderId === null) return true;
    return !state.drag.items.some((item) => item.type === 'folder' && descendantFolderIds(item.id).includes(folderId));
  }

  function onFolderDragOver(event, row, folderId) {
    if (!canDropInto(folderId)) return;
    event.preventDefault();
    event.stopPropagation();
    event.dataTransfer.dropEffect = 'move';
    el.tree.classList.remove('drop-root');
    row.classList.add('drop-target');
  }

  async function onDrop(event, folderId) {
    event.preventDefault();
    event.stopPropagation();
    const canDrop = canDropInto(folderId);
    const items = state.drag ? state.drag.items : [];
    onDragEnd();
    if (!canDrop || !items.length) return;
    const result = await api('POST', '/api/move/', { items: items.map(({ type, id }) => ({ type, id })), target: folderId });
    if (!result.ok) {
      setStatus('Could not move the selected items', true);
      await loadTree();
      return;
    }
    items.forEach((item) => {
      if (item.type === 'folder') {
        const folder = state.folders.find((f) => f.id === item.id);
        if (folder) folder.parent = folderId;
      } else {
        const note = state.notes.find((n) => n.id === item.id);
        if (note) note.folder = folderId;
      }
    });
    if (folderId) [folderId, ...ancestorsOf(folderId)].forEach((id) => state.expanded.add(id));
    refreshControls();
    renderTree();
  }

  el.tree.addEventListener('dragover', (event) => {
    if (event.target.closest('.row') || !canDropInto(null)) return;
    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';
    el.tree.classList.add('drop-root');
  });
  el.tree.addEventListener('dragleave', (event) => {
    if (event.target === el.tree) el.tree.classList.remove('drop-root');
  });
  el.tree.addEventListener('drop', (event) => {
    if (event.target.closest('.row')) return;
    onDrop(event, null);
  });

  function removeNotesLocally(ids) {
    const idSet = new Set(ids);
    if (state.current && idSet.has(state.current.id)) closeEditor();
    ids.forEach(removeDraft);
    state.notes = state.notes.filter((n) => !idSet.has(n.id));
  }

  // ---------- Events ----------

  el.title.addEventListener('input', onEdit);
  el.save.addEventListener('click', () => save());
  el.download.addEventListener('click', downloadNote);
  el.newNote.addEventListener('click', createNote);
  el.newFolder.addEventListener('click', createFolder);
  el.rename.addEventListener('click', renameSelected);
  el.del.addEventListener('click', deleteSelected);

  document.addEventListener('keydown', (event) => {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
      event.preventDefault();
      save();
    } else if (event.key === 'Escape') {
      const inField = event.target.closest && event.target.closest('#title, #editor-host');
      if (!inField && state.selection.size) {
        clearSelection();
        refreshControls();
        renderTree();
      }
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
    sessionStorage.removeItem(viewKey);
  });

  refreshControls();
  loadTree();
})();
