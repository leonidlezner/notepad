import { csrfToken } from './identity.js';

const statusLine = document.getElementById('status');

let statusTimer = null;
let unreachable = false;

const SHOW_AFTER_MS = 300;
const MIN_VISIBLE_MS = 300;
let pending = 0;
let showTimer = null;
let hideTimer = null;
let shownAt = 0;

function progressStart() {
  pending += 1;
  if (pending > 1 || hideTimer) {
    clearTimeout(hideTimer);
    hideTimer = null;
    return;
  }
  showTimer = setTimeout(() => {
    showTimer = null;
    shownAt = Date.now();
    document.getElementById('progress').hidden = false;
  }, SHOW_AFTER_MS);
}

function progressEnd() {
  pending -= 1;
  if (pending > 0) return;
  if (showTimer) {
    clearTimeout(showTimer);
    showTimer = null;
    return;
  }
  hideTimer = setTimeout(() => {
    hideTimer = null;
    document.getElementById('progress').hidden = true;
  }, Math.max(0, MIN_VISIBLE_MS - (Date.now() - shownAt)));
}

export async function api(method, url, data, signal) {
  if (!/^\/api\/[\w/-]*$/.test(url)) throw new Error(`Refusing request to ${url}`);
  const options = { method, headers: { 'X-CSRF-Token': csrfToken } };
  if (signal) options.signal = signal;
  if (data !== undefined) {
    options.headers['Content-Type'] = 'application/json';
    options.body = JSON.stringify(data);
  }
  progressStart();
  try {
    let response;
    try {
      response = await fetch(url, options);
    } catch (error) {
      if (error.name === 'AbortError') return { status: 0, ok: false, data: null };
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
  } finally {
    progressEnd();
  }
}

export function setStatus(message, isError = false) {
  clearTimeout(statusTimer);
  if (isError && unreachable) message = 'Server not reachable';
  statusLine.textContent = message;
  statusLine.className = isError ? 'error' : '';
  if (message) statusTimer = setTimeout(() => setStatus(''), 4000);
}
