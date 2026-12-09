// The tree's context menu: Rename and Delete for a single folder, Delete for any other selection.
import { el, state } from './state.js';
import { createMenu } from './menu.js';
import { isSelected, selectOnly } from './selection.js';
import { refreshControls } from './controls.js';
import { renderTree } from './tree.js';
import { renameSelected, deleteSelected } from './actions.js';

const rowFor = (item) => el.tree.querySelector(`.row[data-type="${item.type}"][data-id="${CSS.escape(item.id)}"]`);

export function initContextMenu() {
  const menu = createMenu({ id: 'ctx-menu', label: 'Actions' });
  document.body.appendChild(menu.element);

  function show(position, focusFirst, target) {
    const only = state.selection.size === 1 ? [...state.selection.values()][0] : null;
    const items = [];
    if (only && only.type === 'folder') items.push({ id: 'ctx-rename', icon: 'rename', label: 'Rename', onSelect: () => void renameSelected() });
    items.push({ id: 'ctx-delete', icon: 'delete', label: 'Delete', danger: true, onSelect: () => void deleteSelected() });
    menu.setItems(items);
    menu.open({ ...position, focusFirst, restoreFocus: () => (target ? rowFor(target) : null) });
  }

  el.tree.addEventListener('contextmenu', (event) => {
    const row = event.target.closest('.row');
    if (!row || row.classList.contains('editing')) return;
    event.preventDefault();
    const { type, id } = row.dataset;
    if (!isSelected(type, id)) {
      selectOnly(type, id);
      refreshControls();
      renderTree();
    }
    show({ x: event.clientX, y: event.clientY }, false, { type, id });
  });

  document.addEventListener('keydown', (event) => {
    const isKey = event.key === 'ContextMenu' || (event.key === 'F10' && event.shiftKey);
    if (!isKey || !state.selected || state.selection.size === 0) return;
    if (event.target.closest && event.target.closest('#title, .type-content, input, textarea')) return;
    const row = rowFor(state.selected);
    if (!row) return;
    event.preventDefault();
    const rect = row.getBoundingClientRect();
    show({ x: rect.left, y: rect.bottom }, true, state.selected);
  });
}
