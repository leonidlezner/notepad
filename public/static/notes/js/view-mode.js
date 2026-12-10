// The note area shows the editor, the preview or both. The choice is a per-user preference in localStorage;
// the compact layout (no split) has its own preference.
import { prefs } from './prefs.js';
import { isCompact, onLayoutChange } from './layout.js';

// One instance per Markdown editor. `onChange` runs whenever the shown mode may have changed (so the toolbar can follow).
export function createViewMode(panes, onChange) {
  let mode = prefs.viewMode.get();
  let compactMode = prefs.viewModeCompact.get();

  const viewMode = () => (isCompact() ? compactMode : mode);

  function show() {
    const shown = viewMode();
    panes.classList.toggle('view-editor', shown === 'editor');
    panes.classList.toggle('view-preview', shown === 'preview');
    onChange();
  }

  function setMode(value) {
    if (isCompact()) {
      compactMode = value;
      prefs.viewModeCompact.set(value);
    } else {
      mode = value;
      prefs.viewMode.set(value);
    }
    show();
    if (value !== 'preview') panes.querySelector('.cm-content')?.focus();
  }

  onLayoutChange(show);
  show();
  return { viewMode, setMode };
}
