import { createElement, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Excalidraw, MainMenu, getSceneVersion, restore, useHandleLibrary } from '@excalidraw/excalidraw';
import '../node_modules/@excalidraw/excalidraw/dist/prod/index.css';

// New drawings and scenes without a background start with this canvas color (the dark theme redraws it dark).
const DEFAULT_BACKGROUND = '#f8f9fa';
const EMPTY = { elements: [], backgroundColor: DEFAULT_BACKGROUND, grid: null };

// The text stored in a note: Excalidraw's own .excalidraw format with a reduced appState (background and grid).
function serialize(elements, background, grid) {
  return JSON.stringify({
    type: 'excalidraw',
    version: 2,
    source: location.origin,
    elements,
    appState: { viewBackgroundColor: background, gridSize: grid },
    files: {},
  });
}

function parse(text) {
  if (!text) return EMPTY;
  const data = JSON.parse(text);
  if (!data || typeof data !== 'object' || Array.isArray(data) || (data.elements !== undefined && !Array.isArray(data.elements))) {
    throw new Error('Not an Excalidraw scene');
  }
  const restored = restore({ elements: data.elements || [], appState: data.appState || {} }, null, null);
  return {
    elements: restored.elements,
    backgroundColor: (data.appState && data.appState.viewBackgroundColor) || DEFAULT_BACKGROUND,
    grid: (data.appState && data.appState.gridSize) || null,
  };
}

// Excalidraw plus the library handling: it reads a library that the library site returns in the page address
// (#addLibrary=...), asks before adding it, and loads and saves the user's library through `adapter`.
function App({ adapter, excalidrawAPI, children, ...props }) {
  const [api, setApi] = useState(null);
  useHandleLibrary({ excalidrawAPI: api, adapter });
  return createElement(Excalidraw, {
    ...props,
    excalidrawAPI: (instance) => {
      setApi(instance);
      excalidrawAPI(instance);
    },
  }, children);
}

// Creates the editor in `container`. Resolves with a handle once Excalidraw is ready.
function create(container, { onChange, library, returnUrl }) {
  return new Promise((resolve) => {
    const root = createRoot(container);
    let api = null;
    let readOnly = false;
    let scene = EMPTY;
    // The background and the grid are tracked here, not read from Excalidraw's state, which lags behind updateScene.
    let settings = { background: scene.backgroundColor, grid: scene.grid };
    const signature = (version) => `${version}|${settings.background}|${settings.grid}`;
    let baseline = signature(getSceneVersion([]));
    let cached = { key: null, text: '' };
    let timer = null;

    const text = () => {
      if (!api) return serialize(scene.elements, scene.backgroundColor, scene.grid);
      const elements = api.getSceneElements();
      const key = signature(getSceneVersion(elements));
      if (cached.key !== key) cached = { key, text: serialize(elements, settings.background, settings.grid) };
      return cached.text;
    };

    const render = () => root.render(createElement(
      App,
      {
        adapter: library,
        libraryReturnUrl: returnUrl,
        excalidrawAPI: (instance) => {
          const first = !api;
          api = instance;
          if (first) resolve(handle);
        },
        initialData: { elements: scene.elements, appState: { viewBackgroundColor: scene.backgroundColor, gridSize: scene.grid } },
        theme: 'dark',
        viewModeEnabled: readOnly,
        validateEmbeddable: false,
        UIOptions: { canvasActions: { loadScene: false, saveToActiveFile: false, toggleTheme: false, saveAsImage: true, export: false }, tools: { image: false } },
        onChange: (elements, appState) => {
          settings = { background: appState.viewBackgroundColor, grid: appState.gridSize };
          const key = signature(getSceneVersion(elements));
          if (key === baseline) return;
          baseline = key;
          clearTimeout(timer);
          timer = setTimeout(onChange, 200);
        },
      },
      createElement(
        MainMenu,
        null,
        createElement(MainMenu.DefaultItems.SaveAsImage),
        createElement(MainMenu.DefaultItems.ClearCanvas),
        createElement(MainMenu.DefaultItems.ChangeCanvasBackground),
        createElement(MainMenu.DefaultItems.Help),
      ),
    ));

    const handle = {
      id: () => (api ? api.id : null),
      getValue: text,
      load(value) {
        scene = parse(value);
        settings = { background: scene.backgroundColor, grid: scene.grid };
        if (!api) return;
        api.updateScene({ elements: scene.elements, appState: { viewBackgroundColor: scene.backgroundColor, gridSize: scene.grid } });
        api.history.clear();
        baseline = signature(getSceneVersion(api.getSceneElementsIncludingDeleted()));
        cached = { key: null, text: '' };
      },
      setReadOnly(value) {
        readOnly = value;
        render();
      },
      resize() {
        if (api) api.refresh();
      },
    };
    render();
  });
}

// When the library site returns an address Excalidraw refuses, it shows an error dialog and then rethrows; the user has
// been told, so that rejection is marked as handled instead of reaching the console as an uncaught error.
window.addEventListener('unhandledrejection', (event) => {
  const message = event.reason && event.reason.message;
  if (typeof message === 'string' && message.startsWith('Invalid or disallowed library URL')) event.preventDefault();
});

window.NotebookExcalidraw = { create };
