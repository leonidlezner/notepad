import js from '@eslint/js';
import globals from 'globals';

// The app's own ES modules run in the browser. marked, DOMPurify and the two editor bundles are classic scripts that
// define globals before main.js loads (see templates/index.php).
const appGlobals = {
  marked: 'readonly',
  DOMPurify: 'readonly',
  NotebookEditor: 'readonly',
  NotebookExcalidraw: 'writable',
};

export default [
  { ignores: ['node_modules/**'] },
  js.configs.recommended,
  {
    languageOptions: {
      ecmaVersion: 2023,
      sourceType: 'module',
      globals: { ...globals.browser, ...appGlobals },
    },
    rules: {
      eqeqeq: ['error', 'always'],
      'no-var': 'error',
      'prefer-const': 'error',
      'no-unused-vars': ['error', { args: 'after-used', caughtErrors: 'none' }],
    },
  },
  {
    files: ['**/library-return.js'],
    languageOptions: { sourceType: 'script' },
  },
];
