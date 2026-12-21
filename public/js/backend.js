// The page's way to the file store on this computer (public/index.php): drives, a vault's head, its items, and the
// desktop's file dialogs' paths. Nothing here knows what's inside an item. backend-web.js is the same set of calls to
// a web server; store.js and app.js work with either.

import { get, post, postLine, postText, postBytes } from './http.js';

export const backend = {
  kind: 'drive',
  /** The drives plugged in: {drives: [{path, name, writable, vault, id, passwords, saved, files}], desktop}. */
  drives: () => get('/api/drives'),
  /** vault.json of a drive, or null when it has none. */
  head: async (drive) => (await post('/api/head', { drive })).head,
  /** Writes vault.json: a new vault (`create`, with the README beside it) or the same vault's head with a new password (the sign-in secrets are a web server's business). */
  putHead: async (drive, head, create, readme = '', secrets = null) => (await post('/api/head/put', { drive, head, create, readme })).head,
  /** This app's items in the vault: [{name, label, saved, bytes, locked}]. */
  items: async (drive) => (await post('/api/items', { drive })).items,
  /** An item's text. */
  getItem: (drive, name) => postText('/api/items/get', { drive, name }),
  /** Writes an item; `was` is the `saved` read before ('' for none, null for no check). A 409 means it changed meanwhile. */
  putItem: async (drive, name, text, was) => (await postLine('/api/items/put', { drive, name, was }, text)).meta,
  deleteItem: (drive, name) => post('/api/items/delete', { drive, name }),
  /** The bytes of a file on this computer (a path the desktop's file dialog gave). */
  readFile: (path) => postBytes('/api/read', { path }),
  /** Bytes written to a path the desktop's save dialog gave: {path, bytes}. */
  writeFile: (path, bytes) => postLine('/api/write', { path }, bytes),
};
