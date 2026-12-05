import { EditorView, basicSetup } from 'codemirror';
import { Compartment, EditorState } from '@codemirror/state';
import { markdown } from '@codemirror/lang-markdown';
import { LanguageDescription } from '@codemirror/language';
import { classHighlighter, highlightCode } from '@lezer/highlight';
import { oneDark } from '@codemirror/theme-one-dark';
import { javascript } from '@codemirror/lang-javascript';
import { python } from '@codemirror/lang-python';
import { json } from '@codemirror/lang-json';
import { css } from '@codemirror/lang-css';
import { html } from '@codemirror/lang-html';
import { sql } from '@codemirror/lang-sql';
import { yaml } from '@codemirror/lang-yaml';
import { rust } from '@codemirror/lang-rust';
import { go } from '@codemirror/lang-go';
import { java } from '@codemirror/lang-java';
import { cpp } from '@codemirror/lang-cpp';

// One table feeds the editor's fenced-code highlighting and the preview's: [name, aliases, support factory].
const languages = [
  ['JavaScript', ['js', 'javascript', 'jsx'], () => javascript({ jsx: true })],
  ['TypeScript', ['ts', 'typescript', 'tsx'], () => javascript({ typescript: true, jsx: true })],
  ['Python', ['py', 'python'], python],
  ['JSON', ['json'], json],
  ['CSS', ['css'], css],
  ['HTML', ['html'], html],
  ['SQL', ['sql'], sql],
  ['YAML', ['yaml', 'yml'], yaml],
  ['Rust', ['rs', 'rust'], rust],
  ['Go', ['go', 'golang'], go],
  ['Java', ['java'], java],
  ['C++', ['c', 'cpp', 'c++', 'h'], cpp],
];
const codeLanguages = languages.map(([name, alias, support]) =>
  LanguageDescription.of({ name, alias, load: () => Promise.resolve(support()) }));

const supports = new Map();
const escapeHtml = (text) => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

function parserFor(name) {
  const key = name.toLowerCase();
  const entry = languages.find(([title, alias]) => title.toLowerCase() === key || alias.includes(key));
  if (!entry) return null;
  if (!supports.has(entry)) supports.set(entry, entry[2]());
  return supports.get(entry).language.parser;
}

// HTML for `code` with Lezer token classes (tok-keyword, tok-string, ...), or null for an unknown language.
function highlight(code, name) {
  const parser = parserFor(name);
  if (!parser) return null;
  let html = '';
  highlightCode(
    code,
    parser.parse(code),
    classHighlighter,
    (text, classes) => { html += classes ? `<span class="${classes}">${escapeHtml(text)}</span>` : escapeHtml(text); },
    () => { html += '\n'; },
  );
  return html;
}

window.NotebookEditor = {
  highlight,
  create({ parent, doc = '', onChange }) {
    let silent = false;
    const readOnly = new Compartment();
    const view = new EditorView({
      parent,
      state: EditorState.create({
        doc,
        extensions: [
          basicSetup,
          markdown({ codeLanguages }),
          oneDark,
          EditorView.lineWrapping,
          readOnly.of([]),
          EditorView.contentAttributes.of({ id: 'body', 'aria-label': 'Body', spellcheck: 'false' }),
          EditorView.updateListener.of((u) => { if (u.docChanged && !silent && onChange) onChange(); }),
        ],
      }),
    });
    return {
      getValue: () => view.state.doc.toString(),
      setValue(text) {
        silent = true;
        view.dispatch({
          changes: { from: 0, to: view.state.doc.length, insert: text },
          selection: { anchor: 0 },
        });
        silent = false;
      },
      setReadOnly: (value) => view.dispatch({ effects: readOnly.reconfigure(value ? [EditorState.readOnly.of(true), EditorView.editable.of(false)] : []) }),
      focus: () => view.focus(),
      scroller: () => view.scrollDOM,
      // The first visible source line as a float: the integer part is the line number (1-based), the fraction the position inside it.
      topLine() {
        const y = Math.max(0, view.scrollDOM.scrollTop - view.documentPadding.top);
        const block = view.lineBlockAtHeight(y);
        const line = view.state.doc.lineAt(block.from).number;
        return line + (block.height > 0 ? Math.min(1, Math.max(0, (y - block.top) / block.height)) : 0);
      },
      scrollToLine(line) {
        const doc = view.state.doc;
        const whole = Math.min(doc.lines, Math.max(1, Math.floor(line)));
        const block = view.lineBlockAt(doc.line(whole).from);
        view.scrollDOM.scrollTop = block.top + (line - whole) * block.height + view.documentPadding.top;
      },
    };
  },
};
