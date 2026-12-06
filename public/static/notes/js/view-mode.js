// The note area shows the editor, the preview or both. The choice is a per-user preference in localStorage;
// the compact layout (no split) has its own preference.
import { userId } from './state.js';
import { isCompact, onLayoutChange } from './layout.js';

const storageKey = `notebook:${userId}:view-mode`;
const compactKey = `notebook:${userId}:view-mode-compact`;
const MODES = ['editor', 'split', 'preview'];

function readMode() {
  try {
    const stored = localStorage.getItem(storageKey);
    return MODES.includes(stored) ? stored : 'split';
  } catch {
    return 'split';
  }
}

function readCompactMode() {
  try {
    return localStorage.getItem(compactKey) === 'preview' ? 'preview' : 'editor';
  } catch {
    return 'editor';
  }
}

// One instance per Markdown editor. `onChange` runs whenever the shown mode may have changed (so the toolbar can follow).
export function createViewMode(panes, onChange) {
  let mode = readMode();
  let compactMode = readCompactMode();

  const viewMode = () => (isCompact() ? compactMode : mode);

  function show() {
    const shown = viewMode();
    panes.classList.toggle('view-editor', shown === 'editor');
    panes.classList.toggle('view-preview', shown === 'preview');
    onChange();
  }

  function setMode(value) {
    if (isCompact()) compactMode = value;
    else mode = value;
    try {
      localStorage.setItem(isCompact() ? compactKey : storageKey, value);
    } catch { /* the choice just won't be remembered */ }
    show();
    if (value !== 'preview') panes.querySelector('.cm-content')?.focus();
  }

  onLayoutChange(show);
  show();
  return { viewMode, setMode };
}
