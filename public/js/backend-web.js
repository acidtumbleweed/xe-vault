// The page's way to a web server (web/public/index.php): signing in, then the one vault the account has. The same
// calls as backend.js (the `drive` argument is the account's, and ignored), so store.js and app.js don't know the
// difference. The server keeps files and a hash of the sign-in secret; it never sees the password or the key.
// webBackend(url) is the same against another server, for the desktop app syncing a drive with an account there:
// signed in with the drive (device.js) for a token, which every call then carries.

import { client } from './http.js';

/** A backend for the server at `base` ('' = the page's own). A sign-in's token (another server) is kept in `c.token`. */
export function webBackend(base = '') {
  const c = client(base);
  /** A sign-in answer: the token, when the server gave one (token mode), is kept for the calls after. */
  const signedIn = (r) => { if (typeof r.token === 'string') c.token = r.token; return r; };
  return {
    kind: 'web',
    base,
    /** Who's signed in, if anyone ({name, admin}, null for nobody), the server's rule for new accounts ({signup}: open | invite | off), and whether the first account made becomes the admin ({firstAdmin}). */
    me: () => c.get('/api/me'),
    /** Whether an invite code is good: {ok} (an error with the server's words when it isn't). */
    invite: (code) => c.post('/api/invite', { code }),
    /** What to stretch the password with before signing in: {salt, ops, mem} (a made-up salt for a name that isn't an account). */
    kdf: (name) => c.post('/api/kdf', { name }),
    /** Signs in with the secret made from the stretched password (format.js loginSecret): {name, admin}. */
    login: async (name, secret) => signedIn(await c.post('/api/login', { name, secret })),
    /** A new account: its name, the invite code (null when the server asks for none), its vault's head, its sign-in secret: {name, admin}. */
    join: async (name, code, head, secret) => signedIn(await c.post('/api/join', { name, ...(code === null ? {} : { code }), head, secret })),
    logout: () => c.fetch('/api/logout', { method: 'POST', headers: c.headers(), keepalive: true }).catch(() => {}).finally(() => { c.token = null; }),
    head: async () => (await c.post('/api/head')).head,
    /** The same vault's head with a new password; `secrets` {old, new} are the sign-in secrets, checked and kept. */
    putHead: async (drive, head, create, readme = '', secrets = null) => (await c.post('/api/head/put', { head, ...secrets })).head,
    items: async () => (await c.post('/api/items')).items,
    getItem: (drive, name) => c.postText('/api/items/get', { name }),
    putItem: async (drive, name, text, was) => (await c.postLine('/api/items/put', { name, was }, text)).meta,
    deleteItem: (drive, name) => c.post('/api/items/delete', { name }),
    /** A drive as the way in (device.js): a challenge to sign, the sign-in with the signature, an account made for the drive. */
    device: {
      challenge: async (pub) => (await c.post('/api/device/challenge', { pub })).challenge,
      /** {name, admin, box, nonce}: the account's key sealed for the drive; {unknown: true} when the drive opens nothing here yet. */
      login: async (pub, sig) => signedIn(await c.post('/api/device/login', { pub, sig })),
      /** An account for the drive: named `name` (or by the server when ''), with the drive's own head and sign-in secret, its key sealed for the drive. */
      join: async ({ pub, sig, name, code, head, secret, box, nonce, device }) => signedIn(await c.post('/api/device/join', { pub, sig, name, ...(code ? { code } : {}), head, secret, box, nonce, device })),
    },
    /** The drives that open this account (signed in): listed ({devices, driveOnly}), one more (its signature, the key sealed for it), one fewer. */
    devices: {
      list: () => c.post('/api/devices'),
      add: ({ pub, sig, box, nonce, device }) => c.post('/api/devices/add', { pub, sig, box, nonce, device }),
      remove: (pub) => c.post('/api/devices/remove', { pub }),
    },
    /** A new name for this account: {name}. */
    rename: (name) => c.post('/api/account/rename', { name }),
    /** Whether this account opens with one of its drives alone (a name and password refused): {driveOnly}. */
    driveOnly: (on) => c.post('/api/account/drive-only', { on }),
    /** This account and everything of it, gone; `secret` is the sign-in secret of its password, asked again: {ok}. */
    deleteAccount: (secret) => c.post('/api/account/delete', { secret }),
    /** Every other session of this account ends: {ended}. */
    endOtherSessions: () => c.post('/api/sessions/end-others'),
    /** The admin's (admin.js): the server's facts for the Server panel, the sign-up rule, an invite, an account removed. */
    admin: {
      state: () => c.post('/api/admin'),
      signup: (rule) => c.post('/api/admin/signup', { rule }),
      invite: (days) => c.post('/api/admin/invite', { days }),
      remove: (name) => c.post('/api/admin/remove', { name }),
    },
  };
}

export const backend = webBackend();
