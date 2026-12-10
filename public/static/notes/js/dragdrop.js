import { el, state } from './state.js';
import { api, setStatus } from './api.js';
import { model } from './model.js';
import { selection } from './selection.js';
import { emitAsync } from './events.js';

export function onDragStart(event, type, id) {
  selection.ensure(type, id, { quiet: true });
  const items = selection.topLevel();
  state.drag = { items };
  event.dataTransfer.effectAllowed = 'move';
  event.dataTransfer.setData('text/plain', 'notebook-items');
  if (selection.size > 1) {
    const badge = document.createElement('div');
    badge.className = 'drag-badge';
    badge.textContent = `${selection.size} items`;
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
  return !!state.drag && model.canDrop(state.drag.items, folderId);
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
  model.moveItems(items, folderId);
  if (folderId) selection.reveal(folderId);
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
