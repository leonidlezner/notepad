// The note area shows the editor, the preview or both. The choice is a per-user preference in localStorage;
// the compact layout (no split) has its own preference.
import { el, userId, hooks } from './state.js';
import { isCompact, onLayoutChange } from './layout.js';

const storageKey = `notebook:${userId}:view-mode`;
const compactKey = `notebook:${userId}:view-mode-compact`;
const modes = { editor: el.viewEditor, split: el.viewSplit, preview: el.viewPreview };

let mode = readMode();
let compactMode = readCompactMode();

function readMode() {
  try {
    const stored = localStorage.getItem(storageKey);
    return Object.hasOwn(modes, stored) ? stored : 'split';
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

export function viewMode() {
  return isCompact() ? compactMode : mode;
}

function show() {
  const shown = viewMode();
  el.panes.classList.toggle('view-editor', shown === 'editor');
  el.panes.classList.toggle('view-preview', shown === 'preview');
  for (const [name, button] of Object.entries(modes)) button.setAttribute('aria-pressed', name === shown ? 'true' : 'false');
  hooks.refreshControls();
}

function setMode(value) {
  if (isCompact()) compactMode = value;
  else mode = value;
  try {
    localStorage.setItem(isCompact() ? compactKey : storageKey, value);
  } catch { /* the choice just won't be remembered */ }
  show();
  if (value !== 'preview') document.querySelector('#editor-host .cm-content')?.focus();
}

export function initViewMode() {
  for (const [name, button] of Object.entries(modes)) button.addEventListener('click', () => setMode(name));
  onLayoutChange(show);
  show();
}
