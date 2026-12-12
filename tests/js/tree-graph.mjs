// Driver of tests/TreeModelTest.php (graph part): the pure helpers of tree-graph.js on the scenario folders.
import * as mod from '../../public/static/notes/js/tree-graph.js';
import { plain, readScenario } from './harness.mjs';

const scenario = await readScenario();
const results = scenario.steps.map((step) => plain(mod[step.call](scenario.folders, ...(step.args || []))));
process.stdout.write(JSON.stringify({ results }));
