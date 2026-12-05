// Stands in for @excalidraw/mermaid-to-excalidraw in our bundle: the Mermaid import dialog is the only user of it, and
// its dependency stack (mermaid, langium, chevrotain, katex) is large and has open advisories. The dialog reports this error.
export async function parseMermaidToExcalidraw() {
  throw new Error('Mermaid import is not available in this build.');
}
