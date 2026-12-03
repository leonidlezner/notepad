import { el, state } from './state.js';
import { body } from './editor.js';

// A title that already ends in a short extension (report.txt) is used as the file name.
const HAS_EXTENSION = /[^.]\.[A-Za-z0-9]{1,5}$/;
const RESERVED_NAMES = /^(con|prn|aux|nul|com[1-9]|lpt[1-9])$/i;

export function fileNameFor(title) {
  let name = title
    .replace(/[\/\\:*?"<>|\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/g, '')
    .replace(/\s+/g, ' ')
    .trim()
    .replace(/^\.+|\.+$/g, '')
    .trim();
  name = name.slice(0, 100).trim().replace(/\.+$/, '');
  if (!name) name = 'Untitled';
  if (RESERVED_NAMES.test(name.split('.')[0])) name = `_${name}`;
  return HAS_EXTENSION.test(name) ? name : `${name}.md`;
}

export function downloadNote() {
  if (!state.current) return;
  const blob = new Blob([body.value], { type: 'text/markdown;charset=utf-8' });
  const link = document.createElement('a');
  link.href = URL.createObjectURL(blob);
  link.download = fileNameFor(el.title.value);
  document.body.appendChild(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(link.href), 1000);
}
