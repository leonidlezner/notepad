// Document type "markdown": the CodeMirror editor and the rendered preview as one unit, with its own view modes,
// scroll sync and divider. This file is the reference for the contract every document type module follows:
//   mount(container, host)  builds the content area once; `host` offers onChange() and refreshToolbar()
//   toolbar                 items for the toolbar slot (see toolbar.js)
//   load(text) / getValue() set and read the content as text; load() must not call host.onChange()
//   setReadOnly(bool), focus(), resize()
//   download()              { extension, mime, content } for the Download button
import { renderMarkdown } from '../markdown.js';
import { isCompact, onLayoutChange } from '../layout.js';
import { createScrollSync } from '../scroll-sync.js';
import { createViewMode } from '../view-mode.js';
import { initPaneDivider } from '../dividers.js';

// One instance per mounted editor (the registry mounts one per page today).
export function createMarkdownType() {
  let cm = null;
  let preview = null;
  let sync = null;
  let views = null;
  let readOnly = false;

  function renderPreview() {
    preview.innerHTML = DOMPurify.sanitize(renderMarkdown(cm.getValue()), { FORBID_TAGS: ['style'] });
    sync.previewRendered();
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
    sync = createScrollSync(cm, preview, host.refreshToolbar);
    views = createViewMode(panes, host.refreshToolbar);
    initPaneDivider({ panes, divider, editorHost });
    onLayoutChange(host.refreshToolbar);
  }

  const viewItem = (id, icon, label, mode) => ({
    id,
    icon,
    label,
    toggle: true,
    onClick: () => views.setMode(mode),
    state: () => ({ pressed: views.viewMode() === mode }),
  });

  return {
    id: 'markdown',
    mount,
    toolbar: [
      { sep: true },
      {
        id: 'btn-scroll-sync',
        icon: 'scroll-sync',
        label: 'Sync scrolling',
        toggle: true,
        onClick: () => sync.toggle(),
        state: () => ({ pressed: sync.isEnabled(), disabled: isCompact() || views.viewMode() !== 'split' }),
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
    setReadOnly(value) {
      readOnly = value;
      cm.setReadOnly(value);
    },
    focus: () => cm.focus(),
    // Called once the document is visible: the preview and the scroll positions need the final layout.
    resize() {
      renderPreview();
      sync.reset();
      // An empty note in Preview only would show a blank page nobody can type in.
      if (!readOnly && cm.getValue() === '' && views.viewMode() === 'preview') views.setMode(isCompact() ? 'editor' : 'split');
    },
    download: () => ({ extension: 'md', mime: 'text/markdown;charset=utf-8', content: cm.getValue() }),
  };
}

export default createMarkdownType();
