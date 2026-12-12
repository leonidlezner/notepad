// Shared plumbing of the node drivers in tests/js/ (run by tests/RunsNode.php): read the JSON scenario from stdin,
// fake the module's ports, run the scenario steps, print one JSON value on stdout.

export const plain = (value) => (value === undefined ? null : JSON.parse(JSON.stringify(value)));

export async function readScenario() {
  let input = '';
  process.stdin.setEncoding('utf8');
  for await (const chunk of process.stdin) input += chunk;
  return JSON.parse(input);
}

// Lets pending promise callbacks run (a few setImmediate turns).
export async function flush(rounds = 5) {
  for (let i = 0; i < rounds; i++) await new Promise((r) => setImmediate(r));
}

// The API port: answers from routes["METHOD /url"] in order (the last one repeats); an unknown route answers 599.
// A route with defer: true is held until a resolve step. Every request is pushed to requests (the resolve step uses
// its resolve function). onRequest(entry) runs for each request, for the drivers that log api calls.
export function scriptedApi({ routes = {}, requests, onRequest = () => {} }) {
  const hits = {};
  return (method, url, data) => {
    const key = `${method} ${url}`;
    hits[key] = (hits[key] || 0) + 1;
    const list = routes[key] || [];
    const scripted = list.length
      ? list[Math.min(hits[key], list.length) - 1]
      : { status: 599, data: { error: 'no route ' + key } };
    const entry = { method, url, data: plain(data), scripted, resolve: null };
    requests.push(entry);
    onRequest(entry);
    const respond = (r) => ({ status: r.status, ok: r.status >= 200 && r.status < 300, data: plain(r.data) });
    if (scripted.defer) return new Promise((resolve) => { entry.resolve = (r) => resolve(respond(r)); });
    return Promise.resolve(respond(scripted));
  };
}

// The confirm port: answers from the queue (false when it is empty); onAsk(message, answer) records each question.
export function confirmQueue(answers, onAsk = () => {}) {
  return (message) => {
    const answer = answers.length ? !!answers.shift() : false;
    onAsk(message, answer);
    return answer;
  };
}

// Runs the scenario steps against target (the module instance, or the module itself) and returns one result per step.
//   {call, args, name?}  target[call](...args); with name the promise is stored for await and the result is null.
//                        A call listed in sync must not return a promise.
//   {await: name}        awaits the stored promise.
//   {resolve, with?}     answers requests[resolve] (resolveWith(step) gives the overrides).
//   {answers: [...]}     pushes onto the answers queue (when one is given).
//   any other key        kinds[key](step), the first key present (not undefined) in kinds order.
// An error in a step is the result {error: message}; an unknown step is {error: 'unknown step ...'}.
export async function runSteps({
  steps,
  target,
  requests = [],
  answers = null,
  sync = [],
  kinds = {},
  flushRounds = 5,
  resolveWith = (step) => step.with || {},
}) {
  const pending = {};
  const results = [];
  for (const step of steps) {
    try {
      if (step.call) {
        const value = target[step.call](...(step.args || []));
        if (sync.includes(step.call) && value && typeof value.then === 'function') {
          throw new Error(`${step.call} must be synchronous`);
        }
        if (step.name) {
          pending[step.name] = Promise.resolve(value);
          pending[step.name].catch(() => {});
          results.push(null);
        } else {
          results.push(plain(await value));
        }
      } else if (step.await) {
        results.push(plain(await pending[step.await]));
      } else if (step.resolve !== undefined) {
        const entry = requests[step.resolve];
        entry.resolve({ ...entry.scripted, ...resolveWith(step) });
        await flush(flushRounds);
        results.push(null);
      } else if (answers && step.answers) {
        answers.push(...step.answers);
        results.push(null);
      } else {
        const kind = Object.keys(kinds).find((key) => step[key] !== undefined);
        results.push(kind === undefined
          ? { error: 'unknown step ' + JSON.stringify(step) }
          : plain(kinds[kind](step)));
      }
    } catch (error) {
      results.push({ error: String((error && error.message) || error) });
    }
  }
  return results;
}
