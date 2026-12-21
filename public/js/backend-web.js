// The page's way to a web server (web/public/index.php): signing in, then the one vault the account has. The same
// calls as backend.js (the `drive` argument is the account's, and ignored), so store.js and app.js don't know the
// difference. The server keeps files and a hash of the sign-in secret; it never sees the password or the key.

import { get, post, postLine, postText } from './http.js';

export const backend = {
  kind: 'web',
  /** Who's signed in, if anyone: {name} or {name: null}. */
  me: () => get('/api/me'),
  /** An invite's name, to join with: {name}. */
  invite: (token) => post('/api/invite', { token }),
  /** What to stretch the password with before signing in: {salt, ops, mem} (a made-up salt for a name that isn't an account). */
  kdf: (name) => post('/api/kdf', { name }),
  /** Signs in with the secret made from the stretched password (format.js loginSecret): {name}. */
  login: (name, secret) => post('/api/login', { name, secret }),
  /** A new account from an invite: its vault's head, its sign-in secret: {name}. */
  join: (token, head, secret) => post('/api/join', { token, head, secret }),
  logout: () => fetch('/api/logout', { method: 'POST', headers: { 'X-Xe-Vault': '1' }, keepalive: true }).catch(() => {}),
  head: async () => (await post('/api/head')).head,
  /** The same vault's head with a new password; `secrets` {old, new} are the sign-in secrets, checked and kept. */
  putHead: async (drive, head, create, readme = '', secrets = null) => (await post('/api/head/put', { head, ...secrets })).head,
  items: async () => (await post('/api/items')).items,
  getItem: (drive, name) => postText('/api/items/get', { name }),
  putItem: async (drive, name, text, was) => (await postLine('/api/items/put', { name, was }, text)).meta,
  deleteItem: (drive, name) => post('/api/items/delete', { name }),
};
