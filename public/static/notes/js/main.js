import { el } from './dom.js';
import { selection } from './selection.js';
import { refreshControls } from './controls.js';
import { doc } from './document.js';
import { emit } from './events.js';
import { downloadNote } from './download.js';
import { renderTree } from './tree.js';
import { initCreateMenu } from './toolbar.js';
import { initContextMenu } from './context-menu.js';
import { initBin } from './bin.js';
import { initDividers } from './dividers.js';
import { initSidebar, isOverlayOpen, closeOverlay } from './sidebar.js';
import { ops } from './operations.js';
import { page } from './page.js';

const logoutForm = document.getElementById('logout-form');

el.title.addEventListener('input', () => emit('document:edited'));
el.save.addEventListener('click', () => void doc.save());
el.download.addEventListener('click', downloadNote);
el.rename.addEventListener('click', () => void ops.renameSelected());
el.del.addEventListener('click', () => void ops.deleteSelected());

function deselectAll() {
  selection.clear();
}

el.tree.addEventListener('click', (event) => {
  if (!event.target.closest('.row')) deselectAll();
});

document.addEventListener('keydown', (event) => {
  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
    event.preventDefault();
    void doc.save();
  } else if (event.key === 'Escape' && isOverlayOpen()) {
    closeOverlay();
  } else if (event.key === 'Escape') {
    const inField = event.target.closest && event.target.closest('#title, .type-content, #tree input');
    if (!inField) deselectAll();
  }
});

window.addEventListener('popstate', async () => {
  const { action } = await page.navigate();
  if (action === 'closed') renderTree();
});

window.addEventListener('beforeunload', (event) => {
  if (page.leaving().warn) {
    event.preventDefault();
    event.returnValue = '';
  }
});

logoutForm.addEventListener('submit', (event) => {
  if (!page.logout().proceed) event.preventDefault();
});

initCreateMenu(ops.createDocument, ops.createFolder);
initContextMenu();
initSidebar();
initBin({ restore: ops.restore, emptyBin: ops.emptyBin });
initDividers();
refreshControls();
void page.load();
