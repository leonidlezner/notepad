// Driver of tests/ScrollMapTest.php: input {fn, args}, output the module function's result (null when undefined).
import * as m from '../../public/static/notes/js/scroll-map.js';
import { readScenario } from './harness.mjs';

const { fn, args } = await readScenario();
const result = m[fn](...args);
process.stdout.write(JSON.stringify(result === undefined ? null : result));
