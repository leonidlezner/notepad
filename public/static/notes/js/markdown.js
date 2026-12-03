// Markdown to HTML for the preview. Every top-level block gets data-line-start / data-line-end
// (1-based source lines, end exclusive) so scroll sync can map editor lines to preview blocks.

const lineCount = (text) => (text.match(/\n/g) || []).length;

export function renderMarkdown(source) {
  const tokens = marked.lexer(source);
  let line = 1;
  let html = '';
  for (const token of tokens) {
    const start = line;
    line += lineCount(token.raw);
    if (token.type === 'space') continue;
    const end = start + lineCount(token.raw.replace(/\n+$/, '')) + 1;
    const rendered = marked.parser([token]);
    html += rendered.replace(/^<([a-zA-Z][a-zA-Z0-9]*)/, `<$1 data-line-start="${start}" data-line-end="${end}"`);
  }
  return html;
}
