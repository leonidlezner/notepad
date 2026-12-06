# 5. Frontend as native ES modules

Status: accepted

## Context
The frontend started as one 850-line script. It had to stay free of a build step and a CDN, and the Content Security Policy allows only scripts from the same origin.

## Decision
- The frontend is split into native ES modules in `public/static/notes/js/` (entry point `main.js`), loaded with `<script type="module">`. Vendored libraries (`marked`, DOMPurify, CodeMirror) stay classic scripts that define globals.
- Imports are acyclic. Low-level modules never import `tree.js`, `actions.js` or `main.js`; to re-render or reload they emit an event (`tree:render`, `tree:reload`, `bin:render`, `controls:refresh`) through `events.js`, and the module that owns the work subscribes to it (this replaced a `hooks` object that `main.js` filled in at startup). Shared mutable flags are in the `flags` object.
- Vendored files are built from pinned sources: `tools/vendor` (`marked`, DOMPurify) and `tools/codemirror`. Both have lockfiles with integrity hashes. The built files are committed, and `tests/VendorFilesTest.php` checks that they match the lockfile.
- No inline scripts or styles in templates, no CDN.

## Consequences
No build tooling is needed to run or change the app. Rebuilding a vendored file needs Node. The event emitter is a small indirection that new contributors must know about; its events are listed at the top of `events.js`.
