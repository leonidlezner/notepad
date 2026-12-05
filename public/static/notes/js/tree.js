import { el, state } from './state.js';
import { draftIds } from './drafts.js';
import { isSelected, selectOnly, pruneSelection, toggleSelection, selectRange } from './selection.js';
import { isDirty, refreshControls, confirmDiscardChanges, openNote } from './editor.js';
import { saveView } from './view-state.js';
import { onDragStart, onDragEnd, onFolderDragOver, onDrop } from './dragdrop.js';

const ICON_PATHS = {
  chevron: '<path d="m9 18 6-6-6-6"/>',
  folder: '<path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"/>',
  'folder-open': '<path d="m6 14 1.5-2.9A2 2 0 0 1 9.24 10H20a2 2 0 0 1 1.94 2.5l-1.54 6a2 2 0 0 1-1.95 1.5H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h3.9a2 2 0 0 1 1.69.9l.81 1.2a2 2 0 0 0 1.67.9H18a2 2 0 0 1 2 2v2"/>',
  note: '<path d="M6 22a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h8a2.4 2.4 0 0 1 1.704.706l3.588 3.588A2.4 2.4 0 0 1 20 8v12a2 2 0 0 1-2 2z"/><path d="M14 2v5a1 1 0 0 0 1 1h5"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/>',
};

export function makeIcon(name, extraClass) {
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
      container.appendChild(makeRow('note', note.id, note.title, depth, dirtyIds.has(note.id)));
    });
  };
  addLevel(null, 0, list);
  el.tree.appendChild(list);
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
    const spacer = document.createElement('span');
    spacer.className = 'chevron-spacer';
    spacer.setAttribute('aria-hidden', 'true');
    row.appendChild(spacer);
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
      if (selectRange(type, id, additive)) rerender();
    } else if (additive) {
      toggleSelection(type, id);
      rerender();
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
  const opensOtherNote = type === 'note' && !(state.current && state.current.id === id);
  if (opensOtherNote && !confirmDiscardChanges()) return;
  selectOnly(type, id);
  rerender();
  if (type === 'note') await openNote(id);
}
