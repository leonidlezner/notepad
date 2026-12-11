// The one page lifecycle instance (see page-lifecycle.js) with its browser ports. The view is saved whenever the
// selection, the model or the open document changed.
import { api, setStatus } from './api.js';
import { draftIds, liveDraftIds, removeDraft, removeOrphanDrafts } from './drafts.js';
import { model } from './model.js';
import { selection } from './selection.js';
import { doc } from './document.js';
import { on } from './events.js';
import { loadBin } from './bin.js';
import { noteIdFromPath, arrivedAt, undoMove } from './note-url.js';
import { viewStore, expandedStore } from './view-state.js';
import { createPageLifecycle } from './page-lifecycle.js';

export const page = createPageLifecycle({
  api,
  status: setStatus,
  confirm: (message) => window.confirm(message),
  bin: { load: loadBin },
  model,
  selection,
  doc,
  drafts: { ids: draftIds, liveIds: liveDraftIds, remove: removeDraft, removeOrphans: removeOrphanDrafts },
  view: viewStore,
  expanded: expandedStore,
  url: { noteId: noteIdFromPath, arrivedAt, undoMove },
});

['selection:changed', 'model:changed', 'document:changed'].forEach((name) => on(name, () => page.persist()));
on('tree:reload', () => page.load());
