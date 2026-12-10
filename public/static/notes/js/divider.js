// A draggable divider: mouse drag, arrow keys and (when `reset` is given) a double-click reset. The caller owns the
// geometry and the clamping. Imports nothing; `root` is the event target the drag listens on (the document).
//
// config: { axis: 'x' | 'y', keys: [shrinkKey, growKey], step, size: { read(), write(value), store() },
//           fromPointer(pointer, grab), reset?, grabFrom? }
// `grabFrom()` gives the coordinate the grab offset is measured from at mouse down (default: the divider's own start edge).
// The size is stored when a drag ends, on a key press and on a reset, never while dragging.
export function wireDivider(element, { axis, keys, step, size, fromPointer, reset, grabFrom }, { root }) {
  const horizontal = axis === 'x';
  const pointerOf = (event) => (horizontal ? event.clientX : event.clientY);

  element.addEventListener('mousedown', (event) => {
    event.preventDefault();
    const rect = element.getBoundingClientRect();
    const origin = grabFrom ? grabFrom() : (horizontal ? rect.left : rect.top);
    const grab = pointerOf(event) - origin;
    const onMove = (moved) => size.write(fromPointer(pointerOf(moved), grab));
    const onUp = () => {
      root.removeEventListener('mousemove', onMove);
      root.removeEventListener('mouseup', onUp);
      size.store();
    };
    root.addEventListener('mousemove', onMove);
    root.addEventListener('mouseup', onUp);
  });

  element.addEventListener('keydown', (event) => {
    const index = keys.indexOf(event.key);
    if (index < 0) return;
    event.preventDefault();
    size.write(size.read() + (index === 1 ? step : -step));
    size.store();
  });

  if (reset) {
    element.addEventListener('dblclick', () => {
      reset();
      size.store();
    });
  }
}
