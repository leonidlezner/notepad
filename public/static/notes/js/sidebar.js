// The sidebar (tree) can be collapsed. Wide layout: the choice is a per-user preference in localStorage and the sidebar
// pushes the content. Compact layout: it is collapsed after every load and opens as an overlay, never stored.
import { el, sidebarKey } from './state.js';
import { isCompact, onLayoutChange } from './layout.js';

let wideCollapsed = readCollapsed();
let overlayOpen = false;

function readCollapsed() {
  try {
    return localStorage.getItem(sidebarKey) === 'collapsed';
  } catch {
    return false;
  }
}

function collapsed() {
  return isCompact() ? !overlayOpen : wideCollapsed;
}

function show() {
  const isCollapsed = collapsed();
  el.sidebar.toggleAttribute('inert', isCollapsed);
  el.sidebarBackdrop.hidden = !(isCompact() && overlayOpen);
  el.sidebarToggle.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
  el.sidebarToggle.setAttribute('aria-pressed', isCollapsed ? 'false' : 'true');
}

export function isOverlayOpen() {
  return isCompact() && overlayOpen;
}

export function closeOverlay() {
  if (!isOverlayOpen()) return;
  overlayOpen = false;
  show();
  el.sidebarToggle.focus();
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
  try {
    localStorage.setItem(sidebarKey, wideCollapsed ? 'collapsed' : 'open');
  } catch { /* the choice just won't be remembered */ }
  show();
}

export function initSidebar() {
  el.sidebarToggle.addEventListener('click', toggle);
  el.sidebarBackdrop.addEventListener('click', closeOverlay);
  onLayoutChange(() => {
    overlayOpen = false;
    show();
  });
  show();
}
