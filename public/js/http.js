// The page's few HTTP calls, shared by the backends: JSON in and out, one JSON line + bytes for an item or a file,
// the header every POST carries (X-Xe-Vault: 1, which a form on another site can't send), and the server's words
// when something is refused. client() makes the same calls against another server (the desktop app syncing with
// the web): a URL, a token in a header instead of the page's cookie, and no say over this page's lock.

export class BackendError extends Error {
  constructor(message, status) { super(message); this.status = status; }
}

/** Called with the server's words when the vault is gone from under the page: a drive unplugged, a session over. */
export const hooks = { gone: null };

/**
 * The calls against one server. base '' is the page's own (the cookie signs it in); a URL is another server, which
 * the token (X-Xe-Vault-Token, set by its sign-in) signs in to, and whose 401 is that server's business, not this page's.
 */
export function client(base = '', token = null) {
  const c = {
    base,
    token,
    headers(type) {
      const h = { 'X-Xe-Vault': '1' };
      if (type) h['Content-Type'] = type;
      if (c.token) h['X-Xe-Vault-Token'] = c.token;
      return h;
    },
    async check(pending) {
      const res = await pending;
      if (res.ok) return res;
      let data = null;
      try { data = await res.json(); } catch { /* not JSON */ }
      const message = (typeof data?.error === 'string' ? data.error : null) || `${res.status} ${res.statusText}`;
      if (base === '' && (res.status === 401 || (res.status === 404 && /plugged in/.test(message)))) hooks.gone?.(message);
      const e = new BackendError(message, res.status);
      if (data && typeof data === 'object') e.data = data;
      throw e;
    },
    fetch: (path, init) => fetch(base + path, { credentials: base === '' ? 'same-origin' : 'omit', ...init }).catch((e) => {
      throw new BackendError(base === '' ? `The server can't be reached: ${e.message}` : `${base} can't be reached: ${e.message}`, 0);
    }),
    get: async (url) => (await c.check(c.fetch(url, { headers: { Accept: 'application/json', ...c.headers() }, cache: 'no-store' }))).json(),
    post: async (url, body) => (await c.check(c.fetch(url, { method: 'POST', headers: c.headers('application/json'), body: JSON.stringify(body ?? {}) }))).json(),
    postLine: async (url, line, bytes) => (await c.check(c.fetch(url, { method: 'POST', headers: c.headers('application/octet-stream'), body: new Blob([`${JSON.stringify(line)}\n`, bytes]) }))).json(),
    postText: async (url, body) => (await c.check(c.fetch(url, { method: 'POST', headers: c.headers('application/json'), body: JSON.stringify(body ?? {}) }))).text(),
    postBytes: async (url, body) => new Uint8Array(await (await c.check(c.fetch(url, { method: 'POST', headers: c.headers('application/json'), body: JSON.stringify(body ?? {}) }))).arrayBuffer()),
  };
  return c;
}

const own = client();
export const check = own.check;
export const get = own.get;
export const post = own.post;
export const postLine = own.postLine;
export const postText = own.postText;
export const postBytes = own.postBytes;
