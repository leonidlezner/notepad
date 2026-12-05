// Shared state, DOM references and cross-module hooks.
// `hooks` breaks import cycles: low-level modules (editor, dragdrop) call hooks.renderTree()
// and hooks.loadTree(), which main.js fills in with the real functions at startup.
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
  sidebarToggle: $('btn-sidebar'), sidebarBackdrop: $('sidebar-backdrop'),
  save: $('btn-save'), download: $('btn-download'), newNote: $('btn-new-note'), newFolder: $('btn-new-folder'),
  rename: $('btn-rename'), del: $('btn-delete'), syncScroll: $('btn-scroll-sync'),
  editorHost: $('editor-host'), viewEditor: $('btn-view-editor'), viewSplit: $('btn-view-split'), viewPreview: $('btn-view-preview'), panes: $('panes'),
  status: $('status'),
  sidebar: $('sidebar'), sidebarDivider: $('sidebar-divider'), paneDivider: $('pane-divider'), bin: $('bin'), binToggle: $('bin-toggle'), binCount: $('bin-count'), binList: $('bin-list'), binDivider: $('bin-divider'), emptyBin: $('btn-empty-bin'),
  binBanner: $('bin-banner'), restoreOpen: $('btn-restore-open'),
  tree: $('tree'), editor: $('editor'), empty: $('empty'),
  title: $('title'), preview: $('preview'),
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
};

export const flags = {
  lastDirty: false,
  loggingOut: false,
  viewRestored: false,
};

export const hooks = {
  renderTree() {},
  refreshControls() {},
  renderBin() {},
  loadTree() {},
};
