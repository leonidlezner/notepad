// The one tree model instance (see tree-model.js): the folders and notes as loaded from the server and kept in step
// with it. Changes are announced with the `model:changed` event; tree.js redraws and refreshes the controls.
import { emit } from './events.js';
import { createTreeModel } from './tree-model.js';

export const model = createTreeModel({ onChange: () => emit('model:changed') });
