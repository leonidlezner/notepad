// Toolbar parts that depend on the document types: the creation buttons (one per creatable type) and the type slot.
import { el } from './state.js';
import { makeIcon } from './icons.js';
import { TYPES } from './types/index.js';

function makeButton(id, iconName, label, title) {
  const button = document.createElement('button');
  button.id = id;
  button.setAttribute('aria-label', label);
  button.title = title || label;
  button.appendChild(makeIcon(iconName, '', 18));
  return button;
}

export function initCreateButtons(onCreate) {
  for (const [type, info] of Object.entries(TYPES)) {
    if (!info.creatable) continue;
    const button = makeButton(info.createId, info.createIcon, info.createLabel);
    button.addEventListener('click', () => onCreate(type));
    el.toolbarCreate.insertBefore(button, el.newFolder);
  }
}

// Builds the toolbar elements of a type module from its declared items:
// { sep: true } or { id, icon, label, title?, toggle?, onClick(), state?() -> { pressed?, disabled? } }.
// The host puts `elements` into the type slot while a document of that type is open.
export function buildTypeToolbar(items) {
  const elements = [];
  const entries = [];
  for (const item of items) {
    if (item.sep) {
      const separator = document.createElement('span');
      separator.className = 'toolbar-separator';
      separator.setAttribute('role', 'separator');
      separator.setAttribute('aria-orientation', 'vertical');
      elements.push(separator);
      continue;
    }
    const button = makeButton(item.id, item.icon, item.label, item.title);
    if (item.toggle) button.setAttribute('aria-pressed', 'false');
    button.addEventListener('click', () => item.onClick());
    elements.push(button);
    entries.push({ item, button });
  }
  return {
    elements,
    refresh() {
      for (const { item, button } of entries) {
        const state = item.state ? item.state() : {};
        if (item.toggle) button.setAttribute('aria-pressed', state.pressed ? 'true' : 'false');
        button.disabled = !!state.disabled;
      }
    },
  };
}
