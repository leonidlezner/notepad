// Document type "excalidraw": a drawing edited with the vendored Excalidraw component (tools/excalidraw).
// The bundle (about 5 MB) is loaded the first time a drawing opens; the page names its URLs in two <meta> tags so
// they carry the same ?v= version as the other assets. See types/markdown.js for the module contract.
let handle = null;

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

async function mount(container, host) {
  await loadAssets();
  handle = await window.NotebookExcalidraw.create(container, { onChange: () => host.onChange() });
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
