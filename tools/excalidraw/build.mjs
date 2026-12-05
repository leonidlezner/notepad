// Builds the vendored Excalidraw bundle: public/static/notes/vendor/excalidraw/ (JS, CSS and the fonts).
import { build } from 'esbuild';
import { cpSync, mkdirSync, rmSync, statSync, readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const here = dirname(fileURLToPath(import.meta.url));
const out = join(here, '../../public/static/notes/vendor/excalidraw');
rmSync(out, { recursive: true, force: true });
mkdirSync(out, { recursive: true });

await build({
  entryPoints: [join(here, 'src/entry.js')],
  bundle: true,
  minify: true,
  format: 'iife',
  target: 'es2022',
  legalComments: 'none',
  outfile: join(out, 'excalidraw.bundle.js'),
  define: { 'process.env.NODE_ENV': '"production"', 'process.env.IS_PREACT': '"false"' },
  alias: { '@excalidraw/mermaid-to-excalidraw': join(here, 'src/mermaid-stub.js') },
  loader: { '.woff2': 'file', '.woff': 'file', '.ttf': 'file' },
});

// Excalidraw adds a CDN URL (esm.sh) behind every font URL as a fallback. Fonts come from our own origin only (the page
// sets window.EXCALIDRAW_ASSET_PATH before loading this file), so the fallback is removed. The pattern matches the
// minified code of the pinned version; if it stops matching after an upgrade the build fails and this step needs a look.
const bundle = join(out, 'excalidraw.bundle.js');
let code = readFileSync(bundle, 'utf8');
const fallback = /return (\w+)\.push\(new URL\((\w+),(\w+)\.ASSETS_FALLBACK_URL\)\),\1/g;
if ((code.match(fallback) || []).length !== 1) throw new Error('The font fallback pattern was not found exactly once; update build.mjs.');
code = code.replace(fallback, 'return $1').replace('https://esm.sh/', 'about:blank#');
writeFileSync(bundle, code);

// Fonts are served from EXCALIDRAW_ASSET_PATH/fonts. The CJK fallback font (Xiaolai, 12 MB) is left out: CJK text uses system fonts.
const fonts = join(here, 'node_modules/@excalidraw/excalidraw/dist/prod/fonts');
cpSync(fonts, join(out, 'fonts'), { recursive: true, filter: (src) => !src.includes('/Xiaolai') });

const size = (file) => (statSync(file).size / 1024).toFixed(0) + ' KB';
for (const name of readdirSync(out)) if (name !== 'fonts') console.log(name, size(join(out, name)));
