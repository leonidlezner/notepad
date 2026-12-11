// Every stored layout preference, in one place: its key, its format and its default (see preference.js). Keys and value
// formats are what users already have in their browsers, so they must not change.
import { userId } from './identity.js';
import { createPreference, numberFormat, enumFormat, flagFormat, jsonFormat } from './preference.js';

export const BIN_MIN_HEIGHT = 60;

// localStorage is only touched on use, so a blocked storage falls back to the defaults instead of failing at import.
const storage = {
  getItem: (key) => localStorage.getItem(key),
  setItem: (key, value) => localStorage.setItem(key, value),
};

const preference = (name, format) => createPreference({ storage, key: `notebook:${userId}:${name}`, ...format });

export const prefs = {
  sidebarWidth: preference('sidebar-width', numberFormat({ fallback: 280 })),
  // The editor's share of the editor | preview split (0.2 to 0.8).
  split: preference('split', numberFormat({ fallback: 0.5 })),
  // { collapsed, height }: the bin's state; height is null until the user resized it.
  bin: preference('bin', jsonFormat({
    fallback: { collapsed: false, height: null },
    normalize: (stored) => ({
      collapsed: stored.collapsed === true,
      height: Number.isFinite(stored.height) && stored.height >= BIN_MIN_HEIGHT ? stored.height : null,
    }),
  })),
  sidebarCollapsed: preference('sidebar', flagFormat({ on: 'collapsed', off: 'open', fallbackIsOn: false })),
  viewMode: preference('view-mode', enumFormat({ values: ['editor', 'split', 'preview'], fallback: 'split' })),
  viewModeCompact: preference('view-mode-compact', enumFormat({ values: ['editor', 'preview'], fallback: 'editor' })),
  scrollSync: preference('scroll-sync', flagFormat({ on: '1', off: '0', fallbackIsOn: true })),
};
