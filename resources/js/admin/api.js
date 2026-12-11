// Client API : session cookie + CSRF, Idempotency-Key sur les écritures, erreurs à code stable.
import { reactive } from 'vue';

export const net = reactive({ online: navigator.onLine });
window.addEventListener('online', () => (net.online = true));
window.addEventListener('offline', () => (net.online = false));

export class ApiError extends Error {
  constructor(status, body) {
    super(body?.error?.message || 'Erreur réseau. Réessayez.');
    this.status = status;
    this.code = body?.error?.code || 'network';
    this.fields = body?.error?.fields || {};
  }
}

function xsrf() {
  const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
  return m ? decodeURIComponent(m[1]) : '';
}

function uuid() {
  return (crypto.randomUUID ? crypto.randomUUID() : Date.now().toString(36) + Math.random().toString(36).slice(2)).replace(/[^A-Za-z0-9-]/g, '');
}

let onUnauthorized = () => {};
export function setUnauthorizedHandler(fn) { onUnauthorized = fn; }

export async function api(method, path, body, opts = {}) {
  const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(opts.headers || {}) };
  const isForm = body instanceof FormData;
  if (body && !isForm) headers['Content-Type'] = 'application/json';
  if (method !== 'GET') {
    if (!xsrf()) await fetch('/api/v1/auth/csrf', { credentials: 'same-origin' });
    headers['X-XSRF-TOKEN'] = xsrf();
    headers['Idempotency-Key'] = opts.idempotencyKey || uuid();
  }
  let res;
  try {
    res = await fetch('/api/v1' + path, { method, headers, credentials: 'same-origin', body: body ? (isForm ? body : JSON.stringify(body)) : undefined });
  } catch (e) {
    throw new ApiError(0, { error: { code: 'network', message: 'Connexion impossible. Vos saisies sont conservées : réessayez.' } });
  }
  const ct = res.headers.get('Content-Type') || '';
  const data = ct.includes('json') ? await res.json().catch(() => null) : null;
  if (!res.ok) {
    if (res.status === 401 && !opts.allow401) onUnauthorized();
    throw new ApiError(res.status, data);
  }
  return data;
}

export const get = (p, o) => api('GET', p, null, o);
export const post = (p, b, o) => api('POST', p, b || {}, o);
export const put = (p, b, o) => api('PUT', p, b || {}, o);
export const del = (p, o) => api('DELETE', p, {}, o);

export function qs(params) {
  const s = new URLSearchParams();
  Object.entries(params || {}).forEach(([k, v]) => {
    if (v === undefined || v === null || v === '') return;
    if (Array.isArray(v)) v.forEach((x) => s.append(k + '[]', x));
    else s.append(k, v);
  });
  const out = s.toString();
  return out ? '?' + out : '';
}

/** Téléchargement d'un export réel (CSV filtré) via le navigateur. */
export function download(path, params) {
  const p = { ...(params || {}), format: 'csv' };
  window.location.href = '/api/v1' + path + qs(p);
}

export const fmt = {
  xof: (n) => (n === null || n === undefined ? '—' : new Intl.NumberFormat('fr-FR').format(n).replace(/ | /g, ' ') + ' F CFA'),
  int: (n) => (n === null || n === undefined ? '—' : new Intl.NumberFormat('fr-FR').format(n).replace(/ | /g, ' ')),
  date: (d) => (d ? new Date(d).toLocaleDateString('fr-FR', { timeZone: 'Africa/Abidjan' }) : '—'),
  dt: (d) => (d ? new Date(d).toLocaleString('fr-FR', { timeZone: 'Africa/Abidjan', hour12: false, day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) + ' GMT' : '—'),
  pct: (n) => (n === null || n === undefined ? '—' : String(n).replace('.', ',') + ' %'),
  size: (b) => (b > 1048576 ? (b / 1048576).toFixed(1) + ' Mo' : Math.ceil(b / 1024) + ' Ko'),
};
