// Driver of tests/PageLifecycleTest.php: the scenario in (routes, answers, drafts, view, expanded, url, doc, steps; see
// the class header), {results, log, state} out. The model and the selection are the real tree-model.js and
// tree-selection.js; their load and restore are wrapped to log the calls.
import * as mod from '../../public/static/notes/js/page-lifecycle.js';
import { createTreeModel } from '../../public/static/notes/js/tree-model.js';
import { createTreeSelection } from '../../public/static/notes/js/tree-selection.js';
import { confirmQueue, plain, readScenario, runSteps, scriptedApi } from './harness.mjs';

const scenario = await readScenario();
const SYNC = ['leaving', 'logout', 'persist'];
const log = [];
const op = (port, name, ...args) => { log.push({ port, op: name, args: plain(args) }); };
const requests = [];
const answers = [...(scenario.answers || [])];
const drafts = [...(scenario.drafts || [])];
const docState = { current: null, discardOk: true, ...(scenario.doc || {}) };
const urlState = { noteId: null, delta: 0, ...(scenario.url || {}) };
let storedView = plain(scenario.view);
let storedExpanded = plain(scenario.expanded);

const rawModel = createTreeModel();
const rawSelection = createTreeSelection({
  read: () => ({ folders: rawModel.folders(), notes: rawModel.notes() }),
});
const spy = (target, port, methods) => new Proxy(target, {
  get(obj, key) {
    const value = obj[key];
    if (typeof value !== 'function') return value;
    if (!methods.includes(key)) return value.bind(obj);
    return (...args) => {
      op(port, key);
      return value.apply(obj, args);
    };
  },
});
const known = (id) => rawModel.notes().some((n) => n.id === id);

const ports = {
  api: scriptedApi({
    routes: scenario.routes || {},
    requests,
    onRequest: (entry) => { log.push({ port: 'api', method: entry.method, url: entry.url }); },
  }),
  status: (message, isError) => { log.push({ port: 'status', message, isError: !!isError }); },
  confirm: confirmQueue(answers, (message) => { log.push({ port: 'confirm', message }); }),
  bin: { load: async () => { op('bin', 'load'); } },
  model: spy(rawModel, 'model', ['load']),
  selection: spy(rawSelection, 'selection', ['restore']),
  doc: {
    current: () => (docState.current ? { ...docState.current } : null),
    open: async (id, opts) => {
      op('doc', 'open', id, opts?.nav ?? null);
      docState.current = { id };
      return { ok: true };
    },
    close: () => { op('doc', 'close'); docState.current = null; },
    cancelPending: () => { op('doc', 'cancelPending'); },
    confirmDiscard: () => { op('doc', 'confirmDiscard'); return { ok: docState.discardOk }; },
    flushDraft: () => { op('doc', 'flushDraft'); },
  },
  drafts: {
    ids: () => { op('drafts', 'ids'); return [...drafts]; },
    liveIds: () => { op('drafts', 'liveIds'); return drafts.filter((id) => known(id)); },
    remove: (id) => {
      op('drafts', 'remove', id);
      const at = drafts.indexOf(id);
      if (at >= 0) drafts.splice(at, 1);
    },
    removeOrphans: () => {
      op('drafts', 'removeOrphans');
      for (const id of [...drafts]) {
        if (!known(id)) drafts.splice(drafts.indexOf(id), 1);
      }
    },
  },
  view: {
    read: () => { op('view', 'read'); return plain(storedView); },
    write: (view) => { op('view', 'write'); storedView = plain(view); },
    clear: () => { op('view', 'clear'); storedView = null; },
  },
  expanded: {
    read: () => { op('expanded', 'read'); return plain(storedExpanded) || []; },
    write: (ids) => { op('expanded', 'write'); storedExpanded = plain(ids); },
  },
  url: {
    noteId: () => urlState.noteId,
    arrivedAt: () => { op('url', 'arrivedAt'); return urlState.delta; },
    undoMove: (delta) => { op('url', 'undoMove', delta); },
  },
};

const page = mod.createPageLifecycle(ports);
const results = await runSteps({
  steps: scenario.steps,
  target: page,
  requests,
  answers,
  sync: SYNC,
  flushRounds: 10,
  kinds: {
    sel: (step) => rawSelection[step.sel](...(step.args || [])),
    doc: (step) => { Object.assign(docState, step.doc); },
    url: (step) => { Object.assign(urlState, step.url); },
    drafts: (step) => { drafts.splice(0, drafts.length, ...step.drafts); },
    setView: (step) => { storedView = plain(step.setView); },
    setExpanded: (step) => { storedExpanded = plain(step.setExpanded); },
  },
});

process.stdout.write(JSON.stringify({
  results,
  log,
  state: {
    view: plain(storedView),
    expanded: plain(storedExpanded),
    drafts: [...drafts],
    doc: docState.current ? { ...docState.current } : null,
    selection: plain(rawSelection.snapshot()),
  },
}));
