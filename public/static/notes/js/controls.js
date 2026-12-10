// Enables and disables the toolbar buttons that depend on the open document and the selection.
import { el } from './state.js';
import { doc } from './document.js';
import { refreshToolbar } from './type-host.js';
import { on } from './events.js';
import { selection } from './selection.js';

export function refreshControls() {
  el.save.disabled = !doc.isDirty();
  el.save.classList.toggle('busy', doc.isSaving());
  const only = selection.only();
  const open = doc.current();
  el.download.disabled = !(only && only.type === 'note' && open && only.id === open.id);
  el.rename.disabled = !(only && only.type === 'folder');
  el.del.disabled = selection.size === 0;
  refreshToolbar();
}

on('controls:refresh', refreshControls);
