import { csrfToken, el } from './state.js';

let statusTimer = null;
let unreachable = false;

export async function api(method, url, data) {
  if (!/^\/api\/[\w/-]*$/.test(url)) throw new Error(`Refusing request to ${url}`);
  const options = { method, headers: { 'X-CSRF-Token': csrfToken } };
  if (data !== undefined) {
    options.headers['Content-Type'] = 'application/json';
    options.body = JSON.stringify(data);
  }
  let response;
  try {
    response = await fetch(url, options);
  } catch {
    unreachable = true;
    return { status: 0, ok: false, data: null };
  }
  unreachable = false;
  if (response.status === 401) {
    window.location.href = '/accounts/login/';
    throw new Error('not authenticated');
  }
  const json = response.status === 204 ? null : await response.json().catch(() => null);
  return { status: response.status, ok: response.ok, data: json };
}

export function setStatus(message, isError = false) {
  clearTimeout(statusTimer);
  if (isError && unreachable) message = 'Server not reachable';
  el.status.textContent = message;
  el.status.className = isError ? 'error' : '';
  if (message) statusTimer = setTimeout(() => setStatus(''), 4000);
}
