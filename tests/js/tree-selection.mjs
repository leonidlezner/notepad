// Driver of tests/TreeSelectionTest.php: the data (folders, notes) and the steps in, {results, snapshot, changes} out.
// A mutate step changes the data read() returns; get reads a property; call calls a method.
import * as mod from '../../public/static/notes/js/tree-selection.js';
import { plain, readScenario } from './harness.mjs';

const scenario = await readScenario();
const data = { folders: scenario.folders, notes: scenario.notes };
const changes = [];
const tree = mod.createTreeSelection({
  read: () => ({ folders: data.folders, notes: data.notes }),
  onChange: (payload) => { changes.push(JSON.parse(JSON.stringify(payload))); },
});
const results = scenario.steps.map((step) => {
  if (step.mutate) {
    const m = step.mutate;
    if (m.folders) data.folders = m.folders;
    if (m.notes) data.notes = m.notes;
    if (m.removeNotes) data.notes = data.notes.filter((n) => !m.removeNotes.includes(n.id));
    if (m.removeFolders) data.folders = data.folders.filter((f) => !m.removeFolders.includes(f.id));
    return null;
  }
  if (step.get) return plain(tree[step.get]);
  return plain(tree[step.call](...(step.args || [])));
});
process.stdout.write(JSON.stringify({ results, snapshot: plain(tree.snapshot()), changes }));
