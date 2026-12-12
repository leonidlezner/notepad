// Driver of tests/DividerTest.php: input is the scenario (axis, keys, step, initial, rect, events, ...). Output {log, states}.
import { wireDivider } from '../../public/static/notes/js/divider.js';
import { readScenario } from './harness.mjs';

const s = await readScenario();
const log = [];
const root = new EventTarget();
let grabValue = s.grabFromValue;
const mount = (name) => {
  const element = new EventTarget();
  element.getBoundingClientRect = () => ({ left: s.rect.left, top: s.rect.top, right: 0, bottom: 0, width: 0, height: 0 });
  let value = s.initial;
  const size = {
    read: () => value,
    write: (next) => { log.push({ op: 'write', on: name, value: next }); value = next; },
    store: () => { log.push({ op: 'store', on: name, value }); },
  };
  const config = {
    axis: s.axis, keys: s.keys, step: s.step, size,
    fromPointer: (pointer, grab) => { log.push({ op: 'fromPointer', on: name, pointer, grab }); return pointer - grab; },
  };
  if (s.grabFromValue !== null) {
    config.grabFrom = () => { log.push({ op: 'grabFrom', on: name }); return grabValue; };
  }
  if (s.reset) {
    config.reset = () => { log.push({ op: 'reset', on: name }); value = s.resetValue; };
  }
  wireDivider(element, config, { root });
  return { element, state: () => value };
};
const dividers = { element: mount('element') };
if (s.second) dividers.elementB = mount('elementB');
for (const ev of s.events) {
  if (ev.type === 'setGrabFrom') { grabValue = ev.value; continue; }
  const target = ev.on === 'root' ? root : dividers[ev.on].element;
  const event = Object.assign(new Event(ev.type, { cancelable: true }), {
    clientX: ev.clientX, clientY: ev.clientY, key: ev.key,
  });
  const entry = { op: 'event', on: ev.on, type: ev.type, prevented: false };
  log.push(entry);
  const prevent = event.preventDefault;
  event.preventDefault = () => {
    log.push({ op: 'preventDefault', on: ev.on, type: ev.type });
    prevent.call(event);
  };
  target.dispatchEvent(event);
  entry.prevented = event.defaultPrevented;
}
const states = Object.fromEntries(Object.entries(dividers).map(([name, d]) => [name, d.state()]));
process.stdout.write(JSON.stringify({ log, states }));
