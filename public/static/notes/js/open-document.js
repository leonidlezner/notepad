// The lifecycle of the document in the editor: opening (also from the bin), closing, editing, the autosaved draft, saving
// with the conflict dialog and the discard prompt. Pure: it imports nothing and talks to the world only through the
// ports below, so it runs under node with fakes.
//
// Ports: api(method, url, data) -> { status, ok, data }; drafts { read, write, remove }; confirm(message); status(message,
// isError); label(type); editor { prepare(type), mount(record, body), title(), setTitle(v), content(), setReadOnly(b),
// show(b) }; schedule(fn, ms), cancel(handle), now(); onChange(change).
//
// Changes (read isDirty() / isSaving() for the details): { kind: 'opened', id, nav, binned } | { kind: 'closed', id } |
// { kind: 'dirty' } (only when isDirty() flips) | { kind: 'saving' } | { kind: 'saved' } | { kind: 'failed', id, reason, during: 'open' | 'save' }.
const AUTOSAVE_MS = 300;

export function createOpenDocument({ api, drafts, confirm, status, label, editor, schedule, cancel, now, onChange }) {
  let current = null; // { id, type, loadedAt, savedTitle, savedBody, binned }
  let request = 0; // every open takes a number; an answer for an older number is dropped
  let saving = false;
  let reportedDirty = false;
  let autosave = null;

  const stale = { ok: false, reason: 'stale' };

  function isDirty() {
    return !!current && (editor.title() !== current.savedTitle || editor.content() !== current.savedBody);
  }

  function reportDirty() {
    const dirty = isDirty();
    if (dirty === reportedDirty) return;
    reportedDirty = dirty;
    onChange({ kind: 'dirty' });
  }

  function cancelAutosave() {
    if (autosave !== null) cancel(autosave);
    autosave = null;
  }

  function flushDraft() {
    cancelAutosave();
    if (!current) return { ok: true };
    if (isDirty()) {
      drafts.write(current.id, { title: editor.title(), body: editor.content(), base: current.loadedAt, savedAt: now() });
    } else {
      drafts.remove(current.id);
    }
    return { ok: true };
  }

  // The unsaved draft of a note, when it is newer and different and the user wants it back; otherwise the saved version.
  function fieldsWithDraft(note) {
    const saved = { title: note.title, body: note.body, loadedAt: note.updated_at };
    const draft = drafts.read(note.id);
    if (!draft) return saved;
    const differs = draft.title !== note.title || draft.body !== note.body;
    const newer = draft.base === note.updated_at || draft.savedAt > Date.parse(note.updated_at);
    if (differs && newer) {
      const when = new Date(draft.savedAt).toLocaleString();
      if (confirm(`A newer unsaved version of this note was found in this browser (edited ${when}).\n\nOK: restore it\nCancel: use the saved version`)) {
        return { title: draft.title, body: draft.body, loadedAt: draft.base };
      }
    }
    drafts.remove(note.id);
    return saved;
  }

  // Shows the note in the editor. The saved body is taken in the type module's canonical form, so a module that
  // rewrites its content on load does not show the document as changed. Returns false, leaving everything as it was,
  // when the type module cannot load the body.
  function show(record, note, fields) {
    let canonical;
    try {
      canonical = editor.mount(record, note.body);
    } catch {
      status(`Could not open this ${label(note.type)}`, true);
      return false;
    }
    current = { id: note.id, type: note.type, loadedAt: fields.loadedAt, savedTitle: note.title, savedBody: canonical, binned: !!note.deleted_at };
    if (fields.body !== note.body) {
      try {
        editor.mount(record, fields.body);
      } catch {
        drafts.remove(note.id);
        fields = { title: note.title, body: note.body, loadedAt: note.updated_at };
        current.loadedAt = fields.loadedAt;
        status('Could not restore the unsaved draft', true);
      }
    }
    editor.setReadOnly(!!note.deleted_at);
    editor.setTitle(fields.title);
    editor.show(true);
    return true;
  }

  function opened(nav) {
    reportDirty();
    onChange({ kind: 'opened', id: current.id, nav, binned: current.binned });
    return { ok: true };
  }

  async function loadBinned(id, nav, number) {
    if (current && current.id === id && current.binned) return { ok: true };
    const result = await api('GET', `/api/bin/notes/${id}/`);
    if (number !== request) return stale;
    if (!result.ok) return { ok: false, reason: result.status === 404 ? 'missing' : 'failed' };
    const note = result.data;
    const record = await editor.prepare(note.type);
    if (number !== request) return stale;
    if (!record) return { ok: false, reason: 'type' };
    flushDraft();
    if (!show(record, note, { title: note.title, body: note.body, loadedAt: note.updated_at })) return { ok: false, reason: 'type' };
    return opened(nav);
  }

  async function open(id, { nav = 'push' } = {}) {
    const number = ++request;
    if (current && current.id === id && !current.binned) return { ok: true };
    const result = await api('GET', `/api/notes/${id}/`);
    if (number !== request) return stale;
    if (!result.ok) {
      flushDraft();
      if (result.status === 404) {
        const binned = await loadBinned(id, nav, number);
        if (binned.ok || binned.reason === 'stale') return binned;
      }
      if (number !== request) return stale;
      const missing = result.status === 404;
      status(missing ? 'Note not found' : 'Could not open the note', true);
      const reason = missing ? 'missing' : 'failed';
      onChange({ kind: 'failed', id, reason, during: 'open' });
      return { ok: false, reason };
    }
    const note = result.data;
    const record = await editor.prepare(note.type);
    if (number !== request) return stale;
    if (!record || !show(record, note, fieldsWithDraft(note))) {
      onChange({ kind: 'failed', id, reason: 'type', during: 'open' });
      return { ok: false, reason: 'type' };
    }
    return opened(nav);
  }

  function openBinned(id, { nav = 'push' } = {}) {
    return loadBinned(id, nav, ++request);
  }

  function close() {
    request++;
    cancelAutosave();
    const was = current;
    current = null;
    editor.setReadOnly(false);
    editor.show(false);
    reportDirty();
    if (was) onChange({ kind: 'closed', id: was.id });
    return { ok: true };
  }

  function confirmDiscard() {
    if (!current || !isDirty()) return { ok: true };
    if (!confirm(`The note "${current.savedTitle}" has unsaved changes. They will be lost, including the autosaved copy in this browser.\n\nContinue without saving?`)) {
      return { ok: false, reason: 'cancelled' };
    }
    cancelAutosave();
    drafts.remove(current.id);
    return { ok: true };
  }

  // The title or the content changed in the editor.
  function edited() {
    if (!current) return { ok: false, reason: 'none' };
    if (!isDirty()) flushDraft();
    reportDirty();
    cancelAutosave();
    autosave = schedule(() => {
      autosave = null;
      flushDraft();
    }, AUTOSAVE_MS);
    return { ok: true };
  }

  async function save({ force = false } = {}) {
    const c = current;
    if (!c) return { ok: false, reason: 'none' };
    if (saving) return { ok: false, reason: 'saving' };
    if (!force && !isDirty()) return { ok: false, reason: 'clean' };
    flushDraft();
    const sent = { title: editor.title(), body: editor.content() };
    saving = true;
    onChange({ kind: 'saving' });
    let result;
    try {
      result = await api('PUT', `/api/notes/${c.id}/`, { ...sent, updated_at: c.loadedAt, force });
    } finally {
      saving = false;
      onChange({ kind: 'saving' });
    }
    if (current !== c) return stale;

    if (result.status === 409) {
      if (confirm('This note was changed on the server (another tab or device) after you opened it.\n\nOK: overwrite the server version with yours\nCancel: keep editing without saving')) {
        return save({ force: true });
      }
      status('Not saved: the note changed on the server', true);
      onChange({ kind: 'failed', id: c.id, reason: 'conflict', during: 'save' });
      return { ok: false, reason: 'conflict' };
    }
    if (!result.ok) {
      status('Save failed', true);
      onChange({ kind: 'failed', id: c.id, reason: 'failed', during: 'save' });
      return { ok: false, reason: 'failed' };
    }
    const note = result.data;
    c.loadedAt = note.updated_at;
    c.savedTitle = note.title;
    c.savedBody = note.body;
    if (editor.title() === sent.title) editor.setTitle(note.title);
    flushDraft();
    status('Saved', false);
    reportDirty();
    onChange({ kind: 'saved' });
    return { ok: true };
  }

  return {
    current: () => (current ? { id: current.id, type: current.type, binned: current.binned, savedTitle: current.savedTitle } : null),
    isDirty,
    isSaving: () => saving,
    open,
    openBinned,
    close,
    save,
    edited,
    flushDraft,
    confirmDiscard,
    cancelPending() {
      request++;
      return { ok: true };
    },
  };
}
