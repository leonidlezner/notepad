// Enables and disables the toolbar buttons that depend on the open document and the selection.
import { el, state, flags } from './state.js';
import { isDirty } from './session.js';
import { refreshToolbar } from './type-host.js';
import { on, emit } from './events.js';
import { selection } from './selection.js';

export function refreshControls() {
  const dirty = isDirty();
  el.save.disabled = !dirty;
  el.save.classList.toggle('busy', flags.saving);
  const only = selection.only();
  el.download.disabled = !(only && only.type === 'note' && state.current && only.id === state.current.id);
  el.rename.disabled = !(only && only.type === 'folder');
  el.del.disabled = selection.size === 0;
  if (dirty !== flags.lastDirty) {
    flags.lastDirty = dirty;
    emit('tree:render');
  }
  refreshToolbar();
}

on('controls:refresh', refreshControls);
