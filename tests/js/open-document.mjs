// Driver of tests/OpenDocumentTest.php: the scenario in (clock, routes, drafts, answers, editor, steps; see the
// class header), {results, changes, state} out. The fakes are the ports of open-document.js; the steps run through
// the shared harness.
import * as mod from '../../public/static/notes/js/open-document.js';
import { confirmQueue, plain, readScenario, runSteps, scriptedApi } from './harness.mjs';

const scenario = await readScenario();
const canon = (body) => body.replace(/\r\n/g, '\n').replace(/\s+$/, '') + '\n';
const labels = { markdown: 'note', excalidraw: 'drawing', feed: 'feed' };

let clock = scenario.clock;
let nextTimer = 1;
let timers = [];
const changes = [];
const requests = [];
const answers = [...(scenario.answers || [])];
const confirms = [];
const statuses = [];
const draftOps = [];
const drafts = plain(scenario.drafts || {});
const config = scenario.editor || {};
const editor = { title: '', raw: '', readOnly: false, shown: false, mounted: null };
const records = {};

const editorPort = {
  prepare: async (type) => {
    if ((config.unknownTypes || []).includes(type)) return null;
    records[type] = records[type] || { type };
    return records[type];
  },
  mount: (record, body) => {
    if ((config.brokenTypes || []).includes(record.type)) throw new Error('cannot load ' + record.type);
    if ((config.brokenBodies || []).includes(body)) throw new Error('cannot load body');
    editor.raw = canon(body);
    editor.mounted = record.type;
    return canon(body);
  },
  title: () => editor.title,
  setTitle: (value) => { editor.title = value; },
  content: () => (editor.mounted ? canon(editor.raw) : ''),
  setReadOnly: (value) => { editor.readOnly = !!value; },
  show: (value) => { editor.shown = !!value; },
};

const draftsPort = {
  read: (id) => (drafts[id] === undefined ? null : plain(drafts[id])),
  write: (id, draft) => { drafts[id] = plain(draft); draftOps.push({ op: 'write', id }); },
  remove: (id) => { delete drafts[id]; draftOps.push({ op: 'remove', id }); },
};

const advance = (ms) => {
  const target = clock + ms;
  for (;;) {
    const due = timers.filter((t) => t.due <= target).sort((a, b) => a.due - b.due || a.id - b.id)[0];
    if (!due) break;
    timers = timers.filter((t) => t !== due);
    clock = due.due;
    due.fn();
  }
  clock = target;
};

const ports = {
  api: scriptedApi({ routes: scenario.routes || {}, requests }),
  drafts: draftsPort,
  confirm: confirmQueue(answers, (message) => { confirms.push(message); }),
  status: (message, isError) => { statuses.push({ message, isError: !!isError }); },
  label: (type) => labels[type] || 'document',
  editor: editorPort,
  schedule: (fn, ms) => { const t = { id: nextTimer++, due: clock + ms, fn }; timers.push(t); return t.id; },
  cancel: (id) => { timers = timers.filter((t) => t.id !== id); },
  now: () => clock,
  onChange: (change) => { changes.push(plain(change)); },
};

const doc = mod.createOpenDocument(ports);
const results = await runSteps({
  steps: scenario.steps,
  target: doc,
  requests,
  answers,
  kinds: {
    advance: (step) => advance(step.advance),
    userEdit: (step) => {
      if ('title' in step.userEdit) editor.title = step.userEdit.title;
      if ('content' in step.userEdit) editor.raw = step.userEdit.content;
      return doc.edited();
    },
  },
});

process.stdout.write(JSON.stringify({
  results,
  changes,
  state: {
    current: plain(doc.current()),
    dirty: doc.isDirty(),
    saving: doc.isSaving(),
    editor: {
      title: editor.title,
      content: editor.mounted ? canon(editor.raw) : null,
      readOnly: editor.readOnly,
      shown: editor.shown,
      mounted: editor.mounted,
    },
    drafts,
    draftOps,
    confirms,
    statuses,
    requests: requests.map((r) => ({ method: r.method, url: r.url, data: r.data })),
    timers: timers.length,
  },
}));
