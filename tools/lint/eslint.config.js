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

const rules = {
  eqeqeq: ['error', 'always'],
  'no-var': 'error',
  'prefer-const': 'error',
  'no-unused-vars': ['error', { args: 'after-used', caughtErrors: 'none' }],
};

export default [
  { ignores: ['node_modules/**'] },
  js.configs.recommended,
  {
    ignores: ['tests/js/**'],
    languageOptions: {
      ecmaVersion: 2023,
      sourceType: 'module',
      globals: { ...globals.browser, ...appGlobals },
    },
    rules,
  },
  {
    // The node drivers of the module tests (tests/RunsNode.php): node globals, no browser globals.
    files: ['tests/js/**/*.mjs'],
    languageOptions: {
      ecmaVersion: 2023,
      sourceType: 'module',
      globals: globals.node,
    },
    rules,
  },
  {
    files: ['**/library-return.js'],
    languageOptions: { sourceType: 'script' },
  },
];
