// Markdown to HTML for the preview. Every top-level block gets data-line-start / data-line-end
// (1-based source lines, end exclusive) so scroll sync can map editor lines to preview blocks.

const lineCount = (text) => (text.match(/\n/g) || []).length;

function stripTrailingNewlines(text) {
  let end = text.length;
  while (end > 0 && text[end - 1] === '\n') end -= 1;
  return text.slice(0, end);
}

// Larger blocks stay plain: highlighting runs on every keystroke.
const MAX_HIGHLIGHT_LINES = 2000;
const MAX_HIGHLIGHT_CHARS = 100000;

// <pre><code> with Lezer token classes for a fenced block in a known language; null means "render it plain".
function highlightedBlock(token, attributes) {
  const name = (token.lang || '').match(/^\S*/)[0];
  if (!name || token.codeBlockStyle === 'indented' || typeof NotebookEditor === 'undefined') return null;
  if (token.text.length > MAX_HIGHLIGHT_CHARS || lineCount(token.text) >= MAX_HIGHLIGHT_LINES) return null;
  try {
    const html = NotebookEditor.highlight(token.text, name);
    if (html === null) return null;
    const cls = name.replace(/[^\w+#.-]/g, '');
    return `<pre${attributes}><code class="language-${cls}">${html}\n</code></pre>\n`;
  } catch {
    return null;
  }
}

export function renderMarkdown(source) {
  const tokens = marked.lexer(source);
  let line = 1;
  let html = '';
  for (const token of tokens) {
    const start = line;
    line += lineCount(token.raw);
    if (token.type === 'space') continue;
    const end = start + lineCount(stripTrailingNewlines(token.raw)) + 1;
    const attributes = ` data-line-start="${start}" data-line-end="${end}"`;
    const block = token.type === 'code' ? highlightedBlock(token, attributes) : null;
    html += block ?? marked.parser([token]).replace(/^<([a-zA-Z][a-zA-Z0-9]*)/, `<$1${attributes}`);
  }
  return html;
}
