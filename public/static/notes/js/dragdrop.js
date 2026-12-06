import { el, state } from './state.js';
import { api, setStatus } from './api.js';
import { ancestorsOf, descendantFolderIds } from './graph.js';
import { isSelected, selectOnly, updateSelectionClasses, topLevelItems } from './selection.js';
import { refreshControls } from './controls.js';
import { emit, emitAsync } from './events.js';

export function onDragStart(event, type, id) {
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

export function onDragEnd() {
  state.drag = null;
  clearDropMarks();
}

function canDropInto(folderId) {
  if (!state.drag) return false;
  if (folderId === null) return true;
  return !state.drag.items.some((item) => item.type === 'folder' && descendantFolderIds(item.id).includes(folderId));
}

export function onFolderDragOver(event, row, folderId) {
  if (!canDropInto(folderId)) return;
  event.preventDefault();
  event.stopPropagation();
  event.dataTransfer.dropEffect = 'move';
  el.tree.classList.remove('drop-root');
  row.classList.add('drop-target');
}

export async function onDrop(event, folderId) {
  event.preventDefault();
  event.stopPropagation();
  const canDrop = canDropInto(folderId);
  const items = state.drag ? state.drag.items : [];
  onDragEnd();
  if (!canDrop || !items.length) return;
  const result = await api('POST', '/api/move/', { items: items.map(({ type, id }) => ({ type, id })), target: folderId });
  if (!result.ok) {
    setStatus('Could not move the selected items', true);
    await emitAsync('tree:reload');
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
  emit('tree:render');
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
  void onDrop(event, null);
});
