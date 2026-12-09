// Shared state and DOM references. Modules call each other "upwards" through events.js.
export const userId = document.body.dataset.userId;
export const csrfToken = document.querySelector('#logout-form [name=csrf_token]').value;
export const draftPrefix = `notebook:${userId}:draft:`;
export const viewKey = `notebook:${userId}:ui`;
export const sidebarWidthKey = `notebook:${userId}:sidebar-width`;
export const splitKey = `notebook:${userId}:split`;
export const binKey = `notebook:${userId}:bin`;
export const sidebarKey = `notebook:${userId}:sidebar`;
export const expandedKey = `notebook:${userId}:expanded`;

export const $ = (id) => document.getElementById(id);
export const el = {
  toolbar: $('toolbar'), sidebarToggle: $('btn-sidebar'), sidebarBackdrop: $('sidebar-backdrop'),
  save: $('btn-save'), download: $('btn-download'),
  rename: $('btn-rename'), del: $('btn-delete'), toolbarCreate: $('toolbar-create'), toolbarType: $('toolbar-type'),
  documentContent: $('document-content'),
  status: $('status'),
  sidebar: $('sidebar'), sidebarDivider: $('sidebar-divider'), bin: $('bin'), binToggle: $('bin-toggle'), binCount: $('bin-count'), binList: $('bin-list'), binDivider: $('bin-divider'), emptyBin: $('btn-empty-bin'),
  binBanner: $('bin-banner'), restoreOpen: $('btn-restore-open'),
  tree: $('tree'), editor: $('editor'), empty: $('empty'),
  title: $('title'),
  logout: $('logout-form'),
};

export const state = {
  folders: [],
  notes: [],
  expanded: new Set(),
  bin: { folders: [], notes: [] }, // top-level entries of the bin
  selected: null, // the last-clicked item (anchor): { type: 'folder' | 'note', id }
  selection: new Map(), // key `${type}:${id}` -> { type, id }
  visible: [], // rows in render order, for Shift ranges
  drag: null, // { items } while dragging
  current: null, // { id, loadedAt, savedTitle, savedBody }
  editing: null, // inline folder edit: { mode: 'rename' | 'create', id?, parent?, value, fresh }
};

export const flags = {
  lastDirty: false,
  loggingOut: false,
  viewRestored: false,
  saving: false,
  treeRendering: false,
};
