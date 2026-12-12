// Driver of tests/TreeModelTest.php (model part): one createTreeModel, the scenario data loaded silently, then the
// steps. Output {results, snapshot, changes} where changes holds the state at each onChange call.
import * as mod from '../../public/static/notes/js/tree-model.js';
import { plain, readScenario } from './harness.mjs';

const scenario = await readScenario();
const changes = [];
let model = null;
const state = () => ({ folders: plain(model.folders()), notes: plain(model.notes()) });
model = mod.createTreeModel({ onChange: () => changes.push(state()) });
model.load({ folders: scenario.folders, notes: scenario.notes });
changes.length = 0;
const results = scenario.steps.map((step) => plain(model[step.call](...(step.args || []))));
process.stdout.write(JSON.stringify({ results, snapshot: state(), changes }));
