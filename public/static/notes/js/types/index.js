// The document types. Static facts (label, icon, creation button) are available without loading anything, so the
// tree, the bin and the toolbar need no import; a type's module is loaded the first time a document of that type opens.
// Adding a type: a module in this folder (see markdown.js for the contract) and one entry here.
export const TYPES = {
  markdown: {
    label: 'note',
    icon: 'note',
    creatable: true,
    createId: 'btn-new-note',
    createIcon: 'new-note',
    createLabel: 'New note',
    downloadTitle: 'Download as Markdown',
    load: () => import('./markdown.js'),
  },
  excalidraw: {
    label: 'drawing',
    icon: 'drawing',
    creatable: true,
    createId: 'btn-new-drawing',
    createIcon: 'new-drawing',
    createLabel: 'New drawing',
    downloadTitle: 'Download as .excalidraw file',
    load: () => import('./excalidraw.js'),
  },
  feed: {
    label: 'feed',
    icon: 'feed',
    creatable: true,
    createId: 'btn-new-feed',
    createIcon: 'new-feed',
    createLabel: 'New feed',
    downloadTitle: 'Download as .json file',
    load: () => import('./feed.js'),
  },
};

export const knownType = (type) => typeof type === 'string' && Object.hasOwn(TYPES, type);

// Icon and label of a type; a type this version does not know gets a generic document.
export const typeInfo = (type) => (knownType(type) ? TYPES[type] : { label: 'document', icon: 'document', creatable: false, downloadTitle: 'Download' });

const modules = new Map();

export function loadType(type) {
  if (!modules.has(type)) {
    modules.set(type, TYPES[type].load().then((loaded) => loaded.default, (error) => {
      modules.delete(type);
      throw error;
    }));
  }
  return modules.get(type);
}
