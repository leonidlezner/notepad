// Driver of tests/FeedEntriesTest.php: the scenario in (clock, previews, steps; see the class header), {results,
// changes, state} out. The fetchPreview port answers from the previews list; a resolve step answers a deferred fetch
// with the step itself as the overrides.
import * as mod from '../../public/static/notes/js/feed-entries.js';
import { plain, readScenario, runSteps } from './harness.mjs';

const scenario = await readScenario();
const firstLinkOf = (text) => { const m = /https?:\/\/\S+/i.exec(text); return m ? m[0] : null; };
const defaultPreview = (url) => ({ url, title: 'Preview of ' + url });

let clock = scenario.clock;
let ids = 0;
const changes = [];
const requests = [];
const scripted = [...(scenario.previews || [])];

const ports = {
  firstLink: (text) => firstLinkOf(text),
  fetchPreview: (url) => {
    const answer = scripted.length ? scripted[Math.min(requests.length, scripted.length - 1)] : {};
    const request = { url, resolve: null };
    requests.push(request);
    const valueOf = (override) => {
      if ('value' in override) return override.value;
      if ('value' in answer) return answer.value;
      return defaultPreview(url);
    };
    if (answer.defer) {
      return new Promise((resolve) => { request.resolve = (override) => resolve(plain(valueOf(override))); });
    }
    return Promise.resolve(plain(valueOf({})));
  },
  newId: () => 'e' + (++ids),
  now: () => new Date(clock).toISOString(),
  onChange: (change) => { changes.push(plain(change)); },
};

const feed = mod.createFeedEntries(ports);
const results = await runSteps({
  steps: scenario.steps,
  target: feed,
  requests,
  resolveWith: (step) => step,
  kinds: {
    advance: (step) => { clock += step.advance; },
  },
});

process.stdout.write(JSON.stringify({
  results,
  changes,
  state: {
    entries: plain(feed.entries()),
    editing: plain(feed.editing()),
    busy: plain(feed.busy()),
    readOnly: feed.readOnly(),
    serialize: feed.serialize(),
    requests: requests.map((r) => r.url),
  },
}));
