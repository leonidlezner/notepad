// Document type "feed": a composer on top and a list of entries below (ADR 0014). The text is JSON:
// { type: 'feed', version: 1, entries: [{ id, text, created_at }] }, newest first; no entries is stored as ''.
const MAX_LENGTH = 2000;
const COUNT_FROM = 200;

const newId = () => (crypto.randomUUID ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(36).slice(2)}`);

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

  const serialize = () => (entries.length === 0 ? '' : JSON.stringify({ type: 'feed', version: 1, entries }));

  function refreshComposer() {
    post.disabled = text.value.trim() === '';
    const left = MAX_LENGTH - text.value.length;
    count.hidden = left > COUNT_FROM;
    count.textContent = `${left} left`;
  }

  function render() {
    list.replaceChildren();
    for (const entry of entries) {
      const item = document.createElement('li');
      item.className = 'feed-entry';
      const foot = document.createElement('div');
      foot.className = 'feed-foot';
      const time = document.createElement('span');
      time.className = 'feed-time';
      time.textContent = formatTime(entry.created_at);
      foot.appendChild(time);
      if (!readOnly) {
        const del = document.createElement('button');
        del.type = 'button';
        del.className = 'feed-delete';
        del.setAttribute('aria-label', 'Delete entry');
        del.title = 'Delete entry';
        del.textContent = '\u00d7';
        del.addEventListener('click', () => removeEntry(entry.id));
        foot.appendChild(del);
      }
      const body = document.createElement('div');
      body.className = 'feed-text';
      body.textContent = entry.text;
      item.append(body, foot);
      list.appendChild(item);
    }
    empty.hidden = entries.length > 0;
    composer.hidden = readOnly;
  }

  function removeEntry(id) {
    if (readOnly || !confirm('Delete this entry?')) return;
    entries = entries.filter((e) => e.id !== id);
    render();
    host.onChange();
  }

  function submit() {
    const value = text.value.trim();
    if (readOnly || value === '') return;
    entries.unshift({ id: newId(), text: value.slice(0, MAX_LENGTH), created_at: new Date().toISOString() });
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
        submit();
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
          .map((e) => ({ id: String(e.id ?? newId()), text: e.text, created_at: String(e.created_at ?? '') }));
      }
      entries = parsed;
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
