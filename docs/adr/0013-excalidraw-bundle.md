# 13. The Excalidraw document type

Status: accepted

## Context
Drawings are the second document type (ADR 0012). Excalidraw is a React component. The app has no build step for its own code, a strict CSP, and no CDN; external libraries must be maintained, checked with `npm audit` and pinned.

## Decision
- **Vendored build:** `tools/excalidraw` pins `@excalidraw/excalidraw`, `react`, `react-dom` and `esbuild` (exact versions, lockfile). `npm run build` produces one IIFE bundle, a stylesheet and the fonts in `public/static/notes/vendor/excalidraw/`, committed like the other vendored libraries (about 5.5 MB). It is loaded lazily by `types/excalidraw.js`, so Markdown users never fetch it. Its URLs come from two `<meta>` tags that carry the usual `?v=` version.
- **Own origin only:** the loader sets `window.EXCALIDRAW_ASSET_PATH` before the bundle runs (the bundle builds its font list when it is evaluated, so setting it inside the bundle is too late). The build removes the library's `esm.sh` font fallback. The 12 MB CJK fallback font is not shipped.
- **Advisories:** `npm audit` is checked on every upgrade. `overrides` pin patched `lodash-es` and `nanoid`. `@excalidraw/mermaid-to-excalidraw` (only used by the Mermaid import dialog) is replaced by a stub; this keeps mermaid, langium, chevrotain and katex, which have open advisories, out of the bundle.
- **Stored text:** Excalidraw's own `.excalidraw` JSON with `appState` reduced to `viewBackgroundColor` and `gridSize`, empty `files` (images are off: 2 MB request limit, 5 MB draft quota). The server only checks that the body is empty or a JSON object with `"type": "excalidraw"`.
- **Dirty detection:** by scene version plus background and grid, tracked by the wrapper (Excalidraw's own state lags behind `updateScene`). Pan, zoom and selection are not edits. The baseline is the canonical text taken right after loading. Changes are reported to the host after a 200 ms debounce.
- **Reduced UI:** dark theme (new drawings and scenes without a background get `viewBackgroundColor` `#f8f9fa`; existing scenes keep theirs), no image tool, embeds off, main menu with Export image, Reset the canvas, background colour and Help only. A binned drawing opens in view mode.
- **Failure:** a module's `load()` throws before it changes anything; the host then shows "Could not open this drawing", restores the previous view and leaves the open document alone.

## Consequences
The repository grows by about 5 MB per Excalidraw upgrade. Upgrades are deliberate and follow the checklist in `docs/development.md`. Browsers keep Excalidraw's own `localStorage` entries until logout.
