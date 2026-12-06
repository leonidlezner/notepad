// Draggable vertical dividers: sidebar | note area, and editor | preview in split view (like the bin's divider).
// The compact layout has neither; CSS hides the dividers there and the sidebar keeps its overlay width.
import { el, sidebarWidthKey, splitKey } from './state.js';
import { isCompact, onLayoutChange } from './layout.js';

const DEFAULT_SIDEBAR = 280;
const MIN_SIDEBAR = 160;
const MAX_SIDEBAR_SHARE = 0.6;
const DEFAULT_SPLIT = 0.5;
const MIN_SPLIT = 0.2;
const MAX_SPLIT = 0.8;
const KEY_STEP = 20;

let sidebarWidth = readNumber(sidebarWidthKey, DEFAULT_SIDEBAR);
let split = readNumber(splitKey, DEFAULT_SPLIT);

function readNumber(key, fallback) {
  try {
    const value = Number.parseFloat(localStorage.getItem(key));
    return Number.isFinite(value) ? value : fallback;
  } catch {
    return fallback;
  }
}

function save(key, value) {
  try {
    localStorage.setItem(key, String(value));
  } catch { /* the size just won't be remembered */ }
}

const clampSidebar = (width) => (Number.isFinite(width) ? Math.round(Math.min(window.innerWidth * MAX_SIDEBAR_SHARE, Math.max(MIN_SIDEBAR, width))) : DEFAULT_SIDEBAR);
const clampSplit = (ratio) => (Number.isFinite(ratio) ? Math.min(MAX_SPLIT, Math.max(MIN_SPLIT, ratio)) : DEFAULT_SPLIT);

function applySidebar() {
  el.sidebar.style.width = isCompact() ? '' : `${clampSidebar(sidebarWidth)}px`;
}

// Wires a divider: mouse drag, arrow keys and double-click reset. `move(pointerX, grab)` and `step(direction)` change the size.
function wire(divider, { move, step, reset, store }) {
  divider.addEventListener('mousedown', (event) => {
    event.preventDefault();
    const grab = event.clientX - divider.getBoundingClientRect().left;
    const onMove = (e) => move(e.clientX, grab);
    const onUp = () => {
      document.removeEventListener('mousemove', onMove);
      document.removeEventListener('mouseup', onUp);
      store();
    };
    document.addEventListener('mousemove', onMove);
    document.addEventListener('mouseup', onUp);
  });
  divider.addEventListener('keydown', (event) => {
    if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
    event.preventDefault();
    step(event.key === 'ArrowRight' ? 1 : -1);
    store();
  });
  divider.addEventListener('dblclick', () => {
    reset();
    store();
  });
}

export function initDividers() {
  wire(el.sidebarDivider, {
    move: (x, grab) => {
      sidebarWidth = clampSidebar(x - grab - el.sidebar.parentElement.getBoundingClientRect().left);
      applySidebar();
    },
    step: (direction) => {
      sidebarWidth = clampSidebar(el.sidebar.getBoundingClientRect().width + direction * KEY_STEP);
      applySidebar();
    },
    reset: () => {
      sidebarWidth = DEFAULT_SIDEBAR;
      applySidebar();
    },
    store: () => save(sidebarWidthKey, clampSidebar(sidebarWidth)),
  });
  onLayoutChange(applySidebar);
  window.addEventListener('resize', applySidebar);
  applySidebar();
}

// The editor | preview divider belongs to the Markdown module; it calls this when it mounts.
export function initPaneDivider({ panes, divider, editorHost }) {
  const paneSpace = () => panes.getBoundingClientRect().width - divider.getBoundingClientRect().width;
  const applySplit = () => {
    const ratio = clampSplit(split);
    panes.style.setProperty('--split-editor', `${ratio}fr`);
    panes.style.setProperty('--split-preview', `${1 - ratio}fr`);
  };
  wire(divider, {
    move: (x, grab) => {
      const space = paneSpace();
      if (space <= 0) return;
      split = clampSplit((x - grab - panes.getBoundingClientRect().left) / space);
      applySplit();
    },
    step: (direction) => {
      const space = paneSpace();
      if (space <= 0) return;
      split = clampSplit((editorHost.getBoundingClientRect().width + direction * KEY_STEP) / space);
      applySplit();
    },
    reset: () => {
      split = DEFAULT_SPLIT;
      applySplit();
    },
    store: () => save(splitKey, clampSplit(split)),
  });
  applySplit();
}
