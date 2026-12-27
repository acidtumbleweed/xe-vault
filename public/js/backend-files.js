// A drive the browser was handed: the files the person picked from the stick plugged into a phone or computer
// (xe-vault/vault.json and the items in xe-vault/com.acidtumbleweed.xevault), as a backend the store reads like any
// other. A browser can read a drive it's given and not write it, so every write is refused with a sentence; the
// vault is opened in this browser alone, and nothing is sent anywhere. The same calls as backend.js (the `drive`
// argument is ignored: there's one drive, the files given). A browser never shows a page the drives plugged in: the
// person hands it the drive (a folder pick finds the vault anywhere under it, `ours`), and where the File System
// Access API exists (Chromium: computers, and Android since Chrome 132; not Safari or Firefox) the drive's folder
// handle can be remembered in this browser (IndexedDB: the folder's name and the browser's permission to read it,
// nothing of the vault), so next time one tap and the browser's permission prompt open it (`filesOfHandle`).

import * as fmt from './format.js';

export const CANT_WRITE = 'A browser can read the drive it was handed, not write it: changes are made on the desktop app, or in an account on this server.';

/** The backend over picked files: vault.json (required to open) and the .xev items (what the vault holds). */
export function filesBackend(files) {
  let head = null;
  const items = new Map();
  for (const f of ours(files)) {
    if (f.name === 'vault.json') head = f;
    const m = /^([a-z0-9-]+)\.xev$/i.exec(f.name);
    if (m) items.set(m[1], f);
  }
  const cant = async () => { throw new Error(CANT_WRITE); };
  return {
    kind: 'files',
    /** Whether a vault.json is among the files; how many items are. */
    hasHead: head !== null,
    count: items.size,
    head: async () => {
      if (!head) throw new Error('Pick the drive\'s xe-vault/vault.json too: it opens the items.');
      let h;
      try { h = fmt.checkHead(JSON.parse(await head.text())); } catch { throw new Error(`${head.name} isn't a vault's vault.json: pick the one in the drive's xe-vault folder.`); }
      return h;
    },
    items: async () => [...items].map(([name, f]) => ({ name, label: '', saved: '', bytes: f.size, locked: false })),
    getItem: async (drive, name) => {
      const f = items.get(name);
      if (!f) throw new Error(`The drive's ${name}.xev wasn't among the files picked.`);
      return f.text();
    },
    putHead: cant,
    putItem: cant,
    deleteItem: cant,
  };
}

/**
 * Of the files given, this app's: vault.json and the .xev items. Picked as a folder (the drive, or its xe-vault folder:
 * webkitRelativePath says where each file was), only xe-vault/vault.json and the items under com.acidtumbleweed.xevault
 * count, so another app's items on the same drive, which share the vault's key, aren't taken for ours. Picked one by one
 * (no path), a file counts by its name.
 */
export function ours(files) {
  return [...files].filter((f) => {
    const rel = f.webkitRelativePath || '';
    if (f.name === 'vault.json') return rel === '' || /(^|\/)xe-vault\/vault\.json$/.test(rel);
    if (/\.xev$/i.test(f.name)) return rel === '' || /(^|\/)com\.acidtumbleweed\.xevault\/[^/]+$/.test(rel);
    return false;
  });
}

// region a drive as a folder handle (the File System Access API), remembered in this browser

/** Whether this browser can hand a page a folder it can ask for again (Chromium). */
export const canHandle = typeof window !== 'undefined' && typeof window.showDirectoryPicker === 'function';

/**
 * The vault's files under a folder handle: the handle may be the drive itself, its xe-vault folder, or a folder with
 * the drive in it (the first xe-vault/vault.json found wins). Returns {name: the handle's, files}; throws when none is there.
 */
export async function filesOfHandle(dir) {
  const vault = await findVault(dir);
  if (!vault) throw new Error(`No vault on ${dir.name}: no xe-vault folder with a vault.json in it.`);
  const files = [await (await vault.getFileHandle('vault.json')).getFile()];
  let items = null;
  try { items = await vault.getDirectoryHandle('com.acidtumbleweed.xevault'); } catch { /* no items yet */ }
  if (items) for await (const [name, h] of items) if (h.kind === 'file' && /^[a-z0-9-]+\.xev$/i.test(name)) files.push(await h.getFile());
  return { name: dir.name, files };
}
async function findVault(dir) {
  const has = async (d, name) => { try { await d.getFileHandle(name); return true; } catch { return false; } };
  const sub = async (d, name) => { try { return await d.getDirectoryHandle(name); } catch { return null; } };
  if (await has(dir, 'vault.json')) return dir;
  const own = await sub(dir, 'xe-vault');
  if (own && await has(own, 'vault.json')) return own;
  for await (const [, h] of dir) {
    if (h.kind !== 'directory') continue;
    const deeper = await sub(h, 'xe-vault');
    if (deeper && await has(deeper, 'vault.json')) return deeper;
  }
  return null;
}

const DB = 'xe-vault';
const STORE = 'drives';
function db() {
  return new Promise((res, rej) => {
    const r = indexedDB.open(DB, 1);
    r.onupgradeneeded = () => r.result.createObjectStore(STORE);
    r.onsuccess = () => res(r.result);
    r.onerror = () => rej(r.error);
  });
}
async function tx(mode, run) {
  const d = await db();
  try {
    return await new Promise((res, rej) => {
      const t = d.transaction(STORE, mode);
      const req = run(t.objectStore(STORE));
      t.oncomplete = () => res(req?.result);
      t.onerror = () => rej(t.error);
      t.onabort = () => rej(t.error);
    });
  } finally { d.close(); }
}
/** The drives remembered in this browser: [{name, handle}], by name. */
export async function rememberedDrives() {
  if (!canHandle || typeof indexedDB === 'undefined') return [];
  try {
    const [keys, handles] = await Promise.all([tx('readonly', (s) => s.getAllKeys()), tx('readonly', (s) => s.getAll())]);
    return keys.map((name, i) => ({ name: String(name), handle: handles[i] })).filter((x) => x.handle && typeof x.handle.requestPermission === 'function');
  } catch { return []; }
}
/** Remembers a drive's folder handle under its name (a handle is what the browser lets a page keep; no path, no contents). */
export const rememberDrive = (handle) => tx('readwrite', (s) => s.put(handle, handle.name));
export const forgetRemembered = (name) => tx('readwrite', (s) => s.delete(name));

// endregion
