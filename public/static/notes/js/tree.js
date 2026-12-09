import { el, state } from './state.js';
import { draftIds } from './drafts.js';
import { isSelected, selectOnly, pruneSelection, toggleSelection, selectRange } from './selection.js';
import { isDirty, confirmDiscardChanges } from './session.js';
import { refreshControls } from './controls.js';
import { openNote } from './documents.js';
import { on } from './events.js';
import { saveView } from './view-state.js';
import { makeIcon } from './icons.js';
import { typeInfo, knownType } from './types/index.js';
import { setStatus } from './api.js';
import { onDragStart, onDragEnd, onFolderDragOver, onDrop } from './dragdrop.js';

export function renderTree() {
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
      container.appendChild(makeRow('note', note.id, note.title, depth, dirtyIds.has(note.id), false, note.type));
    });
  };
  addLevel(null, 0, list);
  el.tree.appendChild(list);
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
    if (event.shiftKey) {
      if (selectRange(type, id, additive)) rerender();
    } else if (additive) {
      toggleSelection(type, id);
      rerender();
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
  if (state.expanded.has(id)) state.expanded.delete(id);
  else state.expanded.add(id);
  renderTree();
}

async function onRowClick(type, id) {
  const entry = type === 'note' ? state.notes.find((n) => n.id === id) : null;
  if (entry && !knownType(entry.type)) {
    setStatus('Unsupported document type', true);
    return;
  }
  const opensOtherNote = type === 'note' && !(state.current && state.current.id === id);
  if (opensOtherNote && !confirmDiscardChanges()) return;
  selectOnly(type, id);
  rerender();
  if (type === 'note') await openNote(id);
}

on('tree:render', renderTree);
