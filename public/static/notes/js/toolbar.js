// Toolbar parts that depend on the document types: the create menu (one entry per creatable type, plus New folder) and the type slot.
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

function makeMenuItem(id, iconName, label) {
  const item = document.createElement('button');
  item.id = id;
  item.type = 'button';
  item.setAttribute('role', 'menuitem');
  item.tabIndex = -1;
  item.appendChild(makeIcon(iconName, '', 18));
  const text = document.createElement('span');
  text.textContent = label;
  item.appendChild(text);
  return item;
}

export function initCreateMenu(onCreate, onCreateFolder) {
  const trigger = makeButton('btn-new', 'plus', 'New');
  trigger.setAttribute('aria-haspopup', 'menu');
  trigger.setAttribute('aria-expanded', 'false');
  trigger.setAttribute('aria-controls', 'create-menu');
  const menu = document.createElement('div');
  menu.id = 'create-menu';
  menu.setAttribute('role', 'menu');
  menu.setAttribute('aria-label', 'New');
  menu.hidden = true;

  const items = [];
  const add = (item, action) => {
    item.addEventListener('click', () => {
      close(false);
      action();
    });
    menu.appendChild(item);
    items.push(item);
  };
  for (const [type, info] of Object.entries(TYPES)) {
    if (info.creatable) add(makeMenuItem(info.createId, info.createIcon, info.createLabel), () => onCreate(type));
  }
  const separator = document.createElement('div');
  separator.className = 'menu-separator';
  separator.setAttribute('role', 'separator');
  menu.appendChild(separator);
  add(makeMenuItem('btn-new-folder', 'new-folder', 'New folder'), onCreateFolder);
  el.toolbarCreate.append(trigger, menu);

  const isOpen = () => !menu.hidden;

  function open(focusFirst) {
    const rect = trigger.getBoundingClientRect();
    menu.hidden = false;
    const left = Math.max(4, Math.min(rect.left, window.innerWidth - menu.offsetWidth - 4));
    menu.style.left = `${left}px`;
    menu.style.top = `${rect.bottom + 4}px`;
    trigger.setAttribute('aria-expanded', 'true');
    if (focusFirst) items[0].focus();
  }

  function close(refocus) {
    if (!isOpen()) return;
    menu.hidden = true;
    trigger.setAttribute('aria-expanded', 'false');
    if (refocus) trigger.focus();
  }

  trigger.addEventListener('click', (event) => (isOpen() ? close(false) : open(event.detail === 0)));
  trigger.addEventListener('keydown', (event) => {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      if (!isOpen()) open(true);
    }
  });

  menu.addEventListener('keydown', (event) => {
    const index = items.indexOf(document.activeElement);
    const last = items.length - 1;
    const targets = { ArrowDown: (index + 1) % items.length, ArrowUp: (index - 1 + items.length) % items.length, Home: 0, End: last };
    if (event.key === 'Tab') {
      close(false);
      return;
    }
    const next = targets[event.key];
    if (next === undefined) return;
    event.preventDefault();
    items[next].focus();
  });

  // Capture phase, so Escape only closes the menu and does not reach the tree-selection handler.
  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape' || !isOpen()) return;
    event.stopImmediatePropagation();
    close(true);
  }, true);
  document.addEventListener('click', (event) => {
    if (isOpen() && !event.target.closest('#toolbar-create')) close(false);
  });
  el.toolbar.addEventListener('scroll', () => close(false));
  window.addEventListener('resize', () => close(false));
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
