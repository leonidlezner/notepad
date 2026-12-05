import { EditorView, basicSetup } from 'codemirror';
import { Compartment, EditorState } from '@codemirror/state';
import { markdown } from '@codemirror/lang-markdown';
import { LanguageDescription } from '@codemirror/language';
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

const lang = (name, alias, support) =>
  LanguageDescription.of({ name, alias, load: () => Promise.resolve(support()) });
const codeLanguages = [
  lang('JavaScript', ['js', 'javascript', 'jsx'], () => javascript({ jsx: true })),
  lang('TypeScript', ['ts', 'typescript', 'tsx'], () => javascript({ typescript: true, jsx: true })),
  lang('Python', ['py', 'python'], python),
  lang('JSON', ['json'], json),
  lang('CSS', ['css'], css),
  lang('HTML', ['html'], html),
  lang('SQL', ['sql'], sql),
  lang('YAML', ['yaml', 'yml'], yaml),
  lang('Rust', ['rs', 'rust'], rust),
  lang('Go', ['go', 'golang'], go),
  lang('Java', ['java'], java),
  lang('C++', ['c', 'cpp', 'c++', 'h'], cpp),
];

window.NotebookEditor = {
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
