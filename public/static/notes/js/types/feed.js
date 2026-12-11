// Document type "feed": a composer on top and a list of entries below (ADR 0014). The text is JSON:
// { type: 'feed', version: 1, entries: [{ id, text, created_at }] }, newest first; no entries is stored as ''.
import { api, setStatus } from '../api.js';
import { makeIcon } from '../icons.js';
import { renderMarkdown } from '../markdown.js';
import { youtubeId } from '../youtube.js';
import { createFeedEntries } from '../feed-entries.js';

const MAX_LENGTH = 2000; // the entry limit, also applied by feed-entries.js (here: the textarea maxlength)
const PREVIEW_WAIT_MS = 7000;
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const HTTP_URL = /^https?:\/\/\S+$/i;
const COUNT_FROM = 200;

function markdownNodes(source) {
  const wrap = document.createElement('div');
  wrap.innerHTML = DOMPurify.sanitize(renderMarkdown(source), { FORBID_TAGS: ['style'] });
  for (const node of [...wrap.childNodes]) {
    if (node.nodeType === Node.TEXT_NODE && node.textContent.trim() === '') node.remove();
  }
  for (const link of wrap.querySelectorAll('a')) {
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
  }
  return wrap;
}

// The first http(s) link of the rendered Markdown that is not inside code.
function firstLink(source) {
  for (const link of markdownNodes(source).querySelectorAll('a[href]')) {
    const href = link.getAttribute('href');
    if (HTTP_URL.test(href) && href.length <= 2048 && !link.closest('code, pre')) return href;
  }
  return null;
}

async function fetchPreview(url) {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), PREVIEW_WAIT_MS);
  try {
    const result = await api('POST', '/api/link-preview/', { url }, controller.signal);
    const data = result.ok ? result.data : null;
    if (!data || typeof data.title !== 'string' || data.title === '') return null;
    const text = (value, max) => (typeof value === 'string' ? value.slice(0, max) : '');
    const preview = { url, title: text(data.title, 200), description: text(data.description, 400), site: text(data.site, 200) };
    if (typeof data.image === 'string' && UUID.test(data.image)) preview.image = data.image;
    return preview;
  } finally {
    clearTimeout(timer);
  }
}

const validPreview = (p) => p && typeof p === 'object' && typeof p.url === 'string' && HTTP_URL.test(p.url) && typeof p.title === 'string' && p.title !== '';

function videoPlayer(id) {
  const box = document.createElement('div');
  box.className = 'feed-video';
  const frame = document.createElement('iframe');
  frame.src = `https://www.youtube-nocookie.com/embed/${id}`;
  frame.loading = 'lazy';
  frame.referrerPolicy = 'strict-origin-when-cross-origin';
  frame.setAttribute('allow', 'fullscreen; picture-in-picture');
  frame.setAttribute('allowfullscreen', '');
  frame.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation');
  frame.title = 'YouTube video player';
  box.appendChild(frame);
  return box;
}

function previewCard(preview) {
  const card = document.createElement('a');
  card.className = 'feed-preview';
  card.href = preview.url;
  card.target = '_blank';
  card.rel = 'noopener noreferrer';
  if (typeof preview.image === 'string' && UUID.test(preview.image)) {
    const image = document.createElement('img');
    image.className = 'feed-preview-image';
    image.loading = 'lazy';
    image.alt = '';
    image.src = `/api/link-preview/image/${preview.image}/`;
    card.appendChild(image);
  }
  const parts = [['feed-preview-site', preview.site], ['feed-preview-title', preview.title], ['feed-preview-desc', preview.description]];
  for (const [className, value] of parts) {
    if (typeof value !== 'string' || value === '') continue;
    const line = document.createElement('div');
    line.className = className;
    line.textContent = value;
    card.appendChild(line);
  }
  return card;
}

async function writeClipboard(value) {
  try {
    await navigator.clipboard.writeText(value);
    return true;
  } catch {
    return legacyCopy(value);
  }
}

// For pages without navigator.clipboard (plain http) or when it refuses.
function legacyCopy(value) {
  const area = document.createElement('textarea');
  area.value = value;
  area.setAttribute('readonly', '');
  area.style.cssText = 'position:fixed;top:0;left:0;opacity:0';
  document.body.appendChild(area);
  area.select();
  try {
    return document.execCommand('copy');
  } catch {
    return false;
  } finally {
    area.remove();
  }
}

function copyButton(entry) {
  const button = document.createElement('button');
  button.type = 'button';
  button.className = 'feed-copy';
  button.setAttribute('aria-label', 'Copy entry');
  button.title = 'Copy entry';
  button.appendChild(makeIcon('copy', '', 14));
  button.addEventListener('click', async () => {
    if (!(await writeClipboard(entry.text))) {
      setStatus('Could not copy', true);
      return;
    }
    setStatus('Copied');
    button.title = 'Copied';
    button.replaceChildren(makeIcon('check', '', 14));
    setTimeout(() => {
      button.title = 'Copy entry';
      button.replaceChildren(makeIcon('copy', '', 14));
    }, 1500);
  });
  return button;
}

const pad = (n) => String(n).padStart(2, '0');

function formatTime(iso) {
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '';
  const time = `${pad(date.getHours())}:${pad(date.getMinutes())}`;
  const days = Math.round((new Date().setHours(0, 0, 0, 0) - new Date(date).setHours(0, 0, 0, 0)) / 86400000);
  if (days === 0) return `Today ${time}`;
  if (days === 1) return `Yesterday ${time}`;
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${time}`;
}

export function createFeedType() {
  let host = null;
  let root = null;
  let composer = null;
  let text = null;
  let post = null;
  let count = null;
  let list = null;
  let empty = null;
  let items = new Map();
  let loading = false;

  const model = createFeedEntries({
    firstLink,
    fetchPreview,
    newId,
    now: () => new Date().toISOString(),
    onChange: (change) => {
      if (change.kind === 'document') host.onChange();
      else if (change.kind === 'busy') showBusy();
      else if (!loading) render();
    },
  });

  const entriesList = () => model.entries();
  const editingId = () => (model.editing() ? model.editing().id : null);

  function newId() {
    if (crypto.randomUUID) return crypto.randomUUID();
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
  }

  // The composer and the open editor follow the model's busy state.
  function showBusy() {
    const state = model.busy();
    if (state === 'posting') {
      post.textContent = 'Posting\u2026';
      text.readOnly = true;
    } else if (state === 'updating') {
      const update = list.querySelector('.feed-update');
      const area = list.querySelector('.feed-edit-text');
      if (update) {
        update.disabled = true;
        update.textContent = 'Updating\u2026';
      }
      if (area) area.readOnly = true;
    } else {
      post.textContent = 'Post';
      text.readOnly = false;
    }
    refreshComposer();
  }

  function refreshComposer() {
    post.disabled = model.busy() !== null || text.value.trim() === '';
    const left = MAX_LENGTH - text.value.length;
    count.hidden = left > COUNT_FROM;
    count.textContent = `${left} left`;
  }

  function entryButton(className, label, glyph, onClick) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = className;
    button.setAttribute('aria-label', label);
    button.title = label;
    button.textContent = glyph;
    button.addEventListener('click', onClick);
    return button;
  }

  function renderEditor(entry, item, foot) {
    const area = document.createElement('textarea');
    area.className = 'feed-edit-text';
    area.rows = 3;
    area.maxLength = MAX_LENGTH;
    area.setAttribute('aria-label', 'Edit entry text');
    area.value = model.editing() ? model.editing().draft : '';
    const editCount = document.createElement('span');
    editCount.className = 'feed-edit-count';
    const cancel = document.createElement('button');
    cancel.type = 'button';
    cancel.className = 'feed-cancel';
    cancel.textContent = 'Cancel';
    const update = document.createElement('button');
    update.type = 'button';
    update.className = 'feed-update';
    update.textContent = 'Update';
    const refresh = () => {
      model.input(area.value);
      update.disabled = area.value.trim() === '';
      const left = MAX_LENGTH - area.value.length;
      editCount.hidden = left > COUNT_FROM;
      editCount.textContent = `${left} left`;
    };
    area.addEventListener('input', refresh);
    area.addEventListener('keydown', (event) => {
      if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
        event.preventDefault();
        if (!update.disabled) void applyEdit();
      } else if (event.key === 'Escape') {
        event.preventDefault();
        stopEdit(entry.id);
      }
    });
    cancel.addEventListener('click', () => stopEdit(entry.id));
    update.addEventListener('click', () => void applyEdit());
    refresh();
    foot.append(editCount, cancel, update);
    item.insertBefore(area, foot);
    return area;
  }

  // Builds the list item of one entry; the editor, when open, is returned to be focused.
  function buildItem(entry) {
    const item = document.createElement('li');
    item.className = 'feed-entry';
    const foot = document.createElement('div');
    foot.className = 'feed-foot';
    const time = document.createElement('span');
    time.className = 'feed-time';
    time.textContent = formatTime(entry.created_at) + (entry.updated_at ? ' \u00b7 edited' : '');
    foot.appendChild(time);
    item.appendChild(foot);
    let editor = null;
    if (!model.readOnly() && entry.id === editingId()) {
      editor = renderEditor(entry, item, foot);
    } else {
      const body = document.createElement('div');
      body.className = 'feed-text';
      body.append(...markdownNodes(entry.text).childNodes);
      item.insertBefore(body, foot);
      const link = firstLink(entry.text);
      const video = link === null ? null : youtubeId(link);
      if (video !== null) item.insertBefore(videoPlayer(video), foot);
      else if (validPreview(entry.preview)) item.insertBefore(previewCard(entry.preview), foot);
      foot.appendChild(copyButton(entry));
      if (!model.readOnly()) {
        foot.append(
          entryButton('feed-edit', 'Edit entry', '\u270e', () => startEdit(entry.id)),
          entryButton('feed-delete', 'Delete entry', '\u00d7', () => removeEntry(entry.id)),
        );
      }
    }
    return { item, editor };
  }

  const signature = (entry) => JSON.stringify([entry.text, entry.updated_at ?? '', entry.preview ?? null, entry.created_at, model.readOnly() ? 'view-only' : entry.id === editingId() ? 'edit' : 'view']);

  // Items of unchanged entries are kept as they are and never moved, so a playing video is not reloaded.
  function render() {
    let toFocus = null;
    const next = new Map();
    for (const entry of entriesList()) {
      const sig = signature(entry);
      const kept = items.get(entry.id);
      if (kept && kept.sig === sig) {
        next.set(entry.id, kept);
        continue;
      }
      const built = buildItem(entry);
      if (built.editor) toFocus = built.editor;
      next.set(entry.id, { sig, item: built.item });
    }
    const wanted = new Set([...next.values()].map((v) => v.item));
    for (const node of [...list.children]) {
      if (!wanted.has(node)) node.remove();
    }
    [...next.values()].forEach(({ item }, index) => {
      if (list.children[index] !== item) list.insertBefore(item, list.children[index] ?? null);
    });
    items = next;
    empty.hidden = entriesList().length > 0;
    composer.hidden = model.readOnly();
    if (toFocus) {
      toFocus.focus();
      toFocus.setSelectionRange(toFocus.value.length, toFocus.value.length);
    }
  }

  function focusEditButton(id) {
    const index = entriesList().findIndex((e) => e.id === id);
    list.children[index]?.querySelector('.feed-edit')?.focus();
  }

  function startEdit(id) {
    model.startEdit(id);
  }

  function stopEdit(id) {
    model.stopEdit();
    focusEditButton(id);
  }

  async function applyEdit() {
    const id = editingId();
    const result = await model.applyEdit();
    if (result.ok || result.reason === 'unchanged') focusEditButton(id);
  }

  function removeEntry(id) {
    if (model.readOnly() || !confirm('Delete this entry?')) return;
    model.remove(id);
  }

  async function submit() {
    const result = await model.post(text.value);
    if (!result.ok) {
      if (result.reason === 'stale') refreshComposer();
      return;
    }
    text.value = '';
    refreshComposer();
    text.focus();
  }

  function mount(container, hostApi) {
    host = hostApi;
    root = document.createElement('div');
    root.id = 'feed';
    composer = document.createElement('div');
    composer.id = 'feed-composer';
    text = document.createElement('textarea');
    text.id = 'feed-text';
    text.rows = 3;
    text.maxLength = MAX_LENGTH;
    text.placeholder = "What's on your mind?";
    text.setAttribute('aria-label', 'New entry');
    const bar = document.createElement('div');
    bar.id = 'feed-bar';
    count = document.createElement('span');
    count.id = 'feed-count';
    count.hidden = true;
    post = document.createElement('button');
    post.id = 'feed-post';
    post.type = 'button';
    post.textContent = 'Post';
    post.disabled = true;
    bar.append(count, post);
    composer.append(text, bar);
    list = document.createElement('ul');
    list.id = 'feed-list';
    empty = document.createElement('p');
    empty.id = 'feed-empty';
    empty.textContent = 'No entries yet.';
    root.append(composer, list, empty);
    container.appendChild(root);

    text.addEventListener('input', refreshComposer);
    text.addEventListener('keydown', (event) => {
      if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
        event.preventDefault();
        void submit();
      }
    });
    post.addEventListener('click', submit);
  }

  return {
    id: 'feed',
    mount,
    toolbar: [],
    load(value) {
      // Nothing changes when the value cannot be parsed (the model throws first).
      loading = true;
      try {
        model.load(value);
      } finally {
        loading = false;
      }
      items = new Map();
      post.textContent = 'Post';
      text.readOnly = false;
      text.value = '';
      refreshComposer();
      render();
    },
    getValue: () => model.serialize(),
    setReadOnly(value) {
      model.setReadOnly(value);
      render();
    },
    focus() {
      if (!model.readOnly()) text.focus();
    },
    resize() {
      if (!model.readOnly()) text.focus();
    },
    download: () => ({ extension: 'json', mime: 'application/json', content: model.serialize() || '{"type":"feed","version":1,"entries":[]}' }),
  };
}

export default createFeedType();
