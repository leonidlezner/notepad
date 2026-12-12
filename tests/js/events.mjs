// Driver of tests/EventsTest.php: input {body}. The body runs as an async function with the module as `m`; its
// return value is printed as JSON. A throw goes to stderr with exit code 1.
import * as m from '../../public/static/notes/js/events.js';
import { readScenario } from './harness.mjs';

const { body } = await readScenario();
const AsyncFunction = Object.getPrototypeOf(async () => {}).constructor;
try {
  const result = await new AsyncFunction('m', body)(m);
  process.stdout.write(JSON.stringify(result === undefined ? null : result));
} catch (e) {
  process.stderr.write(String(e && e.stack ? e.stack : e));
  process.exitCode = 1;
}
