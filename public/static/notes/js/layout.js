// Below this window width the app uses the compact layout (see docs/adr/0008-compact-layout.md).
export const compactQuery = window.matchMedia('(max-width: 767.98px)');

const listeners = [];

export function isCompact() {
  return compactQuery.matches;
}

export function onLayoutChange(listener) {
  listeners.push(listener);
}

compactQuery.addEventListener('change', () => listeners.forEach((listener) => listener()));
