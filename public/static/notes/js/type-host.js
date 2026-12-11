// Mounts the document type modules and switches between them. Everything else in the host talks to the active type
// module through this file. See types/markdown.js for the module contract.
import { el } from './dom.js';
import { setStatus } from './api.js';
import { knownType, loadType, typeInfo } from './types/index.js';
import { buildTypeToolbar } from './toolbar.js';
import { emit } from './events.js';

const documentContent = document.getElementById('document-content');

const mounted = new Map(); // type -> { type, module, container, toolbar }
const mounting = new Map(); // type -> Promise of the same
let active = null;

// What a type module receives in mount(container, host).
export const host = {
  onChange: () => emit('document:edited'),
  refreshToolbar: () => active && active.toolbar.refresh(),
};

// Resolves after the next paint (or after 100 ms where the page is not being painted).
const afterFrame = () => new Promise((resolve) => {
  const timer = setTimeout(resolve, 100);
  requestAnimationFrame(() => {
    clearTimeout(timer);
    resolve();
  });
});

async function mountType(type) {
  const module = await loadType(type);
  const container = document.createElement('div');
  container.className = 'type-content';
  container.dataset.type = type;
  container.hidden = true;
  documentContent.appendChild(container);
  const toolbar = buildTypeToolbar(module.toolbar || []);
  const record = { type, module, container, toolbar };
  await module.mount(container, host);
  mounted.set(type, record);
  // CodeMirror estimates the height of a document it receives right after it was created (so scroll positions
  // drift while it measures); a frame between mounting and loading gives it the real metrics first.
  await afterFrame();
  return record;
}

// Mounts the type's module on first use (nothing changes on screen). Returns null, with a status message, when the
// type is unknown or its module cannot be loaded.
export async function prepareType(type) {
  if (!knownType(type)) {
    setStatus('Unsupported document type', true);
    return null;
  }
  try {
    let record = mounted.get(type);
    if (!record) {
      if (!mounting.has(type)) mounting.set(type, mountType(type).finally(() => mounting.delete(type)));
      record = await mounting.get(type);
    }
    return record;
  } catch {
    setStatus('Could not load the editor for this document', true);
    return null;
  }
}

// Shows a mounted type's content area and toolbar elements (null: none).
export function switchTo(record) {
  for (const other of mounted.values()) other.container.hidden = other !== record;
  el.toolbarType.replaceChildren(...(record ? record.toolbar.elements : []));
  el.download.title = record ? typeInfo(record.type).downloadTitle : 'Download';
  active = record;
  if (record) record.toolbar.refresh();
}

export const activeRecord = () => active;

// The text of the open document, in the module's canonical form.
export const content = () => (active ? active.module.getValue() : '');

export function setContentReadOnly(value) {
  if (active) active.module.setReadOnly(value);
}

export function refreshToolbar() {
  host.refreshToolbar();
}

export function activeDownload() {
  return active ? active.module.download() : null;
}
