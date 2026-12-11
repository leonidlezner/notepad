// Draggable vertical dividers: sidebar | note area, and editor | preview in split view (like the bin's divider).
// The compact layout has neither; CSS hides the dividers there and the sidebar keeps its overlay width.
import { el } from './dom.js';
import { isCompact, onLayoutChange } from './layout.js';
import { prefs } from './prefs.js';
import { wireDivider } from './divider.js';

const DEFAULT_SIDEBAR = 280;
const MIN_SIDEBAR = 160;
const MAX_SIDEBAR_SHARE = 0.6;
const DEFAULT_SPLIT = 0.5;
const MIN_SPLIT = 0.2;
const MAX_SPLIT = 0.8;
const KEY_STEP = 20;

const sidebarDivider = document.getElementById('sidebar-divider');

let sidebarWidth = prefs.sidebarWidth.get();
let split = prefs.split.get();

const clampSidebar = (width) => (Number.isFinite(width) ? Math.round(Math.min(window.innerWidth * MAX_SIDEBAR_SHARE, Math.max(MIN_SIDEBAR, width))) : DEFAULT_SIDEBAR);
const clampSplit = (ratio) => (Number.isFinite(ratio) ? Math.min(MAX_SPLIT, Math.max(MIN_SPLIT, ratio)) : DEFAULT_SPLIT);

function applySidebar() {
  el.sidebar.style.width = isCompact() ? '' : `${clampSidebar(sidebarWidth)}px`;
}

export function initDividers() {
  wireDivider(sidebarDivider, {
    axis: 'x',
    keys: ['ArrowLeft', 'ArrowRight'],
    step: KEY_STEP,
    size: {
      read: () => el.sidebar.getBoundingClientRect().width,
      write: (width) => {
        sidebarWidth = clampSidebar(width);
        applySidebar();
      },
      store: () => prefs.sidebarWidth.set(clampSidebar(sidebarWidth)),
    },
    fromPointer: (x, grab) => x - grab - el.sidebar.parentElement.getBoundingClientRect().left,
    reset: () => {
      sidebarWidth = DEFAULT_SIDEBAR;
      applySidebar();
    },
  }, { root: document });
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
  wireDivider(divider, {
    axis: 'x',
    keys: ['ArrowLeft', 'ArrowRight'],
    step: KEY_STEP,
    // The size is the editor's width in pixels; the stored value is its share of the pane space.
    size: {
      read: () => editorHost.getBoundingClientRect().width,
      write: (width) => {
        const space = paneSpace();
        if (space <= 0) return;
        split = clampSplit(width / space);
        applySplit();
      },
      store: () => prefs.split.set(clampSplit(split)),
    },
    fromPointer: (x, grab) => x - grab - panes.getBoundingClientRect().left,
    reset: () => {
      split = DEFAULT_SPLIT;
      applySplit();
    },
  }, { root: document });
  applySplit();
}
