// Driver of tests/PreferenceTest.php: input is the scenario {format, key, storage, throwOnGet, throwOnSet, steps}.
// Output {results, storage, log}; the storage is a fake with getItem/setItem that logs every call.
import * as mod from '../../public/static/notes/js/preference.js';
import { plain, readScenario } from './harness.mjs';

const s = await readScenario();
const normalizers = {
  bin: (stored) => ({
    collapsed: stored.collapsed === true,
    height: Number.isFinite(stored.height) && stored.height >= 60 ? stored.height : null,
  }),
};
const log = [];
const data = { ...(s.storage || {}) };
const storage = {
  getItem(key) {
    log.push({ op: 'getItem', key });
    if (s.throwOnGet) throw new Error('storage blocked');
    return Object.prototype.hasOwnProperty.call(data, key) ? data[key] : null;
  },
  setItem(key, value) {
    log.push({ op: 'setItem', key, value: String(value) });
    if (s.throwOnSet) throw new Error('quota exceeded');
    data[key] = String(value);
  },
};
const f = s.format;
const options = f.normalize ? { ...f.options, normalize: normalizers[f.normalize] } : f.options;
const pref = mod.createPreference({ storage, key: s.key, ...mod[f.helper](options) });
const results = s.steps.map((step) => {
  try {
    return plain(pref[step.call](...(step.args || [])));
  } catch (e) {
    return { threw: e.message };
  }
});
process.stdout.write(JSON.stringify({ results, storage: data, log }));
