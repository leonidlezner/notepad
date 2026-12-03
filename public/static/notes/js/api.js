import { csrfToken, el } from './state.js';

let statusTimer = null;

export async function api(method, url, data) {
  const options = { method, headers: { 'X-CSRF-Token': csrfToken } };
  if (data !== undefined) {
    options.headers['Content-Type'] = 'application/json';
    options.body = JSON.stringify(data);
  }
  const response = await fetch(url, options);
  if (response.status === 401) {
    window.location.href = '/accounts/login/';
    throw new Error('not authenticated');
  }
  const json = response.status === 204 ? null : await response.json().catch(() => null);
  return { status: response.status, ok: response.ok, data: json };
}

export function setStatus(message, isError = false) {
  clearTimeout(statusTimer);
  el.status.textContent = message;
  el.status.className = isError ? 'error' : '';
  if (message) statusTimer = setTimeout(() => setStatus(''), 4000);
}
