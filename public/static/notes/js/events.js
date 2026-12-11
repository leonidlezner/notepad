// A tiny event emitter: modules announce what happened or ask for something without importing the module that
// does it, which keeps the imports acyclic (it replaces the old `hooks` object).
//
// Events in use:
//   document:edited  the title or the content of the open document changed       (type modules -> document.js)
//   controls:refresh toolbar buttons should be re-evaluated                       (anyone -> controls.js)
//   tree:render      the tree should be drawn again from the current state        (anyone -> tree.js)
//   tree:reload      the tree and the bin should be loaded from the server again  (anyone -> main.js, use emitAsync)
//   bin:render       the bin list should be drawn again                           (anyone -> bin.js)
//   model:changed        the folders or notes changed                             (model.js -> tree.js)
//   selection:changed    the selection or the expanded folders changed            (selection.js -> tree.js)
//   operations:changed   the inline edit session started or ended                 (operations.js -> tree.js)
//   document:changed     a document was opened or closed                          (document.js -> page.js)
const listeners = new Map(); // event name -> list of { listener }

const snapshot = (name) => [...(listeners.get(name) || [])];

// Registers a listener; returns the function that removes exactly this registration.
export function on(name, listener) {
  const entry = { listener };
  if (!listeners.has(name)) listeners.set(name, []);
  listeners.get(name).push(entry);
  return () => {
    const list = listeners.get(name);
    const index = list ? list.indexOf(entry) : -1;
    if (index >= 0) list.splice(index, 1);
  };
}

// Calls the listeners now, in registration order. When one throws, the others still run and the first error is
// rethrown afterwards.
export function emit(name, ...args) {
  let failed = false;
  let failure;
  for (const { listener } of snapshot(name)) {
    try {
      listener(...args);
    } catch (error) {
      if (!failed) {
        failed = true;
        failure = error;
      }
    }
  }
  if (failed) throw failure;
}

// Like emit, for listeners that return promises: all are started first, then awaited together.
export async function emitAsync(name, ...args) {
  const pending = snapshot(name).map(({ listener }) => {
    try {
      return Promise.resolve(listener(...args));
    } catch (error) {
      return Promise.reject(error);
    }
  });
  await Promise.all(pending);
}
