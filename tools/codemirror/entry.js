import { EditorView, basicSetup } from 'codemirror';
import { EditorState } from '@codemirror/state';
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
    const view = new EditorView({
      parent,
      state: EditorState.create({
        doc,
        extensions: [
          basicSetup,
          markdown({ codeLanguages }),
          oneDark,
          EditorView.lineWrapping,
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
      focus: () => view.focus(),
    };
  },
};
