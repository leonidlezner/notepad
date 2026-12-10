import { el, flags } from './state.js';
import { draftIds } from './drafts.js';
import { selection } from './selection.js';
import { model } from './model.js';
import { doc } from './document.js';
import { refreshControls } from './controls.js';
import { on } from './events.js';
import { saveView } from './view-state.js';
import { makeIcon } from './icons.js';
import { typeInfo, knownType } from './types/index.js';
import { setStatus } from './api.js';
import { onDragStart, onDragEnd, onFolderDragOver, onDrop } from './dragdrop.js';
import { ops } from './operations.js';

// Removing the focused edit input fires a blur; the flag keeps that from committing the edit.
let rendering = false;
// Select the whole name when the edit has just started (set by the edit-started change).
let selectOnDraw = false;

export function renderTree() {
  rendering = true;
  try {
    drawTree();
  } finally {
    rendering = false;
  }
}

function makeEditRow(editing, depth, icon, folderId) {
  const li = document.createElement('li');
  const row = document.createElement('div');
  row.className = 'row editing';
  row.style.setProperty('--depth', depth);
  if (folderId) {
    row.dataset.type = 'folder';
    row.dataset.id = folderId;
    if (selection.has('folder', folderId)) row.classList.add('selected');
  }
  const spacer = document.createElement('span');
  spacer.className = 'chevron-spacer';
  spacer.setAttribute('aria-hidden', 'true');
  row.appendChild(spacer);
  row.appendChild(makeIcon(icon));
  const input = document.createElement('input');
  input.type = 'text';
  input.className = 'edit-input';
  input.maxLength = 255;
  input.setAttribute('aria-label', 'Folder name');
  if (editing.mode === 'create') input.placeholder = 'Folder name';
  input.value = editing.value;
  input.addEventListener('input', () => ops.input(input.value));
  input.addEventListener('keydown', (event) => {
    if (event.key === 'Enter') {
      event.preventDefault();
      void ops.commit();
    } else if (event.key === 'Escape') {
      event.preventDefault();
      event.stopPropagation();
      ops.cancel();
    }
  });
  input.addEventListener('blur', () => {
    if (!rendering) void ops.commit();
  });
  row.appendChild(input);
  li.appendChild(row);
  return { li, input };
}

function drawTree() {
  el.tree.textContent = '';
  saveView();
  let editInput = null;
  const editing = ops.editing();
  if (!model.folders().length && !model.notes().length && !editing) {
    const hint = document.createElement('div');
    hint.className = 'empty-tree';
    hint.textContent = 'No notes yet.';
    el.tree.appendChild(hint);
    return;
  }
  const dirtyIds = new Set(draftIds());
  const open = doc.current();
  if (open) {
    if (doc.isDirty()) dirtyIds.add(open.id);
    else dirtyIds.delete(open.id);
  }

  const folders = new Map(model.folders().map((f) => [f.id, f]));
  const notes = new Map(model.notes().map((n) => [n.id, n]));
  const list = document.createElement('ul');
  const addEditRow = (depth, icon, folderId) => {
    const made = makeEditRow(editing, depth, icon, folderId);
    list.appendChild(made.li);
    editInput = made.input;
  };
  if (editing && editing.mode === 'create' && editing.parent === null) addEditRow(0, 'folder');
  for (const row of selection.visibleRows()) {
    if (row.type === 'note') {
      const note = notes.get(row.id);
      list.appendChild(makeRow('note', note.id, note.title, row.depth, dirtyIds.has(note.id), false, note.type));
      continue;
    }
    const folder = folders.get(row.id);
    if (editing && editing.mode === 'rename' && editing.id === folder.id) {
      addEditRow(row.depth, row.open ? 'folder-open' : 'folder', folder.id);
    } else {
      list.appendChild(makeRow('folder', folder.id, folder.name, row.depth, false, row.open));
    }
    if (editing && editing.mode === 'create' && editing.parent === folder.id && row.open) addEditRow(row.depth + 1, 'folder');
  }
  el.tree.appendChild(list);
  focusEditInput(editInput, editing);
}

function focusEditInput(input, editing) {
  if (!editing || !input) {
    selectOnDraw = false;
    return;
  }
  input.focus();
  if (selectOnDraw && editing.mode === 'rename') input.select();
  else input.setSelectionRange(input.value.length, input.value.length);
  selectOnDraw = false;
  input.scrollIntoView({ block: 'nearest' });
}

function makeRow(type, id, text, depth, dirty, open, docType) {
  const li = document.createElement('li');
  const row = document.createElement('div');
  row.className = 'row';
  row.style.setProperty('--depth', depth);
  row.dataset.type = type;
  row.dataset.id = id;
  row.draggable = true;
  row.tabIndex = -1;
  if (selection.has(type, id)) row.classList.add('selected');
  if (type === 'folder') {
    const chevron = makeIcon('chevron', open ? 'expanded' : '');
    chevron.addEventListener('click', (event) => {
      event.stopPropagation();
      toggleFolder(id);
    });
    row.appendChild(chevron);
    row.appendChild(makeIcon(open ? 'folder-open' : 'folder'));
  } else {
    const spacer = document.createElement('span');
    spacer.className = 'chevron-spacer';
    spacer.setAttribute('aria-hidden', 'true');
    row.appendChild(spacer);
    row.appendChild(makeIcon(typeInfo(docType).icon));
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
    if (event.shiftKey || additive) {
      selection.click(type, id, { shift: event.shiftKey, additive });
    } else if (type === 'folder' && event.detail === 2) {
      // Selecting re-renders the tree, so the browser may not fire dblclick on the new row; use the click count instead.
      toggleFolder(id);
    } else {
      void onRowClick(type, id);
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

function rerender() {
  refreshControls();
  renderTree();
}

function toggleFolder(id) {
  selection.toggleExpanded(id);
}

async function onRowClick(type, id) {
  const entry = type === 'note' ? model.note(id) : null;
  if (entry && !knownType(entry.type)) {
    setStatus('Unsupported document type', true);
    return;
  }
  const open = doc.current();
  const opensOtherNote = type === 'note' && !(open && open.id === id);
  if (opensOtherNote && !doc.confirmDiscard().ok) return;
  selection.selectOnly(type, id);
  if (type === 'note') await doc.open(id);
}

on('tree:render', renderTree);
on('operations:changed', (change) => {
  if (change.kind === 'edit-started') selectOnDraw = true;
  // A commit keeps its input on screen until the request is done; operations.js redraws then.
  if (change.kind === 'edit-ended' && change.by === 'commit') return;
  renderTree();
});
// Before the first load is restored main.js draws the tree itself.
on('model:changed', () => {
  if (flags.viewRestored) rerender();
});
on('selection:changed', ({ quiet }) => {
  if (quiet) {
    el.tree.querySelectorAll('.row').forEach((row) => {
      row.classList.toggle('selected', selection.has(row.dataset.type, row.dataset.id));
    });
    refreshControls();
  } else {
    rerender();
  }
});
