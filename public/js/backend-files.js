// A drive the browser was handed: the files the person picked from the stick plugged into a phone or computer
// (xe-vault/vault.json and the items in xe-vault/com.acidtumbleweed.xevault), as a backend the store reads like any
// other. A browser can read a drive it's given and not write it, so every write is refused with a sentence; the
// vault is opened in this browser alone, and nothing is sent anywhere. The same calls as backend.js (the `drive`
// argument is ignored: there's one drive, the files given). A browser never shows a page the drives plugged in: the
// person hands it the drive (a folder pick finds the vault anywhere under it, `ours`), and where the File System
// Access API exists (Chromium: computers, and Android since Chrome 132; not Safari or Firefox) the drive's folder
// handle can be remembered in this browser (IndexedDB: the folder's name and the browser's permission to read it,
// nothing of the vault): the drive, or the folder drives appear in. From then on the page scans what it was allowed to
// look at (`lookAt`, `vaultsUnder`) and lists the vaults it finds there, so nothing pops up until the person asks.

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
 * The vaults under a folder handle: the handle may be a drive (xe-vault/vault.json on it), its xe-vault folder itself,
 * or the folder drives appear in (/run/media/<you>, /media, /Volumes, a phone's storage: each drive under it with a vault
 * counts). Answers [{name: the drive's folder, vault: its xe-vault folder's handle, items: how many .xev}], by name.
 */
export async function vaultsUnder(dir) {
  const own = await vaultIn(dir);
  if (own) return [own];
  const out = [];
  for await (const [, h] of dir) {
    if (h.kind !== 'directory') continue;
    const v = await vaultIn(h);
    if (v) out.push(v);
  }
  return out.sort((a, b) => a.name.localeCompare(b.name));
}
/** The vault in a folder: the folder is xe-vault itself (vault.json in it) or holds xe-vault/vault.json; else null. */
async function vaultIn(dir) {
  const has = async (d, name) => { try { await d.getFileHandle(name); return true; } catch { return false; } };
  let vault = null;
  if (await has(dir, 'vault.json')) vault = dir;
  else { try { const sub = await dir.getDirectoryHandle('xe-vault'); if (await has(sub, 'vault.json')) vault = sub; } catch { /* no xe-vault folder */ } }
  if (!vault) return null;
  let items = 0;
  for (const h of await itemHandles(vault)) if (h) items++;
  return { name: dir.name || vault.name, vault, items };
}
async function itemHandles(vault) {
  const out = [];
  try { for await (const [name, h] of await vault.getDirectoryHandle('com.acidtumbleweed.xevault')) if (h.kind === 'file' && /^[a-z0-9-]+\.xev$/i.test(name)) out.push(h); } catch { /* no items yet */ }
  return out;
}
/** A vault's files from its xe-vault folder's handle: vault.json and the items. */
export async function filesOfVault(vault) {
  const files = [await (await vault.getFileHandle('vault.json')).getFile()];
  for (const h of await itemHandles(vault)) files.push(await h.getFile());
  return files;
}
/** The first vault's files under a folder handle: {name, files}; throws when none is there. */
export async function filesOfHandle(dir) {
  const [first] = await vaultsUnder(dir);
  if (!first) throw new Error(`No vault on ${dir.name || 'that folder'}: no xe-vault folder with a vault.json in it.`);
  return { name: first.name, files: await filesOfVault(first.vault) };
}
/**
 * What a remembered folder shows right now, with no prompt: {state, drives}. 'ready': the browser may read it (its
 * permission was kept) and `drives` is what's under it now; 'ask': a tap and the browser's prompt come first; 'gone':
 * not plugged in, or moved; 'denied'. This is the scan a page can do by itself: look where it was once allowed to.
 */
export async function lookAt(handle) {
  let perm = 'prompt';
  try { perm = await handle.queryPermission({ mode: 'read' }); } catch { /* no such method: ask */ }
  if (perm === 'denied') return { state: 'denied', drives: [] };
  if (perm !== 'granted') return { state: 'ask', drives: [] };
  try { return { state: 'ready', drives: await vaultsUnder(handle) }; } catch (e) {
    return { state: e?.name === 'NotFoundError' ? 'gone' : 'ask', drives: [] };
  }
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
export const rememberDrive = (handle) => tx('readwrite', (s) => s.put(handle, handle.name || 'folder'));
export const forgetRemembered = (name) => tx('readwrite', (s) => s.delete(name));

// endregion
