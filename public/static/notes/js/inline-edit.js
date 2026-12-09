// Inline editing of folder names in the tree: renaming a folder and creating a new one (a temporary row with an input).
// The edit target lives in state.editing; tree.js draws the input and announces edit:commit / edit:cancel.
import { state } from './state.js';
import { api, setStatus } from './api.js';
import { on, emitAsync } from './events.js';
import { ancestorsOf } from './graph.js';
import { selectOnly } from './selection.js';
import { refreshControls } from './controls.js';
import { renderTree } from './tree.js';

// Same order as the server: by name, ties keep their (creation) order.
const sortFolders = () => state.folders.sort((a, b) => a.name.localeCompare(b.name, undefined, { sensitivity: 'base' }));

const showFolder = (id) => {
  const row = document.querySelector(`#tree .row[data-type="folder"][data-id="${CSS.escape(id)}"]`);
  if (row) row.scrollIntoView({ block: 'nearest' });
};

// Ends an open edit before another one starts: with text it is committed, otherwise dropped.
async function settleOpenEdit() {
  if (!state.editing) return;
  if (state.editing.value.trim()) await commit();
  else cancel();
}

export async function startRename(folderId) {
  await settleOpenEdit();
  const folder = state.folders.find((f) => f.id === folderId);
  if (!folder) {
    await emitAsync('tree:reload');
    return;
  }
  state.editing = { mode: 'rename', id: folder.id, value: folder.name, fresh: true };
  renderTree();
}

export async function startCreate(parentId) {
  await settleOpenEdit();
  if (parentId) [parentId, ...ancestorsOf(parentId)].forEach((id) => state.expanded.add(id));
  state.editing = { mode: 'create', parent: parentId, value: '', fresh: true };
  renderTree();
}

function cancel() {
  if (!state.editing) return;
  const { mode, id } = state.editing;
  state.editing = null;
  renderTree();
  if (mode === 'rename') {
    const row = document.querySelector(`#tree .row[data-id="${CSS.escape(id)}"]`);
    if (row) row.focus();
  }
}

async function commit() {
  const editing = state.editing;
  if (!editing) return;
  state.editing = null;
  const name = editing.value.trim();
  if (editing.mode === 'rename') await commitRename(editing.id, name);
  else await commitCreate(editing.parent, name);
}

async function commitRename(id, name) {
  const folder = state.folders.find((f) => f.id === id);
  if (!folder || !name || name === folder.name) {
    renderTree();
    return;
  }
  const result = await api('PATCH', `/api/folders/${folder.id}/`, { name });
  if (result.ok) {
    folder.name = result.data.name;
    sortFolders();
  } else setStatus('Could not rename the folder', true);
  renderTree();
  showFolder(folder.id);
}

async function commitCreate(parent, name) {
  if (!name) {
    renderTree();
    return;
  }
  const result = await api('POST', '/api/folders/', { name, parent });
  if (!result.ok) {
    setStatus('Could not create the folder', true);
    renderTree();
    return;
  }
  state.folders.push(result.data);
  sortFolders();
  if (parent) [parent, ...ancestorsOf(parent)].forEach((id) => state.expanded.add(id));
  state.expanded.add(result.data.id);
  selectOnly('folder', result.data.id);
  refreshControls();
  renderTree();
  showFolder(result.data.id);
}

on('edit:commit', () => void commit());
on('edit:cancel', cancel);
