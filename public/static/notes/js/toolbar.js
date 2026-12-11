// Toolbar parts that depend on the document types: the create menu (one entry per creatable type, plus New folder) and the type slot.
import { makeIcon } from './icons.js';
import { TYPES } from './types/index.js';
import { createMenu } from './menu.js';

const toolbarCreate = document.getElementById('toolbar-create');

function makeButton(id, iconName, label, title) {
  const button = document.createElement('button');
  button.id = id;
  button.setAttribute('aria-label', label);
  button.title = title || label;
  button.appendChild(makeIcon(iconName, '', 18));
  return button;
}

export function initCreateMenu(onCreate, onCreateFolder) {
  const trigger = makeButton('btn-new', 'plus', 'New');
  trigger.setAttribute('aria-haspopup', 'menu');
  trigger.setAttribute('aria-expanded', 'false');
  trigger.setAttribute('aria-controls', 'create-menu');
  const menu = createMenu({
    id: 'create-menu',
    label: 'New',
    ignore: (target) => target.closest('#toolbar-create'),
    onOpen: () => trigger.setAttribute('aria-expanded', 'true'),
    onClose: () => trigger.setAttribute('aria-expanded', 'false'),
  });
  const items = [];
  for (const [type, info] of Object.entries(TYPES)) {
    if (info.creatable) items.push({ id: info.createId, icon: info.createIcon, label: info.createLabel, onSelect: () => onCreate(type) });
  }
  items.push({ sep: true }, { id: 'btn-new-folder', icon: 'new-folder', label: 'New folder', onSelect: onCreateFolder });
  menu.setItems(items);
  toolbarCreate.append(trigger, menu.element);

  const openMenu = (focusFirst) => {
    const rect = trigger.getBoundingClientRect();
    menu.open({ x: rect.left, y: rect.bottom + 4, focusFirst, restoreFocus: () => trigger });
  };
  trigger.addEventListener('click', (event) => (menu.isOpen() ? menu.close(false) : openMenu(event.detail === 0)));
  trigger.addEventListener('keydown', (event) => {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      if (!menu.isOpen()) openMenu(true);
    }
  });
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
