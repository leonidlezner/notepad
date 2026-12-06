// Document type "excalidraw": a drawing edited with the vendored Excalidraw component (tools/excalidraw).
// The bundle (about 5 MB) is loaded the first time a drawing opens; the page names its URLs in two <meta> tags so
// they carry the same ?v= version as the other assets. See types/markdown.js for the module contract.
import { api, setStatus } from '../api.js';

let handle = null;

// The user's library of reusable shapes lives on the server (/api/library/), so it survives reloads and logout.
const libraryAdapter = {
  async load() {
    const result = await api('GET', '/api/library/');
    return result.ok ? { libraryItems: result.data.libraryItems } : null;
  },
  async save(data) {
    const result = await api('PUT', '/api/library/', { libraryItems: data.libraryItems });
    if (!result.ok) setStatus('Could not save the library', true);
  },
};

function assetUrl(name) {
  const meta = document.querySelector(`meta[name="${name}"]`);
  if (!meta) throw new Error(`missing ${name}`);
  return meta.content;
}

let assets = null;

function loadAssets() {
  assets ??= new Promise((resolve, reject) => {
    // Excalidraw finds its self-hosted fonts through this global, which must exist before the bundle runs.
    window.EXCALIDRAW_ASSET_PATH = new URL('.', new URL(assetUrl('excalidraw-js'), location.href)).pathname;
    const link = document.createElement('link');
    link.rel = 'stylesheet';
    link.href = assetUrl('excalidraw-css');
    document.head.appendChild(link);
    const script = document.createElement('script');
    script.src = assetUrl('excalidraw-js');
    script.onload = resolve;
    script.onerror = () => {
      assets = null;
      reject(new Error('Excalidraw failed to load'));
    };
    document.head.appendChild(script);
  });
  return assets;
}

// "Add to Excalidraw" on the library site opens static/notes/library-return.html in a new tab, which sends the returned
// address here over a BroadcastChannel (a named-tab return does not work in Firefox). Only the tab whose Excalidraw
// instance id matches the token takes it: setting the hash makes Excalidraw's useHandleLibrary fetch the library, ask
// for confirmation and add it, without reloading this tab.
function listenForLibrary() {
  if (typeof BroadcastChannel !== 'function') return;
  const channel = new BroadcastChannel('notebook-library');
  channel.onmessage = (event) => {
    const message = event.data;
    if (!message || message.type !== 'add' || typeof message.hash !== 'string') return;
    const token = new URLSearchParams(message.hash.slice(1)).get('token');
    if (!token || token !== handle.id()) return;
    window.location.hash = message.hash;
    channel.postMessage({ type: 'ack' });
  };
}

async function mount(container, host) {
  await loadAssets();
  handle = await window.NotebookExcalidraw.create(container, {
    onChange: () => host.onChange(),
    library: libraryAdapter,
    returnUrl: new URL('/static/notes/library-return.html', location.origin).href,
  });
  listenForLibrary();
}

export default {
  id: 'excalidraw',
  mount,
  toolbar: [],
  load: (text) => handle.load(text),
  getValue: () => handle.getValue(),
  setReadOnly: (value) => handle.setReadOnly(value),
  focus() {},
  resize: () => handle && handle.resize(),
  download: () => ({ extension: 'excalidraw', mime: 'application/json', content: handle.getValue() }),
};
