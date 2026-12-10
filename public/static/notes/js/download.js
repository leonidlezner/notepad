import { el } from './state.js';
import { doc } from './document.js';
import { activeDownload } from './type-host.js';

// A title that already ends in a short extension (report.txt) is used as the file name.
const HAS_EXTENSION = /[^.]\.[A-Za-z0-9]{1,5}$/;
const RESERVED_NAMES = /^(con|prn|aux|nul|com[1-9]|lpt[1-9])$/i;

function trimDots(text, leading = true) {
  let start = 0;
  let end = text.length;
  if (leading) {
    while (start < end && text[start] === '.') start += 1;
  }
  while (end > start && text[end - 1] === '.') end -= 1;
  return text.slice(start, end);
}

export function fileNameFor(title, extension = 'md') {
  let name = title
    // Control characters are removed on purpose.
    // eslint-disable-next-line no-control-regex
    .replace(/[/\\:*?"<>|\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/g, '')
    .replace(/\s+/g, ' ')
    .trim();
  name = trimDots(name).trim();
  name = trimDots(name.slice(0, 100).trim(), false);
  if (!name) name = 'Untitled';
  if (RESERVED_NAMES.test(name.split('.')[0])) name = `_${name}`;
  const own = name.toLowerCase().endsWith(`.${extension.toLowerCase()}`);
  return own || HAS_EXTENSION.test(name) ? name : `${name}.${extension}`;
}

export function downloadNote() {
  const file = doc.current() && activeDownload();
  if (!file) return;
  const blob = new Blob([file.content], { type: file.mime });
  const link = document.createElement('a');
  link.href = URL.createObjectURL(blob);
  link.download = fileNameFor(el.title.value, file.extension);
  document.body.appendChild(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(link.href), 1000);
}
