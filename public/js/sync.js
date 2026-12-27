// Two copies of the vault made one: a drive and a web account. The desktop app syncs both ways (the drive it's
// unlocked on, the account on a server it signed in to with the drive, device.js); the page on a phone syncs from
// the drive the browser was handed, which it can read and not write. A side is {name, key, writable, list(), get(item),
// put(item, text, was), del(item)}: the two documents are read and merged (document.js merge: record by record the
// newer wins, a deletion is remembered), the files that one side has and the other doesn't go across, sealed again
// with the other side's key (copied as they are when the two keys are one), the files the merged document no longer
// has are deleted, and the merged document is written to each side that can be written, with the `saved` it read
// (a side that changed meanwhile refuses, 409, and the sync is run again).

import * as fmt from './format.js';
import * as doc from './document.js';

const memzero = (b) => { if (b) fmt.sodium.memzero(b); };

/** A side over a backend (backend.js: a drive through PHP on this computer; backend-web.js: an account on a server). */
export function backendSide(name, backend, drive, key, writable = true) {
  return {
    name,
    key,
    writable,
    list: () => backend.items(drive),
    get: (item) => backend.getItem(drive, item),
    put: (item, text, was) => backend.putItem(drive, item, text, was),
    del: (item) => backend.deleteItem(drive, item),
  };
}

/** A side over files the browser was handed (the items folder of a drive plugged into a phone): read, never written. */
export function filesSide(name, files, key) {
  const items = new Map();
  for (const f of files) {
    const m = /^([a-z0-9-]+)\.xev$/i.exec(f.name);
    if (m) items.set(m[1], f);
  }
  const cant = () => { throw new Error(`${name} can't be written from here: the desktop app syncs the other way.`); };
  return {
    name,
    key,
    writable: false,
    count: items.size,
    list: async () => [...items].map(([item, f]) => ({ name: item, bytes: f.size })),
    get: (item) => items.get(item).text(),
    put: cant,
    del: cant,
  };
}

/** A side's document and the items it has: {data, saved, names}. A file line whose item isn't there stays out (it can't go across). */
async function read(side) {
  const items = await side.list();
  const names = new Set(items.map((i) => i.name));
  let data = doc.blank();
  let saved = '';
  if (names.has(doc.NAME)) {
    let u;
    try { u = fmt.unseal(side.key, await side.get(doc.NAME)); } catch (e) {
      throw new Error(`The items on ${side.name} don't open with its key (${e.message}): are they from another drive?`);
    }
    try { data = doc.parse(u.data); } finally { memzero(u.data); }
    saved = u.meta.saved;
  }
  data = { ...data, files: data.files.filter((f) => names.has(doc.itemName(f.id))) };
  return { data, saved, names };
}

/**
 * Syncs side a with side b; `progress(text)` is told what's happening. Returns {data (the merged document),
 * a: {saved, diff, files: {added, removed}}, b: {…}}: `saved` is the stamp of the document written to that side
 * (null when the side isn't written), `diff` what changed on it from the person's point of view (document.js diff).
 */
export async function sync(a, b, progress = () => {}) {
  await fmt.ready;
  progress(`Reading ${a.name}…`);
  const A = await read(a);
  progress(`Reading ${b.name}…`);
  const B = await read(b);
  const m = doc.merge(A.data, B.data);
  const sameKey = a.key.length === b.key.length && a.key.every((v, i) => v === b.key[i]);
  // A file across: as it is when the keys are one, else opened with the one key and sealed with the other.
  const carry = async (from, to, ids) => {
    let n = 0;
    for (const id of ids) {
      const f = m.data.files.find((x) => x.id === id);
      progress(`${f?.name ?? id} to ${to.name} (${++n} of ${ids.length})…`);
      const item = doc.itemName(id);
      const text = await from.get(item);
      if (sameKey) {
        await to.put(item, text, null);
        continue;
      }
      // The item's bytes (parseFileItem's data is a view into them): sealed again with the other key, then zeroed.
      const u = fmt.unseal(from.key, text);
      try {
        const p = doc.parseFileItem(u.data);
        await to.put(item, fmt.seal(to.key, doc.APP, item, doc.FILE_LABEL, doc.fileItem(p.head.name, String(p.head.type ?? ''), p.data)).text, null);
      } finally { memzero(u.data); }
    }
  };
  const remove = async (side, ids) => {
    for (const id of ids) {
      progress(`Removing a file from ${side.name}…`);
      await side.del(doc.itemName(id));
    }
  };
  if (a.writable) {
    await carry(b, a, m.a.add);
    await remove(a, m.a.remove);
  }
  if (b.writable) {
    await carry(a, b, m.b.add);
    await remove(b, m.b.remove);
  }
  const write = async (side, was) => {
    progress(`Writing the passwords to ${side.name}…`);
    return (await side.put(doc.NAME, fmt.seal(side.key, doc.APP, doc.NAME, doc.LABEL, doc.serialize(m.data)).text, was)).saved;
  };
  const report = (side, S, plan) => ({ saved: null, diff: doc.diff(S.data, m.data), files: { added: side.writable ? plan.add.length : 0, removed: side.writable ? plan.remove.length : 0 } });
  const out = { data: m.data, a: report(a, A, m.a), b: report(b, B, m.b) };
  if (a.writable) out.a.saved = await write(a, A.saved);
  if (b.writable) out.b.saved = await write(b, B.saved);
  return out;
}

/** A sync's changes on one side, in a sentence for the person ('' when nothing changed there). */
export function said(r, where) {
  const parts = [];
  const words = (d, one, many) => {
    if (d.added) parts.push(`${d.added} ${d.added === 1 ? one : many} added`);
    if (d.changed) parts.push(`${d.changed} ${d.changed === 1 ? one : many} updated`);
    if (d.removed) parts.push(`${d.removed} ${d.removed === 1 ? one : many} removed`);
  };
  words(r.diff.entries, 'password', 'passwords');
  words(r.diff.files, 'file', 'files');
  words(r.diff.categories, 'category', 'categories');
  if (!parts.length) return '';
  return `On ${where}: ${parts.join(', ')}.`;
}
