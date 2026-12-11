// The sidebar (tree) can be collapsed. Wide layout: the choice is a per-user preference in localStorage and the sidebar
// pushes the content. Compact layout: it is collapsed after every load and opens as an overlay, never stored.
import { el } from './dom.js';
import { prefs } from './prefs.js';

const sidebarToggle = document.getElementById('btn-sidebar');
const sidebarBackdrop = document.getElementById('sidebar-backdrop');
import { isCompact, onLayoutChange } from './layout.js';

let wideCollapsed = prefs.sidebarCollapsed.get();
let overlayOpen = false;

function collapsed() {
  return isCompact() ? !overlayOpen : wideCollapsed;
}

function show() {
  const isCollapsed = collapsed();
  el.sidebar.toggleAttribute('inert', isCollapsed);
  sidebarBackdrop.hidden = !(isCompact() && overlayOpen);
  sidebarToggle.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
  sidebarToggle.setAttribute('aria-pressed', isCollapsed ? 'false' : 'true');
}

export function isOverlayOpen() {
  return isCompact() && overlayOpen;
}

export function closeOverlay() {
  if (!isOverlayOpen()) return;
  overlayOpen = false;
  show();
  sidebarToggle.focus();
}

function toggle() {
  if (isCompact()) {
    if (overlayOpen) {
      closeOverlay();
      return;
    }
    overlayOpen = true;
    show();
    el.tree.focus();
    return;
  }
  wideCollapsed = !wideCollapsed;
  prefs.sidebarCollapsed.set(wideCollapsed);
  show();
}

export function initSidebar() {
  sidebarToggle.addEventListener('click', toggle);
  sidebarBackdrop.addEventListener('click', closeOverlay);
  onLayoutChange(() => {
    overlayOpen = false;
    show();
  });
  show();
}
