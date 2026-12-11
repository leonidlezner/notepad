// The DOM handles that more than one module uses. A handle only one module uses is declared in that module.
const $ = (id) => document.getElementById(id);

export const el = {
  tree: $('tree'), sidebar: $('sidebar'), editor: $('editor'), title: $('title'), toolbarType: $('toolbar-type'),
  save: $('btn-save'), download: $('btn-download'), rename: $('btn-rename'), del: $('btn-delete'),
};
