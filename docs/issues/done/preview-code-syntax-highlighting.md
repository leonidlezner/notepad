# Syntax highlighting for fenced code in the Markdown preview

Type: change
Priority: normal (not stated as urgent)

## Summary
Fenced code blocks in the rendered preview are plain text. The editor (CodeMirror) already highlights code inside fences. The preview should highlight them too.

## Current behavior
`markdown.js` renders with `marked` and `editor.js` `renderPreview` sanitizes with DOMPurify. Fenced blocks come out as `<pre><code class="language-x">` with no token styling. Steps: write a note with ```js fences, open the preview, see unhighlighted code.

## Desired behavior
- Fences whose language is one the editor supports get token highlighting in the preview. The editor languages are JavaScript, Python, JSON, CSS, HTML, SQL, YAML, Rust, Go, Java and C/C++. Matching works by fence name and alias, the same way the editor resolves it (for example js, py, yml, c++).
- Use Lezer (`@lezer/highlight` with the same grammars as the editor), not highlight.js, Prism or shiki. Tokens are emitted as `<span class="...">`. Colours come from CSS classes in `style.css` that match One Dark on the existing code-block background.
- Fences with no language or an unknown language stay plain. There is no auto-detection.

## Scope
In: highlighting in the preview for the editor's languages. CSS classes for the One Dark palette. Vendoring any needed library. Docs.
Out: auto-detection. New languages beyond the editor's set. Changing editor highlighting. Light theme.

## Edge cases and decisions
- CSP: no inline styles or scripts, classes only. No CDN, and no build step for app code. Vendored code is built from `tools/vendor` or `tools/codemirror` with a lockfile.
- DOMPurify: allow `class` on `span` (and `code`) but never `style`. `FORBID_TAGS: style` stays. Code content stays escaped, so `<script>` inside a fence appears as text.
- Scroll sync: `data-line-start` / `data-line-end` stay on the `<pre>`. Highlighting must not add, remove or change newlines, so line counts are the same.
- Performance: very large blocks (suggested over about 2000 lines or 100 KB) fall back to plain text. Re-rendering the preview while typing must not lag noticeably.
- Failure (grammar not loaded, parse error): fall back to plain escaped text. Never break the preview.
- Libraries: actively maintained, check release date and run `npm audit`, pin exact versions, update the lockfile. Prefer reusing the packages the editor bundle already has.
- Unclosed fence and indented code blocks (no language) stay plain.

## Acceptance criteria
API: none, since this is frontend only. Confirm no API change and that existing suites still pass.
UI (Playwright):
1. A ```js fence with `const x = 1; // c` shows spans with token classes (keyword, number, comment) inside `pre > code`, with the text content unchanged.
2. Python, JSON, SQL and the other editor languages each produce at least one token span. Aliases (`js`, `py`, `yml`) work.
3. A fence with no language and one with an unknown language (```foo) contain no token spans.
4. `<script>alert(1)</script>` in a ```html fence is shown as text and not executed. No element has a `style` attribute.
5. Computed colour of a keyword span matches the One Dark keyword colour. No CSP violations in the console.
6. Scroll sync tests still pass (`data-line-*` on `pre` unchanged). A block with N source lines renders N lines.
7. A huge block renders as plain text within a reasonable time and the page stays responsive.
8. Docs updated: `project-overview.md`, a new ADR if the library choice or bundle structure is a decision, and `GLOSSARY.md` if needed.

## Pointers
- `public/static/notes/js/markdown.js` (per-block render, adds `data-line-*`), `editor.js` `renderPreview` (DOMPurify config).
- `tools/codemirror/entry.js` (editor grammars, `LanguageDescription`, `oneDark`), `tools/codemirror/package.json` and lockfile. `tools/vendor/build.mjs` (marked, DOMPurify).
- `style.css` preview and code rules. `docs/adr/0005-frontend-modules.md`, `docs/adr/0003-security-model.md`, `AGENTS.md` (external libs and CSP rules).
- Possible approach: expose a `highlightCode(text, lang)` from the vendored CodeMirror bundle, built on `@lezer/highlight` `highlightCode` with a class-based highlighter. Call it from the marked `code` renderer in `markdown.js`. Hooks and imports must stay acyclic.

## Open questions
- Exact size threshold for the plain fallback.
- Whether the highlighter lives in the existing CodeMirror bundle or a separate vendored bundle (the implementer decides, based on bundle size).
