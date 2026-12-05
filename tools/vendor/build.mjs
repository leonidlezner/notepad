// Builds public/static/notes/vendor/marked.min.js and purify.min.js from the pinned npm packages.
import { build } from 'esbuild';
import { readFileSync, writeFileSync } from 'node:fs';

const out = '../../public/static/notes/vendor';
const lock = JSON.parse(readFileSync('package-lock.json', 'utf8')).packages;
const version = (name) => lock[`node_modules/${name}`].version;

await build({
  entryPoints: ['node_modules/marked/lib/marked.umd.js'],
  minify: true,
  banner: { js: `/* marked v${version('marked')} | MIT | https://github.com/markedjs/marked */` },
  outfile: `${out}/marked.min.js`,
});
// The package's source map is not shipped, so drop the comment that points to it.
const purify = readFileSync('node_modules/dompurify/dist/purify.min.js', 'utf8').replace(/\n?\/\/# sourceMappingURL=.*\s*$/, '\n');
writeFileSync(`${out}/purify.min.js`, purify);
console.log(`marked ${version('marked')}, DOMPurify ${version('dompurify')}`);
