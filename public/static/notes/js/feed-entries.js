// The entries of a feed document and the rules around them: parse and serialize the stored JSON (ADR 0014), post and
// edit an entry (trimmed, limited to 2000 characters), the edit session, the busy state while a link preview is fetched,
// and dropping an answer that arrives after the feed was reloaded. Pure: it imports only the pure youtube helper and
// talks to the world through the ports, so it runs under node with fakes.
//
// Ports: firstLink(text) -> the first http(s) link of the rendered Markdown that is not inside code, or null;
// fetchPreview(url) -> a preview object or null (never throws); newId(); now() -> an ISO time string;
// onChange({ kind: 'entries' | 'editing' | 'busy' | 'document' }). 'document' means the stored value changed (the host
// saves); the others tell the view what to redraw.
import { youtubeId } from './youtube.js';

const MAX_LENGTH = 2000;

export function createFeedEntries({ firstLink, fetchPreview, newId, now, onChange }) {
  let entries = [];
  let session = null; // { id, draft }
  let busy = null; // 'posting' | 'updating' | null
  let readOnly = false;
  let generation = 0; // changes on load, so an answer for an older feed is dropped

  const find = (id) => entries.find((e) => e.id === id);

  function setBusy(value) {
    if (busy === value) return;
    busy = value;
    onChange({ kind: 'busy' });
  }

  function parse(value) {
    if (value === '') return [];
    const data = JSON.parse(value);
    if (!data || data.type !== 'feed' || !Array.isArray(data.entries)) throw new Error('not a feed');
    return data.entries
      .filter((e) => e && typeof e.text === 'string')
      .map((e) => {
        const entry = { id: String(e.id ?? newId()), text: e.text, created_at: String(e.created_at ?? '') };
        if (e.updated_at) entry.updated_at = String(e.updated_at);
        if (e.preview && typeof e.preview === 'object') entry.preview = e.preview;
        return entry;
      });
  }

  function load(value) {
    const parsed = parse(value);
    const hadSession = session !== null;
    const wasBusy = busy !== null;
    entries = parsed;
    session = null;
    busy = null;
    generation += 1;
    onChange({ kind: 'entries' });
    if (hadSession) onChange({ kind: 'editing' });
    if (wasBusy) onChange({ kind: 'busy' });
  }

  async function post(text) {
    if (readOnly) return { ok: false, reason: 'readonly' };
    if (busy) return { ok: false, reason: 'busy' };
    const value = text.trim();
    if (value === '') return { ok: false, reason: 'empty' };
    const link = firstLink(value);
    let preview = null;
    if (link !== null && youtubeId(link) === null) {
      const mine = generation;
      setBusy('posting');
      preview = await fetchPreview(link);
      setBusy(null);
      if (mine !== generation) return { ok: false, reason: 'stale' };
    }
    const entry = { id: newId(), text: value.slice(0, MAX_LENGTH), created_at: now() };
    if (preview) entry.preview = preview;
    entries.unshift(entry);
    onChange({ kind: 'entries' });
    onChange({ kind: 'document' });
    return { ok: true };
  }

  function startEdit(id) {
    if (readOnly) return { ok: false, reason: 'readonly' };
    const entry = find(id);
    if (!entry) return { ok: false, reason: 'none' };
    session = { id, draft: entry.text };
    onChange({ kind: 'editing' });
    return { ok: true };
  }

  function endSession() {
    session = null;
    onChange({ kind: 'editing' });
  }

  async function applyEdit() {
    if (busy) return { ok: false, reason: 'busy' };
    const entry = session ? find(session.id) : null;
    if (!entry) return { ok: false, reason: 'none' };
    const id = entry.id;
    const value = session.draft.trim();
    if (value === '') return { ok: false, reason: 'empty' };
    if (value === entry.text) {
      endSession();
      return { ok: false, reason: 'unchanged' };
    }
    const link = firstLink(value);
    const video = link !== null && youtubeId(link) !== null;
    let preview = !video && link !== null && entry.preview && entry.preview.url === link ? entry.preview : null;
    if (!video && link !== null && preview === null) {
      const mine = generation;
      setBusy('updating');
      preview = await fetchPreview(link);
      setBusy(null);
      if (mine !== generation || !session || session.id !== id) return { ok: false, reason: 'stale' };
    }
    entry.text = value.slice(0, MAX_LENGTH);
    entry.updated_at = now();
    if (preview) entry.preview = preview;
    else delete entry.preview;
    onChange({ kind: 'entries' });
    endSession();
    onChange({ kind: 'document' });
    return { ok: true };
  }

  function remove(id) {
    if (readOnly) return { ok: false, reason: 'readonly' };
    if (!find(id)) return { ok: false, reason: 'none' };
    const wasEdited = session !== null && session.id === id;
    if (wasEdited) session = null;
    entries = entries.filter((e) => e.id !== id);
    onChange({ kind: 'entries' });
    if (wasEdited) onChange({ kind: 'editing' });
    onChange({ kind: 'document' });
    return { ok: true };
  }

  return {
    entries: () => entries,
    editing: () => (session ? { ...session } : null),
    busy: () => busy,
    readOnly: () => readOnly,
    serialize: () => (entries.length === 0 ? '' : JSON.stringify({ type: 'feed', version: 1, entries })),
    load,
    post,
    startEdit,
    input(value) {
      if (session) session.draft = value;
    },
    stopEdit() {
      if (session) endSession();
    },
    applyEdit,
    remove,
    setReadOnly(value) {
      readOnly = value;
    },
  };
}
