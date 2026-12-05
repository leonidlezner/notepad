// Document type "markdown": the CodeMirror editor and the rendered preview as one unit, with its own view modes,
// scroll sync and divider. This file is the reference for the contract every document type module follows:
//   mount(container, host)  builds the content area once; `host` offers onChange() and refreshToolbar()
//   toolbar                 items for the toolbar slot (see toolbar.js)
//   load(text) / getValue() set and read the content as text; load() must not call host.onChange()
//   setReadOnly(bool), focus(), resize()
//   download()              { extension, mime, content } for the Download button
import { renderMarkdown } from '../markdown.js';
import { isCompact, onLayoutChange } from '../layout.js';
import { initScrollSync, previewRendered, resetScroll, isScrollSyncEnabled, toggleScrollSync } from '../scroll-sync.js';
import { initViewMode, viewMode, setMode } from '../view-mode.js';
import { initPaneDivider } from '../dividers.js';

let cm = null;
let preview = null;

function renderPreview() {
  preview.innerHTML = DOMPurify.sanitize(renderMarkdown(cm.getValue()), { FORBID_TAGS: ['style'] });
  previewRendered();
}

function mount(container, host) {
  const panes = document.createElement('div');
  panes.id = 'panes';
  const editorHost = document.createElement('div');
  editorHost.id = 'editor-host';
  const divider = document.createElement('div');
  divider.id = 'pane-divider';
  divider.setAttribute('role', 'separator');
  divider.setAttribute('aria-orientation', 'vertical');
  divider.setAttribute('aria-label', 'Resize editor and preview');
  divider.tabIndex = 0;
  preview = document.createElement('div');
  preview.id = 'preview';
  panes.append(editorHost, divider, preview);
  container.appendChild(panes);

  cm = window.NotebookEditor.create({
    parent: editorHost,
    onChange: () => {
      renderPreview();
      host.onChange();
    },
  });
  initScrollSync(cm, preview, host.refreshToolbar);
  initViewMode(panes, host.refreshToolbar);
  initPaneDivider({ panes, divider, editorHost });
  onLayoutChange(host.refreshToolbar);
}

const viewItem = (id, icon, label, mode) => ({
  id,
  icon,
  label,
  toggle: true,
  onClick: () => setMode(mode),
  state: () => ({ pressed: viewMode() === mode }),
});

export default {
  id: 'markdown',
  mount,
  toolbar: [
    { sep: true },
    {
      id: 'btn-scroll-sync',
      icon: 'scroll-sync',
      label: 'Sync scrolling',
      toggle: true,
      onClick: toggleScrollSync,
      state: () => ({ pressed: isScrollSyncEnabled(), disabled: isCompact() || viewMode() !== 'split' }),
    },
    { sep: true },
    viewItem('btn-view-editor', 'view-editor', 'Editor only', 'editor'),
    viewItem('btn-view-split', 'view-split', 'Editor and preview', 'split'),
    viewItem('btn-view-preview', 'view-preview', 'Preview only', 'preview'),
  ],
  load(text) {
    cm.setValue(text);
  },
  getValue: () => cm.getValue(),
  setReadOnly: (value) => cm.setReadOnly(value),
  focus: () => cm.focus(),
  // Called once the document is visible: the preview and the scroll positions need the final layout.
  resize() {
    renderPreview();
    resetScroll();
  },
  download: () => ({ extension: 'md', mime: 'text/markdown;charset=utf-8', content: cm.getValue() }),
};
