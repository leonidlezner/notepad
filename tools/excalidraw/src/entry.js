import { createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { Excalidraw, MainMenu, getSceneVersion, restore } from '@excalidraw/excalidraw';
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

// Creates the editor in `container`. Resolves with a handle once Excalidraw is ready.
function create(container, { onChange }) {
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
      Excalidraw,
      {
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

window.NotebookExcalidraw = { create };
