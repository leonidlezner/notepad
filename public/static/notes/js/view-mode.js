// The note area shows the editor, the preview or both. The choice is one preference per user in localStorage.
import { el, userId, hooks } from './state.js';

const storageKey = `notebook:${userId}:view-mode`;
const modes = { editor: el.viewEditor, split: el.viewSplit, preview: el.viewPreview };

let mode = readMode();

function readMode() {
  try {
    const stored = localStorage.getItem(storageKey);
    return Object.hasOwn(modes, stored) ? stored : 'split';
  } catch {
    return 'split';
  }
}

export function viewMode() {
  return mode;
}

function show() {
  el.panes.classList.toggle('view-editor', mode === 'editor');
  el.panes.classList.toggle('view-preview', mode === 'preview');
  for (const [name, button] of Object.entries(modes)) button.setAttribute('aria-pressed', name === mode ? 'true' : 'false');
  hooks.refreshControls();
}

function setMode(value) {
  mode = value;
  try {
    localStorage.setItem(storageKey, mode);
  } catch { /* the choice just won't be remembered */ }
  show();
  if (mode !== 'preview') document.querySelector('#editor-host .cm-content')?.focus();
}

export function initViewMode() {
  for (const [name, button] of Object.entries(modes)) button.addEventListener('click', () => setMode(name));
  show();
}
