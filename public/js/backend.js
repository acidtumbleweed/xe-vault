// The page's way to the file store (public/index.php on this computer): drives, a vault's head, its items, and the
// desktop's file dialogs' paths. Nothing here knows what's inside an item; the web version of xe-vault swaps this
// module for one that talks to its server (same functions, same answers) and keeps everything else.

export class BackendError extends Error {
  constructor(message, status) { super(message); this.status = status; }
}

const headers = { 'Content-Type': 'application/json', 'X-Xe-Vault': '1' };
const octet = { 'Content-Type': 'application/octet-stream', 'X-Xe-Vault': '1' };

/** A fetch's response (or its promise), or a BackendError with the server's words. */
async function check(pending) {
  const res = await pending;
  if (res.ok) return res;
  let data = null;
  try { data = await res.json(); } catch { /* not JSON */ }
  const message = (typeof data?.error === 'string' ? data.error : null) || `${res.status} ${res.statusText}`;
  if (res.status === 404 && /plugged in/.test(message)) backend.ongone?.(message);
  throw new BackendError(message, res.status);
}
const json = async (res) => (await check(res)).json();
const post = (url, body) => json(fetch(url, { method: 'POST', headers, body: JSON.stringify(body ?? {}) }));
const postLine = (url, line, bytes) => json(fetch(url, { method: 'POST', headers: octet, body: new Blob([`${JSON.stringify(line)}\n`, bytes]) }));

export const backend = {
  /** Called when a drive turns out to be gone (the page locks). */
  ongone: null,
  /** The drives plugged in: {drives: [{path, name, writable, vault, id, passwords, saved, files}], desktop}. */
  drives: () => json(fetch('/api/drives', { headers: { Accept: 'application/json' } })),
  /** vault.json of a drive, or null when it has none. */
  head: async (drive) => (await post('/api/head', { drive })).head,
  /** Writes vault.json: a new vault (`create`, with the README beside it) or the same vault's head with a new password. */
  putHead: async (drive, head, create, readme = '') => (await post('/api/head/put', { drive, head, create, readme })).head,
  /** This app's items in the vault: [{name, label, saved, bytes, locked}]. */
  items: async (drive) => (await post('/api/items', { drive })).items,
  /** An item's text. */
  getItem: async (drive, name) => (await check(fetch('/api/items/get', { method: 'POST', headers, body: JSON.stringify({ drive, name }) }))).text(),
  /** Writes an item; `was` is the `saved` read before ('' for none, null for no check). A 409 means it changed meanwhile. */
  putItem: async (drive, name, text, was) => (await postLine('/api/items/put', { drive, name, was }, text)).meta,
  deleteItem: (drive, name) => post('/api/items/delete', { drive, name }),
  /** The bytes of a file on this computer (a path the desktop's file dialog gave). */
  readFile: async (path) => new Uint8Array(await (await check(fetch('/api/read', { method: 'POST', headers, body: JSON.stringify({ path }) }))).arrayBuffer()),
  /** Bytes written to a path the desktop's save dialog gave: {path, bytes}. */
  writeFile: (path, bytes) => postLine('/api/write', { path }, bytes),
};
