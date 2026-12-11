// Storage for the view: the open note and the selection live in sessionStorage (they survive a reload but are not shared
// between tabs); the expanded folders are a per-user preference in localStorage. The adapters for the page lifecycle's
// `view` and `expanded` ports; keys and formats are what users already have in their browsers.
import { userId } from './identity.js';

const viewKey = `notebook:${userId}:ui`;
const expandedKey = `notebook:${userId}:expanded`;

export const viewStore = {
  read() {
    try {
      const view = JSON.parse(sessionStorage.getItem(viewKey));
      return view && typeof view === 'object' ? view : null;
    } catch {
      return null;
    }
  },
  write(view) {
    try {
      sessionStorage.setItem(viewKey, JSON.stringify(view));
    } catch { /* Storage may be full or blocked; the view just won't be restored. */ }
  },
  clear() {
    try {
      sessionStorage.removeItem(viewKey);
    } catch { /* Storage may be blocked; there is nothing to clear then. */ }
  },
};

export const expandedStore = {
  read() {
    try {
      const ids = JSON.parse(localStorage.getItem(expandedKey));
      return Array.isArray(ids) ? ids : [];
    } catch {
      return [];
    }
  },
  // An empty list does not create the key.
  write(ids) {
    try {
      if (ids.length || localStorage.getItem(expandedKey) !== null) localStorage.setItem(expandedKey, JSON.stringify(ids));
    } catch { /* Storage may be full or blocked; the view just won't be restored. */ }
  },
};
