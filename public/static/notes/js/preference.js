// A stored per-user setting: read once (a missing, unreadable or invalid value gives the fallback), cached, written
// through on set. A blocked or full storage is swallowed: the choice just won't be remembered. Pure: the storage is a
// port with getItem(key) / setItem(key, value) (localStorage in the browser).
export function createPreference({ storage, key, fallback, parse, serialize = String }) {
  let loaded = false;
  let value = fallback;

  function load() {
    loaded = true;
    try {
      const raw = storage.getItem(key);
      value = raw === null || raw === undefined ? fallback : parse(raw);
    } catch {
      value = fallback;
    }
  }

  return {
    get() {
      if (!loaded) load();
      return value;
    },
    set(next) {
      loaded = true;
      value = next;
      try {
        storage.setItem(key, serialize(next));
      } catch { /* the choice just won't be remembered */ }
    },
  };
}

// Formats: each returns { fallback, parse, serialize }, ready to spread into createPreference.

// A finite number, stored as its decimal string.
export function numberFormat({ fallback }) {
  return {
    fallback,
    parse: (raw) => {
      const number = Number.parseFloat(raw);
      return Number.isFinite(number) ? number : fallback;
    },
    serialize: String,
  };
}

// One of a fixed list of words.
export function enumFormat({ values, fallback }) {
  return {
    fallback,
    parse: (raw) => (values.includes(raw) ? raw : fallback),
    serialize: String,
  };
}

// A boolean stored as one of two words; any other stored word gives the fallback.
export function flagFormat({ on, off, fallbackIsOn }) {
  return {
    fallback: fallbackIsOn,
    parse: (raw) => {
      if (raw === on) return true;
      if (raw === off) return false;
      return fallbackIsOn;
    },
    serialize: (value) => (value ? on : off),
  };
}

// A JSON object checked by `normalize`; invalid JSON or a non-object gives the fallback.
export function jsonFormat({ fallback, normalize }) {
  return {
    fallback,
    parse: (raw) => {
      let parsed;
      try {
        parsed = JSON.parse(raw);
      } catch {
        return fallback;
      }
      return parsed && typeof parsed === 'object' ? normalize(parsed) : fallback;
    },
    serialize: JSON.stringify,
  };
}
