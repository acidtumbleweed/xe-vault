// What xe-vault keeps in the vault, and the rules for it, in the page (the same rules on a drive, a web host or a
// Pi: no server sees the document, only its sealed item). Under xe-vault's folder `com.acidtumbleweed.xevault/`:
//
//   passwords.xev   ONE item, label "Passwords", holding the whole document sealed: {format, categories: [{id, name, updated}],
//                   entries: [{id, title, username, password, url, notes, category, created, updated}],
//                   files: [{id, name, size, type, notes, category, added, updated}],
//                   removed: {entries: {id: when}, files: {…}, categories: {…}} (what was deleted, and when, for a year),
//                   sync: {url}? (the web server this vault syncs with, when it does)}
//   file-<id>.xev   one item per file put in, label "File": a JSON line {format, name, type, size}, a newline, the bytes
//
// Two copies of the vault (a drive and a web account) are made one by merge(): record by record the newer `updated`
// wins, a deletion counts as a change at its time (the tombstones in `removed`), so what was deleted on one side
// doesn't come back from the other, and what was edited later on the other side does come back. A file's bytes never
// change for an id (a new file is a new id), so a file goes across whole when only one side has it.
//
// One item for all the passwords rather than one per password, and a plain label on every item, because an item's
// clear facts (label, date, size) can be read without the password: this way nothing on the drive says what accounts
// there are or what the files are called, only that there are passwords, and files of some sizes.
//
// Every function here is pure: it takes a document (or an entry, a line) and gives back a new one, or throws an Error
// with words for the person. Reading and writing the items is the page's (vault.js, with format.js and the backend).

import { clock } from './clock.js';
import { MAX_ITEM, utf8, sodium } from './format.js';

/** The app's folder in the vault (xe-agent names an app's folder by its id). */
export const APP = 'com.acidtumbleweed.xevault';
export const NAME = 'passwords';
export const LABEL = 'Passwords';
/** The document's format as written now; READS has every one this xe-vault opens (v1 had no files). */
export const FORMAT = 'xe-vault v2';
export const READS = ['xe-vault passwords v1', 'xe-vault v2'];
export const FILE_LABEL = 'File';
export const FILE_FORMAT = 'xe-vault file v1';
export const LIMITS = { title: 120, username: 200, password: 1000, url: 1000, notes: 5000, name: 60, filename: 255, type: 100, filenotes: 2000 };
export const MAX_ENTRIES = 20000;
export const MAX_CATEGORIES = 500;
export const MAX_FILES = 2000;
/** Deletions are remembered this long (so a sync doesn't bring them back), and this many at most. */
export const KEEP_REMOVED_DAYS = 366;
export const MAX_REMOVED = 5000;
const KINDS = ['entries', 'files', 'categories'];
/** A file's bytes at most: the vault's item limit, less the header line. */
export const MAX_FILE = MAX_ITEM - 1024;
/** Types by extension, for a file whose type nothing says. */
const TYPES = { txt: 'text/plain', md: 'text/markdown', csv: 'text/csv', json: 'application/json', xml: 'application/xml',
  html: 'text/html', pdf: 'application/pdf', png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg', gif: 'image/gif',
  webp: 'image/webp', svg: 'image/svg+xml', heic: 'image/heic', zip: 'application/zip', gz: 'application/gzip',
  '7z': 'application/x-7z-compressed', tar: 'application/x-tar', mp3: 'audio/mpeg', ogg: 'audio/ogg', wav: 'audio/wav',
  mp4: 'video/mp4', mkv: 'video/x-matroska', webm: 'video/webm', doc: 'application/msword',
  docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', xls: 'application/vnd.ms-excel',
  xlsx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', odt: 'application/vnd.oasis.opendocument.text',
  ods: 'application/vnd.oasis.opendocument.spreadsheet', kdbx: 'application/x-keepass2', pem: 'application/x-pem-file',
  asc: 'application/pgp-keys', gpg: 'application/pgp-encrypted' };

export class DocumentError extends Error {}
const fail = (m) => { throw new DocumentError(m); };

// region the document as a whole

export const blank = () => ({ categories: [], entries: [], files: [], removed: { entries: {}, files: {}, categories: {} } });

/** The document from the bytes of the passwords item; throws when it isn't one this xe-vault reads. */
export function parse(bytes) {
  let d = null;
  try { d = JSON.parse(utf8.decode(bytes)); } catch { /* not JSON */ }
  if (!d || typeof d !== 'object' || !READS.includes(d.format))
    fail('The passwords on that drive aren\'t in a form this xe-vault reads (a newer xe-vault wrote them?).');
  return clean(d);
}

/** The bytes to seal as the passwords item (the document cleaned, in the current format). */
export function serialize(data) {
  return utf8.encode(JSON.stringify({ format: FORMAT, ...clean(data) }));
}

/** A document as read from the drive or built in the page, checked field by field (anything odd is dropped or cut). */
export function clean(data) {
  const now = clock.stamp();
  const categories = new Map();
  for (const c of Array.isArray(data?.categories) ? data.categories : []) {
    if (!c || typeof c !== 'object' || !idOk(c.id) || categories.has(c.id)) continue;
    const name = text(c.name, LIMITS.name);
    if (name !== '') categories.set(c.id, { id: c.id, name, updated: when(c.updated) ?? now });
  }
  const cats = [...categories.values()];
  const entries = new Map();
  for (const e of Array.isArray(data?.entries) ? data.entries : []) {
    if (!e || typeof e !== 'object' || !idOk(e.id) || entries.has(e.id)) continue;
    try { entries.set(e.id, cleanEntry(e, e, cats)); } catch (x) { if (!(x instanceof DocumentError)) throw x; /* no title: nothing to show */ }
  }
  const files = new Map();
  for (const f of Array.isArray(data?.files) ? data.files : []) {
    if (!f || typeof f !== 'object' || !idOk(f.id) || files.has(f.id)) continue;
    try { files.set(f.id, cleanFile(f, f, cats)); } catch (x) { if (!(x instanceof DocumentError)) throw x; /* no name: reconcile() reads the item's own back in */ }
  }
  // Tombstones: an id and a stamp each, not for a record that is here, not older than a year, the newest MAX_REMOVED.
  const oldest = new Date(new Date(now).getTime() - KEEP_REMOVED_DAYS * 86400_000).toISOString().replace(/\.\d{3}Z$/, 'Z');
  const removed = {};
  const here = { entries, files, categories };
  for (const kind of KINDS) {
    const src = data?.removed?.[kind];
    const list = Object.entries(src && typeof src === 'object' ? src : {}).filter(([id, at]) => idOk(id) && when(at) !== null && at >= oldest && !here[kind].has(id));
    list.sort((x, y) => (x[1] < y[1] ? 1 : x[1] > y[1] ? -1 : 0));
    removed[kind] = Object.fromEntries(list.slice(0, MAX_REMOVED).sort((x, y) => (x[0] < y[0] ? -1 : 1)));
  }
  const out = { categories: cats, entries: [...entries.values()], files: [...files.values()], removed };
  const url = text(data?.sync?.url, 500);
  if (url !== '') out.sync = { url };
  return out;
}

/**
 * One entry from a form (or the drive): the fields cut to their lengths, its category one that exists (else none),
 * its id and `created` kept from `old` when it replaces one.
 */
export function cleanEntry(input, old, categories) {
  const title = text(input.title, LIMITS.title);
  if (title === '') fail('Give it a title (the site or account it\'s for).');
  const now = clock.stamp();
  return {
    id: old?.id ?? newId(),
    title,
    username: text(input.username, LIMITS.username),
    password: secret(input.password, LIMITS.password),
    url: text(input.url, LIMITS.url),
    notes: text(input.notes, LIMITS.notes, true),
    category: category(input.category, categories),
    created: when(old?.created) ?? now,
    updated: old === input ? (when(input.updated) ?? now) : now,
  };
}

/**
 * One file's line from a form (or the drive): its id the item's, the name one line without slashes, its size and type
 * kept from `old` when it changes one (the bytes don't change), its category one that exists (else none).
 */
export function cleanFile(input, old, categories) {
  const id = old?.id ?? input.id ?? null;
  if (!idOk(id)) fail('That file has no id.');
  const name = text(String(input.name ?? '').replace(/[\\/]/g, '_'), LIMITS.filename);
  if (name === '' || name === '.' || name === '..') fail('Give the file a name.');
  const now = clock.stamp();
  return {
    id,
    name,
    size: Math.max(0, Math.trunc(Number(old?.size ?? input.size ?? 0)) || 0),
    type: text(old?.type ?? input.type ?? '', LIMITS.type),
    notes: text(input.notes, LIMITS.filenotes, true),
    category: category(input.category, categories),
    added: when(old?.added) ?? when(input.added) ?? now,
    updated: old === input ? (when(input.updated) ?? now) : now,
  };
}

// endregion

// region changes (each gives the changed document back; `data` isn't touched)

/** Adds an entry (no id, or an unknown one) or replaces one. Returns {data, id}. */
export function putEntry(data, input) {
  const id = String(input.id ?? '');
  const old = data.entries.find((e) => e.id === id) ?? null;
  const entry = cleanEntry(input, old, data.categories);
  if (old === null) {
    if (data.entries.length >= MAX_ENTRIES) fail(`The vault holds ${MAX_ENTRIES} passwords at most.`);
    return { data: { ...data, entries: [...data.entries, entry] }, id: entry.id };
  }
  return { data: { ...data, entries: data.entries.map((e) => (e.id === entry.id ? entry : e)) }, id: entry.id };
}

export function deleteEntry(data, id) {
  const left = data.entries.filter((e) => e.id !== id);
  if (left.length === data.entries.length) fail('There\'s no such password in the vault (was it deleted already?).');
  return { ...data, entries: left, removed: remembered(data, 'entries', id) };
}

/** Adds a category (no id) or renames one. Returns {data, id}. */
export function putCategory(data, input) {
  let id = String(input.id ?? '');
  const name = text(input.name, LIMITS.name);
  if (name === '') fail('Give the category a name.');
  for (const c of data.categories)
    if (c.id !== id && c.name.toLowerCase() === name.toLowerCase()) fail(`There's a category called “${c.name}” already.`);
  const updated = clock.stamp();
  if (data.categories.some((c) => c.id === id))
    return { data: { ...data, categories: data.categories.map((c) => (c.id === id ? { ...c, name, updated } : c)) }, id };
  if (data.categories.length >= MAX_CATEGORIES) fail(`That's enough categories (${MAX_CATEGORIES}).`);
  id = newId();
  return { data: { ...data, categories: [...data.categories, { id, name, updated }] }, id };
}

/** Removes a category; its passwords and files stay, with no category. */
export function deleteCategory(data, id) {
  const left = data.categories.filter((c) => c.id !== id);
  if (left.length === data.categories.length) fail('There\'s no such category.');
  const unset = (x) => (x.category === id ? { ...x, category: null } : x);
  return { ...data, categories: left, entries: data.entries.map(unset), files: data.files.map(unset), removed: remembered(data, 'categories', id) };
}

/**
 * The line for a file about to go in (the page seals its item with fileItem(), then adds the line): type may be ''
 * (then the name's extension says). Returns {data, file}.
 */
export function addFileLine(data, { name, type = '', size, category = null }) {
  if (size > MAX_FILE) fail(`A file can be ${MAX_ITEM >> 20} MB at most; this one is ${sizeText(size)}.`);
  if (data.files.length >= MAX_FILES) fail(`The vault holds ${MAX_FILES} files at most.`);
  const file = cleanFile({ id: newId(), name, type: type !== '' ? type : typeOf(name), size, category }, null, data.categories);
  return { data: { ...data, files: [...data.files, file] }, file };
}

/** Changes what the document says of a file (name, notes, category); the bytes stay. Returns {data, file}. */
export function putFile(data, input) {
  const id = String(input.id ?? '');
  const old = fileLine(data, id);
  const file = cleanFile(input, old, data.categories);
  return { data: { ...data, files: data.files.map((f) => (f.id === id ? file : f)) }, file };
}

/** A file's line taken out (the page deletes its item first: the other way round, reconcile() would read it back in). */
export function deleteFileLine(data, id) {
  fileLine(data, id);
  return { ...data, files: data.files.filter((f) => f.id !== id), removed: remembered(data, 'files', id) };
}

/** The tombstones with one more: `removed` as data has it, kind[id] = now. (A record added again is a new id, so none is ever taken back.) */
function remembered(data, kind, id) {
  const removed = { ...blank().removed, ...(data.removed ?? {}) };
  return { ...removed, [kind]: { ...removed[kind], [id]: clock.stamp() } };
}

export function fileLine(data, id) {
  return data.files.find((f) => f.id === id) ?? fail('There\'s no such file in the vault (was it deleted already?).');
}

/**
 * The file index against the file items in the vault (`present`: the ids of the file-<id> items there, from their
 * names). A line whose item is gone is dropped; an item the index doesn't have (a change cut short, or an older
 * xe-vault that dropped the index) is read back in under the name inside it: `open(id)` gives that item's
 * {head, meta} (or throws, and the item is left alone: xe-agent's window can show it).
 */
export async function reconcile(data, present, open) {
  const files = data.files.filter((f) => present.includes(f.id));
  const known = new Set(files.map((f) => f.id));
  for (const id of present) {
    if (known.has(id)) continue;
    try {
      const { head, meta } = await open(id);
      const name = text(head.name, LIMITS.filename);
      files.push(cleanFile({ id, name: name !== '' ? name : `file-${id}`, type: head.type ?? '', size: head.size ?? 0, added: meta.saved, updated: meta.saved }, null, data.categories));
    } catch { /* not a file of ours */ }
  }
  return { ...data, files };
}

// endregion

// region two copies made one (a drive and a web account)

/**
 * The two documents merged into one: for each record (by id) the copy with the newer `updated` wins, and a deletion
 * on either side wins over an older change (a newer change on the other side brings the record back). Categories that
 * the two sides made separately with the same name become one. The same answer whichever side is `a`.
 *
 * Returns {data, a: {add, remove}, b: {add, remove}}: the file items each side must fetch from the other (ids its
 * document didn't have) and delete (ids the merged document no longer has), so that the files follow the lines.
 */
export function merge(a, b, now = clock.stamp()) {
  const x = clean(a);
  const y = clean(b);
  const removed = { entries: {}, files: {}, categories: {} };
  for (const kind of KINDS)
    for (const src of [x.removed[kind], y.removed[kind]])
      for (const [id, at] of Object.entries(src)) if (!(id in removed[kind]) || at > removed[kind][id]) removed[kind][id] = at;
  const pick = (kind) => {
    const out = [];
    const ids = [...new Set([...x[kind].map((r) => r.id), ...y[kind].map((r) => r.id)])];
    for (const id of ids) {
      const both = [x[kind].find((r) => r.id === id), y[kind].find((r) => r.id === id)].filter(Boolean);
      // The newer; the same second on both sides: the one that serializes smaller, so that both sides agree.
      both.sort((p, q) => (p.updated > q.updated ? -1 : p.updated < q.updated ? 1 : JSON.stringify(p) < JSON.stringify(q) ? -1 : 1));
      const best = both[0];
      const tomb = removed[kind][id];
      if (tomb !== undefined && tomb >= best.updated) continue;
      if (tomb !== undefined) delete removed[kind][id];
      out.push(best);
    }
    return out;
  };
  let categories = pick('categories');
  let entries = pick('entries');
  let files = pick('files');
  // One category per name: the one with the smaller id stays, the others' records move over (a change, dated now).
  const byName = new Map();
  for (const c of [...categories].sort((p, q) => (p.id < q.id ? -1 : 1))) {
    const key = c.name.toLowerCase();
    if (!byName.has(key)) byName.set(key, c.id);
  }
  const moved = new Map(categories.filter((c) => byName.get(c.name.toLowerCase()) !== c.id).map((c) => [c.id, byName.get(c.name.toLowerCase())]));
  if (moved.size) {
    categories = categories.filter((c) => !moved.has(c.id));
    for (const id of moved.keys()) removed.categories[id] = now;
    const move = (r) => (moved.has(r.category) ? { ...r, category: moved.get(r.category), updated: now } : r);
    entries = entries.map(move);
    files = files.map(move);
  }
  const byId = (p, q) => (p.id < q.id ? -1 : 1);
  const data = clean({ categories: categories.sort(byId), entries: entries.sort(byId), files: files.sort(byId), removed, sync: x.sync ?? y.sync });
  const idsOf = (list) => new Set(list.map((f) => f.id));
  const plan = (side) => ({ add: data.files.filter((f) => !idsOf(side.files).has(f.id)).map((f) => f.id), remove: side.files.filter((f) => !idsOf(data.files).has(f.id)).map((f) => f.id) });
  return { data, a: plan(x), b: plan(y) };
}

/** What changed from one document to another, for the person: {entries, files, categories: {added, changed, removed}}. */
export function diff(before, after) {
  const out = {};
  for (const kind of KINDS) {
    const was = new Map(before[kind].map((r) => [r.id, JSON.stringify(r)]));
    const is = new Map(after[kind].map((r) => [r.id, JSON.stringify(r)]));
    out[kind] = {
      added: [...is.keys()].filter((id) => !was.has(id)).length,
      changed: [...is.keys()].filter((id) => was.has(id) && was.get(id) !== is.get(id)).length,
      removed: [...was.keys()].filter((id) => !is.has(id)).length,
    };
  }
  return out;
}

// endregion

// region file items

export const itemName = (id) => `file-${id}`;
/** The id in a file item's name, or null when it isn't one. */
export const fileId = (name) => /^file-([0-9a-f]{12})$/.exec(name)?.[1] ?? null;

/** The bytes to seal as a file's item: a JSON line {format, name, type, size}, a newline, the bytes. */
export function fileItem(name, type, bytes) {
  const head = utf8.encode(`${JSON.stringify({ format: FILE_FORMAT, name, type, size: bytes.length })}\n`);
  const out = new Uint8Array(head.length + bytes.length);
  out.set(head); out.set(bytes, head.length);
  return out;
}

/** A file item's bytes taken apart: {head: {name, type, size}, data}; throws when they aren't a file's. */
export function parseFileItem(bytes) {
  const nl = bytes.indexOf(10);
  let head = null;
  try { head = nl < 0 ? null : JSON.parse(utf8.decode(bytes.subarray(0, nl))); } catch { /* not ours */ }
  if (!head || typeof head !== 'object' || head.format !== FILE_FORMAT || typeof head.name !== 'string') {
    sodium.memzero(bytes);
    fail('That item isn\'t a file xe-vault put there.');
  }
  return { head, data: bytes.subarray(nl + 1) };
}

/** A type from a file's name, or octet-stream. */
export function typeOf(name) {
  const m = /\.([^./\\]+)$/.exec(String(name));
  return TYPES[m ? m[1].toLowerCase() : ''] ?? 'application/octet-stream';
}

/** A size for people: 12 bytes, 3.4 KB, 1.2 MB. */
export function sizeText(n) {
  if (n < 1024) return `${n} ${n === 1 ? 'byte' : 'bytes'}`;
  if (n < 1024 * 1024) return `${round(n / 1024, n < 10 * 1024 ? 1 : 0)} KB`;
  return `${round(n / 1048576, n < 10 * 1048576 ? 1 : 0)} MB`;
}
/** PHP's round(): half away from zero, then shown without a trailing .0 */
const round = (x, places) => { const f = 10 ** places; return String(Math.sign(x) * Math.round(Math.abs(x) * f + Number.EPSILON) / f); };

// endregion

// region fields

export const newId = () => sodium.to_hex(sodium.randombytes_buf(6));
const idOk = (id) => typeof id === 'string' && /^[0-9a-f]{12}$/.test(id);

/** A category's id when it's one of `categories`, else null (none). */
function category(v, categories) {
  return typeof v === 'string' && v !== '' && categories.some((c) => c.id === v) ? v : null;
}

/** One line of text (control characters become spaces; with `lines`, line breaks stay), trimmed and cut (in code points, as PHP's mb_substr). */
function text(v, max, lines = false) {
  if (typeof v !== 'string' && typeof v !== 'number') return '';
  let s = String(v).replace(/\r\n/g, '\n');
  s = s.replace(lines ? /[^\P{C}\n\t]+/gu : /\p{C}+/gu, ' ');
  return [...s.trim()].slice(0, max).join('');
}

/** A password is kept as typed (spaces and all), only cut. */
function secret(v, max) {
  return typeof v === 'string' ? [...v.replace(/[\r\n]/g, '')].slice(0, max).join('') : '';
}

function when(v) {
  return typeof v === 'string' && /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/.test(v) ? v : null;
}

// endregion
