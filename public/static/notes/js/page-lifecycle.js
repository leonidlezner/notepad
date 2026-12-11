// What happens between opening the page and leaving it: the first load (restoring the stored view and the note from the
// URL), later reloads, browser back and forward, closing the tab and logging out, plus saving the view. Pure: it imports
// nothing and talks to the world only through the ports, so it runs under node with fakes (the real model and
// selection can be injected).
//
// Ports: api(method, url) -> { status, ok, data }; status(message, isError); confirm(message); bin.load();
// model, selection (the tree-model.js and tree-selection.js instances); doc { current(), open(id, options), close(),
// cancelPending(), confirmDiscard(), flushDraft() }; drafts { ids(), liveIds(), remove(id), removeOrphans() };
// view { read(), write(view), clear() } (the open note and selection, per tab); expanded { read(), write(ids) };
// url { noteId(), arrivedAt(), undoMove(delta) }.
export function createPageLifecycle({ api, status, confirm, bin, model, selection, doc, drafts, view, expanded, url }) {
  let restored = false; // the first load has been restored; a failed first load stays "first"
  let loggingOut = false;

  // Saves the open note, the selection and the expanded folders. Silent until the first restore (an earlier save would
  // overwrite the stored view before it is read) and once logging out has started.
  function persist() {
    if (!restored || loggingOut) return;
    const snapshot = selection.snapshot();
    const open = doc.current();
    const note = open ? open.id : null;
    if (!snapshot.selection.length && !note) view.clear();
    else view.write({ selection: snapshot.selection, anchor: snapshot.anchor, note });
    expanded.write(snapshot.expanded);
  }

  // Puts back the stored view; the note in the URL wins over the stored note. Returns the id of the note to open: a note
  // the model does not know is not selected, but a URL note is still opened (it may be in the bin, or not found).
  function restore(stored, storedExpanded) {
    const noteIds = new Set(model.notes().map((n) => n.id));
    const list = (value) => (Array.isArray(value) ? value : []);
    const storedNote = typeof stored.note === 'string' && noteIds.has(stored.note) ? stored.note : null;
    const urlNote = url.noteId();
    const noteId = urlNote ? (noteIds.has(urlNote) ? urlNote : null) : storedNote;
    const item = noteId ? { type: 'note', id: noteId } : null;
    selection.restore({
      selection: item ? [item] : list(stored.selection),
      anchor: item || stored.anchor,
      expanded: storedExpanded,
    });
    return noteId || urlNote;
  }

  async function load() {
    const first = !restored;
    // The stored view is read before anything is loaded, so nothing can overwrite it.
    const stored = first ? view.read() || {} : null;
    const storedExpanded = first ? expanded.read() : null;
    const result = await api('GET', '/api/tree/');
    if (!result.ok) {
      status('Could not load notes', true);
      return { ok: false };
    }
    await bin.load();
    model.load(result.data);
    drafts.removeOrphans();
    if (!first) return { ok: true };
    const noteId = restore(stored, storedExpanded);
    restored = true;
    persist();
    if (noteId) await doc.open(noteId, { nav: 'replace' });
    return { ok: true };
  }

  // Browser back or forward: the URL moved, bring the open document along (or refuse and go back).
  async function navigate() {
    doc.cancelPending();
    const moved = url.arrivedAt();
    const id = url.noteId();
    const open = doc.current();
    if (id === (open ? open.id : null)) return { action: 'none' };
    if (!doc.confirmDiscard().ok) {
      url.undoMove(moved);
      return { action: 'refused' };
    }
    if (!id) {
      doc.close();
      return { action: 'closed' };
    }
    await doc.open(id, { nav: 'none' });
    return { action: 'opened' };
  }

  // The tab is being closed or reloaded: keep the draft, and warn when drafts of existing notes are in the browser.
  function leaving() {
    if (loggingOut) return { warn: false };
    doc.flushDraft();
    return { warn: drafts.liveIds().length > 0 };
  }

  function logout() {
    doc.flushDraft();
    const ids = drafts.ids();
    const live = drafts.liveIds();
    if (live.length && !confirm(`You have ${live.length} unsaved draft(s) in this browser. They will be deleted when you log out.\n\nLog out anyway?`)) {
      return { proceed: false };
    }
    loggingOut = true;
    ids.forEach((id) => drafts.remove(id));
    view.clear();
    return { proceed: true };
  }

  return { load, navigate, leaving, logout, persist };
}
