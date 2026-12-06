// The bin: the lower part of the sidebar lists the top-level deleted items. Notes open read-only; items can be restored.
import { el, state, binKey } from './state.js';
import { api, setStatus } from './api.js';
import { confirmDiscardChanges } from './session.js';
import { openBinnedNote, openNote, closeEditor } from './documents.js';
import { on, emit, emitAsync } from './events.js';
import { ancestorsOf } from './graph.js';
import { selectOnly } from './selection.js';
import { makeIcon } from './icons.js';
import { typeInfo } from './types/index.js';

const MIN_HEIGHT = 60;
const KEY_STEP = 20;
const layout = readLayout();

function readLayout() {
  const fallback = { collapsed: false, height: null };
  try {
    const stored = JSON.parse(localStorage.getItem(binKey));
    if (!stored || typeof stored !== 'object') return fallback;
    return {
      collapsed: stored.collapsed === true,
      height: Number.isFinite(stored.height) && stored.height >= MIN_HEIGHT ? stored.height : null,
    };
  } catch {
    return fallback;
  }
}

function saveLayout() {
  try {
    localStorage.setItem(binKey, JSON.stringify(layout));
  } catch { /* the layout just won't be remembered */ }
}

function entries() {
  const items = [
    ...state.bin.folders.map((f) => ({ type: 'folder', id: f.id, label: f.name, deletedAt: f.deleted_at })),
    ...state.bin.notes.map((n) => ({ type: 'note', id: n.id, label: n.title, deletedAt: n.deleted_at, docType: n.type })),
  ];
  return items.sort((a, b) => (a.deletedAt < b.deletedAt ? 1 : a.deletedAt > b.deletedAt ? -1 : 0));
}

function applyLayout(empty) {
  el.bin.classList.toggle('collapsed', layout.collapsed);
  el.bin.classList.toggle('empty', empty);
  el.binToggle.setAttribute('aria-expanded', layout.collapsed ? 'false' : 'true');
  el.binDivider.hidden = empty || layout.collapsed;
  el.emptyBin.hidden = empty;
  el.bin.style.height = !empty && !layout.collapsed && layout.height ? `${layout.height}px` : '';
}

export function renderBin() {
  const items = entries();
  el.binCount.textContent = String(items.length);
  el.binList.textContent = '';
  if (!items.length) {
    const hint = document.createElement('div');
    hint.className = 'empty-bin';
    hint.textContent = 'Bin is empty';
    el.binList.appendChild(hint);
  }
  for (const item of items) {
    const row = document.createElement('div');
    row.className = 'bin-row';
    row.dataset.type = item.type;
    row.dataset.id = item.id;
    if (item.type === 'note' && state.current && state.current.binned && state.current.id === item.id) row.classList.add('selected');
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
      void restore(item.type, item.id);
    });
    row.appendChild(button);
    row.addEventListener('click', () => onRowClick(item));
    el.binList.appendChild(row);
  }
  applyLayout(!items.length);
}

export async function loadBin() {
  const result = await api('GET', '/api/bin/');
  if (result.ok) state.bin = result.data;
  renderBin();
}

async function onRowClick(item) {
  if (item.type !== 'note') return;
  if (!(state.current && state.current.id === item.id) && !confirmDiscardChanges()) return;
  await openBinnedNote(item.id);
}

export async function restore(type, id) {
  const openId = state.current && state.current.binned ? state.current.id : null;
  const result = await api('POST', '/api/bin/restore/', { type, id });
  if (!result.ok) {
    setStatus(result.status === 404 ? 'Item not found in the bin' : 'Could not restore', true);
    await emitAsync('tree:reload');
    return;
  }
  await emitAsync('tree:reload');
  if (openId && state.notes.some((n) => n.id === openId)) {
    state.current = null;
    await openNote(openId, 'replace');
  } else {
    const parent = type === 'note'
      ? (state.notes.find((n) => n.id === id) || {}).folder
      : (state.folders.find((f) => f.id === id) || {}).parent;
    if (parent) [parent, ...ancestorsOf(parent)].forEach((folderId) => state.expanded.add(folderId));
    selectOnly(type, id);
    emit('tree:render');
  }
  setStatus('Restored');
}

async function emptyBin() {
  const count = state.bin.folders.length + state.bin.notes.length;
  if (!count || !confirm(`Permanently delete everything in the bin (${count} item(s))? This cannot be undone.`)) return;
  const result = await api('DELETE', '/api/bin/');
  if (!result.ok) {
    setStatus('Could not empty the bin', true);
    return;
  }
  if (state.current && state.current.binned) {
    closeEditor();
    emit('tree:render');
  }
  await loadBin();
  setStatus('Bin emptied');
}

function setHeight(height) {
  const limit = Math.max(MIN_HEIGHT, el.sidebar.clientHeight - MIN_HEIGHT);
  layout.height = Math.round(Math.min(limit, Math.max(MIN_HEIGHT, height)));
  el.bin.style.height = `${layout.height}px`;
}

export function initBin() {
  on('bin:render', renderBin);
  el.binToggle.addEventListener('click', () => {
    layout.collapsed = !layout.collapsed;
    saveLayout();
    renderBin();
  });
  el.restoreOpen.addEventListener('click', () => {
    if (state.current && state.current.binned) void restore('note', state.current.id);
  });
  el.emptyBin.addEventListener('click', emptyBin);
  el.binDivider.addEventListener('mousedown', (event) => {
    event.preventDefault();
    const grab = event.clientY - el.bin.getBoundingClientRect().top;
    const move = (e) => setHeight(el.sidebar.getBoundingClientRect().bottom - e.clientY + grab);
    const up = () => {
      document.removeEventListener('mousemove', move);
      document.removeEventListener('mouseup', up);
      saveLayout();
    };
    document.addEventListener('mousemove', move);
    document.addEventListener('mouseup', up);
  });
  el.binDivider.addEventListener('keydown', (event) => {
    if (event.key !== 'ArrowUp' && event.key !== 'ArrowDown') return;
    event.preventDefault();
    const current = el.bin.getBoundingClientRect().height;
    setHeight(current + (event.key === 'ArrowUp' ? KEY_STEP : -KEY_STEP));
    saveLayout();
  });
  renderBin();
}
