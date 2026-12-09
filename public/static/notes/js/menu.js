// A popup menu shared by the create menu and the tree's context menu: fixed position, keyboard navigation,
// closing on outside click, Escape, Tab, scroll and resize.
import { makeIcon } from './icons.js';

function makeItem(item) {
  const button = document.createElement('button');
  button.id = item.id;
  button.type = 'button';
  button.className = item.danger ? 'menu-item danger' : 'menu-item';
  button.setAttribute('role', 'menuitem');
  button.tabIndex = -1;
  button.appendChild(makeIcon(item.icon, '', 18));
  const text = document.createElement('span');
  text.textContent = item.label;
  button.appendChild(text);
  return button;
}

// items: { id, icon, label, danger?, onSelect() } or { sep: true }.
// options: { id, label, ignore?(target) -> true for clicks that must not close the menu, onOpen?(), onClose?() }.
export function createMenu({ id, label, ignore, onOpen, onClose }) {
  const menu = document.createElement('div');
  menu.id = id;
  menu.className = 'menu';
  menu.setAttribute('role', 'menu');
  menu.setAttribute('aria-label', label);
  menu.hidden = true;
  let buttons = [];
  let restoreFocus = null;

  const isOpen = () => !menu.hidden;

  function close(refocus) {
    if (!isOpen()) return;
    menu.hidden = true;
    if (onClose) onClose();
    const target = refocus && restoreFocus ? restoreFocus() : null;
    restoreFocus = null;
    if (target) target.focus();
  }

  function setItems(items) {
    menu.replaceChildren();
    buttons = [];
    for (const item of items) {
      if (item.sep) {
        const separator = document.createElement('div');
        separator.className = 'menu-separator';
        separator.setAttribute('role', 'separator');
        menu.appendChild(separator);
        continue;
      }
      const button = makeItem(item);
      button.addEventListener('click', () => {
        close(false);
        item.onSelect();
      });
      menu.appendChild(button);
      buttons.push(button);
    }
  }

  // Opens with its top-left corner at (x, y), moved inside the viewport if needed. restoreFocus() returns the
  // element that gets the focus back when the menu is closed with Escape.
  function open({ x, y, focusFirst, restoreFocus: restore }) {
    restoreFocus = restore || null;
    menu.hidden = false;
    const left = Math.max(4, Math.min(x, window.innerWidth - menu.offsetWidth - 4));
    const top = Math.max(4, Math.min(y, window.innerHeight - menu.offsetHeight - 4));
    menu.style.left = `${left}px`;
    menu.style.top = `${top}px`;
    if (onOpen) onOpen();
    if (focusFirst && buttons.length) buttons[0].focus();
  }

  menu.addEventListener('keydown', (event) => {
    const index = buttons.indexOf(document.activeElement);
    const last = buttons.length - 1;
    const targets = { ArrowDown: (index + 1) % buttons.length, ArrowUp: (index - 1 + buttons.length) % buttons.length, Home: 0, End: last };
    const next = targets[event.key];
    if (next === undefined) return;
    event.preventDefault();
    buttons[next].focus();
  });

  // Capture phase: Escape only closes the menu and does not reach the tree-selection handler.
  document.addEventListener('keydown', (event) => {
    if (!isOpen()) return;
    if (event.key === 'Escape') {
      event.stopImmediatePropagation();
      close(true);
    } else if (event.key === 'Tab') {
      close(false);
    }
  }, true);
  document.addEventListener('click', (event) => {
    if (isOpen() && !menu.contains(event.target) && !(ignore && ignore(event.target))) close(false);
  });
  // A new context menu elsewhere (opened by a later handler) replaces this one.
  document.addEventListener('contextmenu', () => close(false), true);
  document.addEventListener('scroll', (event) => {
    if (!menu.contains(event.target)) close(false);
  }, true);
  window.addEventListener('resize', () => close(false));

  return { element: menu, setItems, open, close, isOpen };
}
