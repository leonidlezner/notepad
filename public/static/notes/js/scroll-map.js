// Pure math for scroll sync: maps between editor source lines and preview scroll positions.
// A block is { startLine, endLine, top, height }: source lines [startLine, endLine) (1-based) and the block's
// position in the preview's scroll coordinates. Lines are floats: the fraction is the position inside the line.

export function previewTopForLine(line, blocks) {
  if (!blocks.length) return null;
  const whole = Math.floor(line);
  if (whole < blocks[0].startLine) return 0;
  for (let i = 0; i < blocks.length; i++) {
    const block = blocks[i];
    if (whole >= block.startLine && whole < block.endLine) {
      const span = block.endLine - block.startLine;
      return block.top + ((line - block.startLine) / span) * block.height;
    }
    const next = blocks[i + 1];
    if (whole >= block.endLine && (!next || whole < next.startLine)) {
      return next ? next.top : block.top + block.height;
    }
  }
  const last = blocks[blocks.length - 1];
  return last.top + last.height;
}

export function lineForPreviewTop(scrollTop, blocks) {
  if (!blocks.length) return null;
  if (scrollTop < blocks[0].top) return 1;
  for (let i = 0; i < blocks.length; i++) {
    const block = blocks[i];
    if (scrollTop >= block.top && scrollTop < block.top + block.height) {
      const span = block.endLine - block.startLine;
      return block.startLine + ((scrollTop - block.top) / block.height) * span;
    }
    const next = blocks[i + 1];
    if (scrollTop >= block.top + block.height && next && scrollTop < next.top) {
      return next.startLine;
    }
  }
  return blocks[blocks.length - 1].endLine;
}

export function scrollFraction(scrollTop, scrollHeight, clientHeight) {
  const range = scrollHeight - clientHeight;
  if (range <= 0) return 0;
  return Math.min(1, Math.max(0, scrollTop / range));
}

export function scrollTopForFraction(fraction, scrollHeight, clientHeight) {
  const clamped = Math.min(1, Math.max(0, fraction));
  return clamped * Math.max(0, scrollHeight - clientHeight);
}
