// The page the Excalidraw library site opens in a new tab after "Add to Excalidraw" (it is Excalidraw's
// libraryReturnUrl, see types/excalidraw.js). It hands the returned address (#addLibrary=<url>&token=<id>) to the
// drawing tab that showed the Browse link, over a BroadcastChannel, and closes itself once that tab has taken it.
// This works in every browser, unlike returning into a named tab.
const SENT = 'The library was sent to your drawing. You can close this tab.';
const NOT_FOUND = 'Could not find the drawing tab. Open the drawing in Notebook and add the library again.';

const status = document.getElementById('status');
const hash = window.location.hash;

if (!new URLSearchParams(hash.slice(1)).get('addLibrary')) {
  status.textContent = NOT_FOUND;
} else {
  const channel = new BroadcastChannel('notebook-library');
  let sent = false;
  channel.onmessage = (event) => {
    if (!event.data || event.data.type !== 'ack') return;
    sent = true;
    status.textContent = SENT;
    window.close();
  };
  channel.postMessage({ type: 'add', hash });
  setTimeout(() => {
    if (!sent) status.textContent = NOT_FOUND;
  }, 3000);
}
