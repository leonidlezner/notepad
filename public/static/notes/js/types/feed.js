// Document type "feed": a composer on top and a list of entries below (ADR 0014). The text is JSON:
// { type: 'feed', version: 1, entries: [{ id, text, created_at }] }, newest first; no entries is stored as ''.
import { api, setStatus } from '../api.js';
import { makeIcon } from '../icons.js';
import { renderMarkdown } from '../markdown.js';
import { youtubeId } from '../youtube.js';

const MAX_LENGTH = 2000;
const PREVIEW_WAIT_MS = 7000;
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const HTTP_URL = /^https?:\/\/\S+$/i;
const COUNT_FROM = 200;

function newId() {
  if (crypto.randomUUID) return crypto.randomUUID();
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
}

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
  let entries = [];
  let readOnly = false;
  let editingId = null;
  let editDraft = '';
  let busy = false;
  let items = new Map();
  let generation = 0;

  const serialize = () => (entries.length === 0 ? '' : JSON.stringify({ type: 'feed', version: 1, entries }));

  function refreshComposer() {
    post.disabled = busy || text.value.trim() === '';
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
    area.value = editDraft;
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
      editDraft = area.value;
      update.disabled = area.value.trim() === '';
      const left = MAX_LENGTH - area.value.length;
      editCount.hidden = left > COUNT_FROM;
      editCount.textContent = `${left} left`;
    };
    area.addEventListener('input', refresh);
    area.addEventListener('keydown', (event) => {
      if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
        event.preventDefault();
        if (!update.disabled) void applyEdit(entry.id);
      } else if (event.key === 'Escape') {
        event.preventDefault();
        stopEdit(entry.id);
      }
    });
    cancel.addEventListener('click', () => stopEdit(entry.id));
    update.addEventListener('click', () => void applyEdit(entry.id));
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
    if (!readOnly && entry.id === editingId) {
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
      if (!readOnly) {
        foot.append(
          entryButton('feed-edit', 'Edit entry', '\u270e', () => startEdit(entry.id)),
          entryButton('feed-delete', 'Delete entry', '\u00d7', () => removeEntry(entry.id)),
        );
      }
    }
    return { item, editor };
  }

  const signature = (entry) => JSON.stringify([entry.text, entry.updated_at ?? '', entry.preview ?? null, entry.created_at, readOnly ? 'view-only' : entry.id === editingId ? 'edit' : 'view']);

  // Items of unchanged entries are kept as they are and never moved, so a playing video is not reloaded.
  function render() {
    let toFocus = null;
    const next = new Map();
    for (const entry of entries) {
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
    empty.hidden = entries.length > 0;
    composer.hidden = readOnly;
    if (toFocus) {
      toFocus.focus();
      toFocus.setSelectionRange(toFocus.value.length, toFocus.value.length);
    }
  }

  function startEdit(id) {
    const entry = entries.find((e) => e.id === id);
    if (readOnly || !entry) return;
    editingId = id;
    editDraft = entry.text;
    render();
  }

  function stopEdit(id) {
    editingId = null;
    render();
    const index = entries.findIndex((e) => e.id === id);
    list.children[index]?.querySelector('.feed-edit')?.focus();
  }

  async function applyEdit(id) {
    const entry = entries.find((e) => e.id === id);
    const value = editDraft.trim();
    if (busy || !entry || value === '') return;
    if (value === entry.text) {
      stopEdit(id);
      return;
    }
    const link = firstLink(value);
    const video = link !== null && youtubeId(link) !== null;
    let preview = !video && link !== null && entry.preview && entry.preview.url === link ? entry.preview : null;
    if (!video && link !== null && preview === null) {
      const mine = generation;
      const update = list.querySelector('.feed-update');
      const area = list.querySelector('.feed-edit-text');
      busy = true;
      update.disabled = true;
      update.textContent = 'Updating\u2026';
      area.readOnly = true;
      preview = await fetchPreview(link);
      busy = false;
      if (mine !== generation || editingId !== id) return;
    }
    entry.text = value.slice(0, MAX_LENGTH);
    entry.updated_at = new Date().toISOString();
    if (preview) entry.preview = preview;
    else delete entry.preview;
    stopEdit(id);
    host.onChange();
  }

  function removeEntry(id) {
    if (readOnly || !confirm('Delete this entry?')) return;
    if (id === editingId) editingId = null;
    entries = entries.filter((e) => e.id !== id);
    render();
    host.onChange();
  }

  async function submit() {
    const value = text.value.trim();
    if (readOnly || busy || value === '') return;
    const link = firstLink(value);
    let preview = null;
    if (link !== null && youtubeId(link) === null) {
      const mine = generation;
      busy = true;
      post.textContent = 'Posting\u2026';
      text.readOnly = true;
      refreshComposer();
      preview = await fetchPreview(link);
      busy = false;
      post.textContent = 'Post';
      text.readOnly = false;
      if (mine !== generation) {
        refreshComposer();
        return;
      }
    }
    const entry = { id: newId(), text: value.slice(0, MAX_LENGTH), created_at: new Date().toISOString() };
    if (preview) entry.preview = preview;
    entries.unshift(entry);
    text.value = '';
    refreshComposer();
    render();
    text.focus();
    host.onChange();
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
      let parsed = [];
      if (value !== '') {
        const data = JSON.parse(value);
        if (!data || data.type !== 'feed' || !Array.isArray(data.entries)) throw new Error('not a feed');
        parsed = data.entries
          .filter((e) => e && typeof e.text === 'string')
          .map((e) => {
            const entry = { id: String(e.id ?? newId()), text: e.text, created_at: String(e.created_at ?? '') };
            if (e.updated_at) entry.updated_at = String(e.updated_at);
            if (e.preview && typeof e.preview === 'object') entry.preview = e.preview;
            return entry;
          });
      }
      entries = parsed;
      items = new Map();
      editingId = null;
      generation += 1;
      busy = false;
      post.textContent = 'Post';
      text.readOnly = false;
      text.value = '';
      refreshComposer();
      render();
    },
    getValue: serialize,
    setReadOnly(value) {
      readOnly = value;
      render();
    },
    focus() {
      if (!readOnly) text.focus();
    },
    resize() {
      if (!readOnly) text.focus();
    },
    download: () => ({ extension: 'json', mime: 'application/json', content: serialize() || '{"type":"feed","version":1,"entries":[]}' }),
  };
}

export default createFeedType();
