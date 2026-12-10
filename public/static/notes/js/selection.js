// The one tree selection instance (see tree-selection.js): the selection, the anchor, the expanded folders and the
// visible order. Changes are announced with the `selection:changed` event; tree.js redraws and refreshes the controls.
import { model } from './model.js';
import { emit } from './events.js';
import { createTreeSelection } from './tree-selection.js';

export const selection = createTreeSelection({
  read: () => ({ folders: model.folders(), notes: model.notes() }),
  onChange: (change) => emit('selection:changed', change),
});
