// The vault as the page works with it: unlocked with a password, the key held here in memory and nowhere else, every
// change sealed here and handed to the backend as a file. The same on a drive (the desktop app) or a web host: only
// the backend differs. Each change answers {data, saved} (the whole document, which the page then shows) as a store on
// a server would, and the page needs to know nothing of items.
//
// Two pages on one vault (two windows, or xe-agent's own) can't lose each other's change: every write of the document
// says which `saved` it read (`was`), the backend refuses (409) when the drive has another, and the store reads the
// vault again and says so (onreload, then the error for the person to see).

import { BackendError } from './http.js';
import * as fmt from './format.js';
import * as doc from './document.js';

const tick = () => new Promise((r) => setTimeout(r, 30));
const memzero = (b) => { if (b) fmt.sodium.memzero(b); };

export const store = {
  /** Where the files are: this.backend.js (a drive, through PHP on this computer) or backend-web.js (an account on a server). The page sets it. */
  backend: null,
  drive: null,
  key: null,
  data: null,
  /** The `saved` of the document on the drive ('' when it has none yet): what the next write says it read. */
  saved: '',
  /** Called with {data, saved} when the vault had to be read again (a change refused as stale). */
  onreload: null,

  get unlocked() { return this.key !== null; },

  // region the vault

  /** Opens the vault on a drive (or makes one there with `create`) and reads the document. Argon2id takes a moment. */
  async unlock(drive, password, create = false) {
    try { await fmt.ready; } catch (e) {
      // The one way libsodium.js fails: its WebAssembly can't be compiled here (a webview too old for the CSP's 'wasm-unsafe-eval').
      throw new Error(`This window can't run the vault's cryptography (WebAssembly is blocked): a newer WebKitGTK, or a browser, is needed. ${e.message}`);
    }
    this.lock();
    await tick(); // let the page draw its "a moment" before the main thread is busy
    let key;
    if (create) {
      const v = fmt.newVault(password);
      key = v.key;
      memzero(v.pw);
      try { await this.backend.putHead(drive, v.head, true, fmt.README); } catch (e) { memzero(key); throw e; }
    } else {
      const head = await this.backend.head(drive);
      if (!head) throw new Error('That drive has no vault.');
      key = fmt.openVault(head, password);
    }
    return this.enter(drive, key);
  },

  /** The vault whose key the page has (a web sign-in): reads the document. */
  async enter(drive, key) {
    this.lock();
    this.drive = drive;
    this.key = key;
    try { return await this.load(); } catch (e) { this.lock(); throw e; }
  },

  /** Drops the key. */
  lock() {
    memzero(this.key);
    this.key = null;
    this.drive = null;
    this.data = null;
    this.saved = '';
  },

  /** The vault's password changes; the key, and so the items, stay the same. */
  async changePassword(oldPassword, newPassword) {
    const head = await this.backend.head(this.drive);
    if (!head) throw new Error('That drive has no vault.');
    await tick();
    const oldPw = fmt.stretch(oldPassword, head);
    let check = null;
    try { check = fmt.openVaultWith(head, oldPw); } catch (e) { memzero(oldPw); throw e; }
    const same = fmt.sodium.memcmp(check, this.key);
    memzero(check);
    if (!same) { memzero(oldPw); throw new Error('That isn\'t the vault that\'s open: lock and unlock it first.'); }
    const { head: rewrapped, pw } = fmt.rewrap(head, this.key, newPassword);
    // A web server also checks who's asking and keeps the new sign-in secret; a drive ignores the two.
    const secrets = { old: fmt.loginSecret(oldPw), new: fmt.loginSecret(pw) };
    memzero(oldPw);
    memzero(pw);
    await this.backend.putHead(this.drive, rewrapped, false, '', secrets);
  },

  // endregion

  // region the document

  /** Reads the document (an empty one when the vault has none yet) and puts its file index in step with the file items. */
  async load() {
    const items = await this.backend.items(this.drive);
    const pw = items.find((i) => i.name === doc.NAME);
    let data = doc.blank();
    let saved = '';
    if (pw) {
      const u = fmt.unseal(this.key, await this.backend.getItem(this.drive, doc.NAME));
      try { data = doc.parse(u.data); } finally { memzero(u.data); }
      saved = u.meta.saved;
    }
    const present = items.map((i) => doc.fileId(i.name)).filter(Boolean);
    data = await doc.reconcile(data, present, async (id) => {
      const f = await this.openFileItem(id);
      memzero(f.data);
      return { head: f.head, meta: f.meta };
    });
    this.data = data;
    this.saved = saved;
    return { data, saved };
  },

  /** Writes the whole document; refused and read again when the drive has a newer one. */
  async save(data, reloadWhenStale = true) {
    const clean = doc.clean(data);
    const { text } = fmt.seal(this.key, doc.APP, doc.NAME, doc.LABEL, doc.serialize(clean));
    let meta;
    try {
      meta = await this.backend.putItem(this.drive, doc.NAME, text, this.saved);
    } catch (e) {
      if (e instanceof BackendError && e.status === 409 && reloadWhenStale) this.onreload?.(await this.load());
      throw e;
    }
    this.data = clean;
    this.saved = meta.saved;
    return { data: clean, saved: meta.saved };
  },

  async putEntry(input) {
    const r = doc.putEntry(this.data, input);
    return { ...(await this.save(r.data)), id: r.id };
  },
  deleteEntry(id) { return this.save(doc.deleteEntry(this.data, id)); },
  async putCategory(input) {
    const r = doc.putCategory(this.data, input);
    return { ...(await this.save(r.data)), id: r.id };
  },
  deleteCategory(id) { return this.save(doc.deleteCategory(this.data, id)); },

  // endregion

  // region files

  /** A file goes in: its item first (its name and type inside, under a plain label), then its line in the document. */
  async addFile(name, type, bytes, category = null) {
    const r = doc.addFileLine(this.data, { name, type, size: bytes.length, category });
    const item = doc.itemName(r.file.id);
    const { text } = fmt.seal(this.key, doc.APP, item, doc.FILE_LABEL, doc.fileItem(r.file.name, r.file.type, bytes));
    await this.backend.putItem(this.drive, item, text, '');
    try {
      return { ...(await this.save(r.data, false)), id: r.file.id };
    } catch (e) {
      try { await this.backend.deleteItem(this.drive, item); } catch { /* the line isn't there either */ }
      if (e instanceof BackendError && e.status === 409) this.onreload?.(await this.load());
      throw e;
    }
  },

  /** What the document says of a file (name, notes, category) changes; the bytes stay. */
  async putFile(input) {
    const r = doc.putFile(this.data, input);
    return { ...(await this.save(r.data)), id: r.file.id };
  },

  /** Out of the vault for good: the item first, then the line (the other way round, load() would read it back in). */
  async deleteFile(id) {
    doc.fileLine(this.data, id);
    await this.backend.deleteItem(this.drive, doc.itemName(id));
    return this.save(doc.deleteFileLine(this.data, id));
  },

  /** A file's bytes, with its line: {file, data}. The caller zeroes `data` when done. */
  async getFile(id) {
    const file = doc.fileLine(this.data, id);
    const f = await this.openFileItem(id);
    return { file, data: f.data };
  },

  /** A file item opened: {meta, head: {name, type, size}, data}. */
  async openFileItem(id, drive = this.drive, key = this.key) {
    const u = fmt.unseal(key, await this.backend.getItem(drive, doc.itemName(id)));
    const p = doc.parseFileItem(u.data);
    return { meta: u.meta, head: p.head, data: p.data };
  },

  // endregion

  // region a copy onto another drive

  /**
   * A backup: the document and every file are sealed again with the other drive's vault key (opened with its
   * password, or made there with `create`) and written there; a file only there is removed, so the other drive ends
   * up the same. Other apps' items there stay. Returns {to, passwords, files, bytes, removed}.
   */
  async copyTo(to, password, create = false) {
    if (to === this.drive) throw new Error('That\'s the same drive: pick another one to copy to.');
    const { data } = await this.load();
    await tick();
    let toKey;
    if (create) {
      const v = fmt.newVault(password);
      toKey = v.key;
      memzero(v.pw);
      try { await this.backend.putHead(to, v.head, true, fmt.README); } catch (e) { memzero(toKey); throw e; }
    } else {
      const head = await this.backend.head(to);
      if (!head) throw new Error('That drive has no vault.');
      toKey = fmt.openVault(head, password);
    }
    try {
      let bytes = 0;
      for (const f of data.files) {
        const u = await this.openFileItem(f.id);
        const item = doc.itemName(f.id);
        const { text } = fmt.seal(toKey, doc.APP, item, doc.FILE_LABEL, doc.fileItem(u.head.name, String(u.head.type ?? ''), u.data));
        bytes += u.data.length;
        memzero(u.data);
        await this.backend.putItem(to, item, text, null);
      }
      const ids = new Set(data.files.map((f) => f.id));
      let removed = 0;
      for (const it of await this.backend.items(to)) {
        const id = doc.fileId(it.name);
        if (id && !ids.has(id)) { await this.backend.deleteItem(to, it.name); removed++; }
      }
      await this.backend.putItem(to, doc.NAME, fmt.seal(toKey, doc.APP, doc.NAME, doc.LABEL, doc.serialize(data)).text, null);
      return { to, passwords: data.entries.length, files: data.files.length, bytes, removed };
    } finally {
      memzero(toKey);
    }
  },

  // endregion
};
