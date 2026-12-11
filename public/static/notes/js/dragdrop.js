import { el } from './dom.js';
import { model } from './model.js';
import { selection } from './selection.js';
import { ops } from './operations.js';

// The items being dragged ({ type, id } list) while a drag runs.
let drag = null;

export function onDragStart(event, type, id) {
  selection.ensure(type, id, { quiet: true });
  const items = selection.topLevel();
  drag = { items };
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
  drag = null;
  clearDropMarks();
}

function canDropInto(folderId) {
  return !!drag && model.canDrop(drag.items, folderId);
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
  const items = drag ? drag.items : [];
  onDragEnd();
  if (!canDrop || !items.length) return;
  await ops.move(items, folderId);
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
