// Driver of tests/TreeOperationsTest.php: the scenario in (folders, notes, routes, answers, doc, drafts, bin,
// serverTree, steps; see the class header), {results, log, changes, state} out. The model and the selection are the
// real tree-model.js and tree-selection.js; their mutating methods are wrapped to log the calls.
import * as mod from '../../public/static/notes/js/tree-operations.js';
import { createTreeModel } from '../../public/static/notes/js/tree-model.js';
import { createTreeSelection } from '../../public/static/notes/js/tree-selection.js';
import { confirmQueue, plain, readScenario, runSteps, scriptedApi } from './harness.mjs';

const scenario = await readScenario();
const log = [];
const record = (entry) => { log.push(plain(entry)); };
const changes = [];
const requests = [];
const answers = [...(scenario.answers || [])];
const labels = { markdown: 'note', feed: 'feed', excalidraw: 'drawing' };
const drafts = [...(scenario.drafts || [])];
const docState = { current: null, dirty: false, discardOk: true, ...(scenario.doc || {}) };
const binState = { count: scenario.bin || 0 };
let frozen = null;

const rawModel = createTreeModel();
rawModel.load({ folders: scenario.folders || [], notes: scenario.notes || [] });
const rawSelection = createTreeSelection({
  read: () => frozen || { folders: rawModel.folders(), notes: rawModel.notes() },
});
const spy = (target, port, methods) => new Proxy(target, {
  get(obj, key) {
    const value = obj[key];
    if (typeof value !== 'function') return value;
    if (!methods.includes(key)) return value.bind(obj);
    return (...args) => {
      record({ port, op: key, args });
      return value.apply(obj, args);
    };
  },
});

const reload = async () => {
  record({ port: 'reload' });
  if (scenario.serverTree) rawModel.load(scenario.serverTree);
};

const ports = {
  api: scriptedApi({
    routes: scenario.routes || {},
    requests,
    onRequest: (entry) => { record({ port: 'api', method: entry.method, url: entry.url, data: entry.data }); },
  }),
  confirm: confirmQueue(answers, (message, answer) => { record({ port: 'confirm', message, answer }); }),
  status: (message, isError) => record({ port: 'status', message, isError: !!isError }),
  reload,
  model: spy(rawModel, 'model', ['addNote', 'addFolder', 'renameFolder', 'moveItems', 'removeItems']),
  selection: spy(rawSelection, 'selection', ['reveal', 'selectOnly', 'clear']),
  doc: {
    current: () => (docState.current ? { ...docState.current } : null),
    isDirty: () => docState.dirty,
    confirmDiscard: () => { record({ port: 'doc', op: 'confirmDiscard' }); return { ok: docState.discardOk }; },
    flushDraft: () => { record({ port: 'doc', op: 'flushDraft' }); },
    open: async (id, opts) => {
      record({ port: 'doc', op: 'open', id, opts: opts || null });
      docState.current = { id, binned: false };
      docState.dirty = false;
      return { ok: true };
    },
    close: () => { record({ port: 'doc', op: 'close' }); docState.current = null; },
  },
  drafts: {
    ids: () => [...drafts],
    remove: (id) => {
      record({ port: 'drafts', op: 'remove', id });
      const at = drafts.indexOf(id);
      if (at >= 0) drafts.splice(at, 1);
    },
  },
  bin: {
    reload: async () => { record({ port: 'bin', op: 'reload' }); },
    count: () => binState.count,
  },
  label: (type) => labels[type] || 'document',
  ui: {
    focusTitle: () => record({ port: 'ui', op: 'focusTitle' }),
    focusTitleIfOutsideEditor: () => record({ port: 'ui', op: 'focusTitleIfOutsideEditor' }),
    revealRow: (type, id) => record({ port: 'ui', op: 'revealRow', type, id }),
    focusRow: (type, id) => record({ port: 'ui', op: 'focusRow', type, id }),
  },
  onChange: (change) => {
    changes.push(plain(change));
    record({ port: 'onChange', kind: change.kind });
  },
};

const ops = mod.createTreeOperations(ports);
const results = await runSteps({
  steps: scenario.steps,
  target: ops,
  requests,
  answers,
  flushRounds: 10,
  kinds: {
    sel: (step) => rawSelection[step.sel](...(step.args || [])),
    model: (step) => rawModel[step.model](...(step.args || [])),
    doc: (step) => { Object.assign(docState, step.doc); },
    bin: (step) => { binState.count = step.bin; },
    drafts: (step) => { drafts.splice(0, drafts.length, ...step.drafts); },
    freeze: (step) => {
      frozen = step.freeze ? { folders: plain(rawModel.folders()), notes: plain(rawModel.notes()) } : null;
    },
  },
});

process.stdout.write(JSON.stringify({
  results,
  log,
  changes,
  state: {
    folders: rawModel.folders(),
    notes: rawModel.notes(),
    selection: plain(rawSelection.snapshot()),
    editing: plain(ops.editing()),
    doc: docState.current ? { ...docState.current } : null,
    dirty: docState.dirty,
    drafts: [...drafts],
    bin: binState.count,
  },
}));
