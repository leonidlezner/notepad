// Keeps the editor and the preview scrolled to the same place, in both directions.
// The first visible source line of the editor is the reference; the preview block that came from it is aligned to
// the top of the preview, interpolated inside long blocks. Without a block map the scroll percentage is used.
import { el, userId } from './state.js';
import { previewTopForLine, lineForPreviewTop, scrollFraction, scrollTopForFraction } from './scroll-map.js';

const storageKey = `notebook:${userId}:scroll-sync`;
const QUIET_MS = 150;

let editor = null;
let enabled = readEnabled();
let blocks = null;
let ignorePreviewUntil = 0;
const quiet = { editor: null, preview: null };

function readEnabled() {
  try {
    return localStorage.getItem(storageKey) !== '0';
  } catch {
    return true;
  }
}

function scrollerOf(pane) {
  return pane === 'editor' ? editor.scroller() : el.preview;
}

// Called after a programmatic scroll: the scroll event it causes must not be treated as the user scrolling.
function markQuiet(pane) {
  quiet[pane] = { value: scrollerOf(pane).scrollTop, until: performance.now() + QUIET_MS };
}

function isOwnEcho(pane) {
  const q = quiet[pane];
  if (q && performance.now() < q.until && Math.abs(scrollerOf(pane).scrollTop - q.value) <= 2) {
    quiet[pane] = null;
    return true;
  }
  return false;
}

function setScrollTop(pane, value) {
  const scroller = scrollerOf(pane);
  scroller.scrollTop = Math.min(Math.max(0, value), Math.max(0, scroller.scrollHeight - scroller.clientHeight));
  markQuiet(pane);
}

function previewBlocks() {
  if (blocks) return blocks;
  const base = el.preview.getBoundingClientRect().top - el.preview.scrollTop;
  blocks = [...el.preview.querySelectorAll(':scope > [data-line-start]')].map((node) => {
    const rect = node.getBoundingClientRect();
    return {
      startLine: Number(node.dataset.lineStart),
      endLine: Number(node.dataset.lineEnd),
      top: rect.top - base,
      height: rect.height,
    };
  });
  return blocks;
}

const atTop = (scroller) => scroller.scrollTop <= 0;
const atEnd = (scroller) => scroller.scrollHeight > scroller.clientHeight && scroller.scrollTop + scroller.clientHeight >= scroller.scrollHeight - 1;

function syncPreviewFromEditor() {
  const source = editor.scroller();
  const preview = el.preview;
  if (atTop(source)) return setScrollTop('preview', 0);
  if (atEnd(source)) return setScrollTop('preview', preview.scrollHeight);
  const target = previewTopForLine(editor.topLine(), previewBlocks());
  if (target !== null) return setScrollTop('preview', target);
  const fraction = scrollFraction(source.scrollTop, source.scrollHeight, source.clientHeight);
  return setScrollTop('preview', scrollTopForFraction(fraction, preview.scrollHeight, preview.clientHeight));
}

function syncEditorFromPreview() {
  const source = editor.scroller();
  const preview = el.preview;
  if (atTop(preview)) return setScrollTop('editor', 0);
  if (atEnd(preview)) return setScrollTop('editor', source.scrollHeight);
  const line = lineForPreviewTop(preview.scrollTop, previewBlocks());
  if (line !== null) {
    editor.scrollToLine(line);
    return markQuiet('editor');
  }
  const fraction = scrollFraction(preview.scrollTop, preview.scrollHeight, preview.clientHeight);
  return setScrollTop('editor', scrollTopForFraction(fraction, source.scrollHeight, source.clientHeight));
}

function onEditorScroll() {
  if (!enabled || isOwnEcho('editor')) return;
  syncPreviewFromEditor();
}

function onPreviewScroll() {
  if (!enabled || performance.now() < ignorePreviewUntil || isOwnEcho('preview')) return;
  syncEditorFromPreview();
}

function showState() {
  el.syncScroll.setAttribute('aria-pressed', enabled ? 'true' : 'false');
}

function setEnabled(value) {
  enabled = value;
  try {
    localStorage.setItem(storageKey, enabled ? '1' : '0');
  } catch { /* the choice just won't be remembered */ }
  showState();
  if (enabled) alignPreview();
}

// To be called right after the preview content was replaced: re-measure and put it back in line with the editor.
export function previewRendered() {
  blocks = null;
  ignorePreviewUntil = performance.now() + QUIET_MS;
  alignPreview();
}

export function alignPreview() {
  if (editor && enabled) syncPreviewFromEditor();
}

// A newly opened note starts at the top in both panes.
export function resetScroll() {
  if (!editor) return;
  blocks = null;
  ignorePreviewUntil = performance.now() + QUIET_MS;
  setScrollTop('editor', 0);
  setScrollTop('preview', 0);
}

export function initScrollSync(editorHandle) {
  editor = editorHandle;
  showState();
  editor.scroller().addEventListener('scroll', onEditorScroll, { passive: true });
  el.preview.addEventListener('scroll', onPreviewScroll, { passive: true });
  el.syncScroll.addEventListener('click', () => setEnabled(!enabled));
  new ResizeObserver(() => { blocks = null; }).observe(el.preview);
}
