// The bin: the lower part of the sidebar lists the top-level deleted items. Notes open read-only; items can be restored.
import { el } from './dom.js';
import { api } from './api.js';
import { doc } from './document.js';
import { on } from './events.js';
import { makeIcon } from './icons.js';
import { typeInfo } from './types/index.js';
import { prefs, BIN_MIN_HEIGHT } from './prefs.js';
import { wireDivider } from './divider.js';

const binPanel = document.getElementById('bin');
const binToggle = document.getElementById('bin-toggle');
const binCountLabel = document.getElementById('bin-count');
const binList = document.getElementById('bin-list');
const binDivider = document.getElementById('bin-divider');
const emptyBinButton = document.getElementById('btn-empty-bin');
const restoreOpenButton = document.getElementById('btn-restore-open');

// The top-level entries of the bin, as the server lists them.
let binItems = { folders: [], notes: [] };

const MIN_HEIGHT = BIN_MIN_HEIGHT;
const KEY_STEP = 20;
const layout = { ...prefs.bin.get() };
let handlers = null;

function saveLayout() {
  prefs.bin.set({ ...layout });
}

function entries() {
  const items = [
    ...binItems.folders.map((f) => ({ type: 'folder', id: f.id, label: f.name, deletedAt: f.deleted_at })),
    ...binItems.notes.map((n) => ({ type: 'note', id: n.id, label: n.title, deletedAt: n.deleted_at, docType: n.type })),
  ];
  return items.sort((a, b) => (a.deletedAt < b.deletedAt ? 1 : a.deletedAt > b.deletedAt ? -1 : 0));
}

function applyLayout(empty) {
  binPanel.classList.toggle('collapsed', layout.collapsed);
  binPanel.classList.toggle('empty', empty);
  binToggle.setAttribute('aria-expanded', layout.collapsed ? 'false' : 'true');
  binDivider.hidden = empty || layout.collapsed;
  emptyBinButton.hidden = empty;
  binPanel.style.height = !empty && !layout.collapsed && layout.height ? `${layout.height}px` : '';
}

export function renderBin() {
  const items = entries();
  binCountLabel.textContent = String(items.length);
  binList.textContent = '';
  if (!items.length) {
    const hint = document.createElement('div');
    hint.className = 'empty-bin';
    hint.textContent = 'Bin is empty';
    binList.appendChild(hint);
  }
  for (const item of items) {
    const row = document.createElement('div');
    row.className = 'bin-row';
    row.dataset.type = item.type;
    row.dataset.id = item.id;
    if (item.type === 'note' && doc.current() && doc.current().binned && doc.current().id === item.id) row.classList.add('selected');
    row.appendChild(makeIcon(item.type === 'note' ? typeInfo(item.docType).icon : 'folder', ''));
    const label = document.createElement('span');
    label.className = 'label';
    label.textContent = item.label;
    row.appendChild(label);
    const button = document.createElement('button');
    button.className = 'btn-restore';
    button.textContent = 'Restore';
    button.setAttribute('aria-label', `Restore ${item.label}`);
    button.addEventListener('click', (event) => {
      event.stopPropagation();
      void handlers.restore(item.type, item.id);
    });
    row.appendChild(button);
    row.addEventListener('click', () => onRowClick(item));
    binList.appendChild(row);
  }
  applyLayout(!items.length);
}

export const binCount = () => binItems.folders.length + binItems.notes.length;

export async function loadBin() {
  const result = await api('GET', '/api/bin/');
  if (result.ok) binItems = result.data;
  renderBin();
}

async function onRowClick(item) {
  if (item.type !== 'note') return;
  const open = doc.current();
  if (!(open && open.id === item.id) && !doc.confirmDiscard().ok) return;
  await doc.openBinned(item.id);
}

function setHeight(height) {
  const limit = Math.max(MIN_HEIGHT, el.sidebar.clientHeight - MIN_HEIGHT);
  layout.height = Math.round(Math.min(limit, Math.max(MIN_HEIGHT, height)));
  binPanel.style.height = `${layout.height}px`;
}

// `restore(type, id)` and `emptyBin()` come from the tree operations (main.js passes them in).
export function initBin(operations) {
  handlers = operations;
  on('bin:render', renderBin);
  binToggle.addEventListener('click', () => {
    layout.collapsed = !layout.collapsed;
    saveLayout();
    renderBin();
  });
  restoreOpenButton.addEventListener('click', () => {
    const open = doc.current();
    if (open && open.binned) void handlers.restore('note', open.id);
  });
  emptyBinButton.addEventListener('click', () => void handlers.emptyBin());
  wireDivider(binDivider, {
    axis: 'y',
    keys: ['ArrowDown', 'ArrowUp'],
    step: KEY_STEP,
    size: {
      read: () => binPanel.getBoundingClientRect().height,
      write: setHeight,
      store: saveLayout,
    },
    // The grab offset is measured from the top of the bin, not of the divider above it.
    grabFrom: () => binPanel.getBoundingClientRect().top,
    fromPointer: (y, grab) => el.sidebar.getBoundingClientRect().bottom - y + grab,
  }, { root: document });
  renderBin();
}
