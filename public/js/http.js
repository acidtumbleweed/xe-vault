// The page's few HTTP calls, shared by the backends: JSON in and out, one JSON line + bytes for an item or a file,
// the header every POST carries (X-Xe-Vault: 1, which a form on another site can't send), and the server's words
// when something is refused.

export class BackendError extends Error {
  constructor(message, status) { super(message); this.status = status; }
}

/** Called with the server's words when the vault is gone from under the page: a drive unplugged, a session over. */
export const hooks = { gone: null };

const json = { 'Content-Type': 'application/json', 'X-Xe-Vault': '1' };
const octet = { 'Content-Type': 'application/octet-stream', 'X-Xe-Vault': '1' };

/** A fetch's response (or its promise), or a BackendError with the server's words. */
export async function check(pending) {
  const res = await pending;
  if (res.ok) return res;
  let data = null;
  try { data = await res.json(); } catch { /* not JSON */ }
  const message = (typeof data?.error === 'string' ? data.error : null) || `${res.status} ${res.statusText}`;
  if (res.status === 401 || (res.status === 404 && /plugged in/.test(message))) hooks.gone?.(message);
  throw new BackendError(message, res.status);
}
export const get = async (url) => (await check(fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' }))).json();
export const post = async (url, body) => (await check(fetch(url, { method: 'POST', headers: json, body: JSON.stringify(body ?? {}) }))).json();
export const postLine = async (url, line, bytes) => (await check(fetch(url, { method: 'POST', headers: octet, body: new Blob([`${JSON.stringify(line)}\n`, bytes]) }))).json();
export const postText = async (url, body) => (await check(fetch(url, { method: 'POST', headers: json, body: JSON.stringify(body ?? {}) }))).text();
export const postBytes = async (url, body) => new Uint8Array(await (await check(fetch(url, { method: 'POST', headers: json, body: JSON.stringify(body ?? {}) }))).arrayBuffer());
