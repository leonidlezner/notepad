# 11. Syntax highlighting in the preview

Status: accepted

## Context
The editor highlights code inside fences (CodeMirror), the preview showed it plain. The app has no build step for its own code, a strict CSP (no inline styles or scripts) and only vendors libraries built from `tools/`.

## Decision
- The preview reuses the editor's Lezer grammars. `tools/codemirror/entry.js` keeps one language table (name, aliases, support factory) for both the editor and `NotebookEditor.highlight(code, lang)`, which runs `@lezer/highlight` with its `classHighlighter` and returns escaped HTML with `tok-*` classes. `@lezer/highlight` is a pinned direct dependency (1.2.5, checked: maintained, `npm audit` clean).
- `markdown.js` highlights fenced blocks (not indented ones) in a known language; everything else, blocks over 2000 lines or 100,000 characters, and any highlighting error render as plain code. There is no language auto-detection.
- Colours are CSS classes in `style.css` (One Dark palette); no `style` attributes. DOMPurify keeps `class` (its default) and still forbids `style`.
- `data-line-start`/`data-line-end` stay on the `<pre>` and the text content is unchanged, so scroll sync is unaffected.

## Consequences
The bundle grows by under 1 KB (the grammars were already in it). A new language needs one line in the table, which gives it to the editor and the preview.
