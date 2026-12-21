// What xe-vault keeps in the vault, and the rules for it, in the page (the same rules on a drive, a web host or a
// Pi: no server sees the document, only its sealed item). Under xe-vault's folder `com.acidtumbleweed.xevault/`:
//
//   passwords.xev   ONE item, label "Passwords", holding the whole document sealed: {format, categories: [{id, name}],
//                   entries: [{id, title, username, password, url, notes, category, created, updated}],
//                   files: [{id, name, size, type, notes, category, added, updated}]}
//   file-<id>.xev   one item per file put in, label "File": a JSON line {format, name, type, size}, a newline, the bytes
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

export const blank = () => ({ categories: [], entries: [], files: [] });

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
  const categories = new Map();
  for (const c of Array.isArray(data?.categories) ? data.categories : []) {
    if (!c || typeof c !== 'object' || !idOk(c.id) || categories.has(c.id)) continue;
    const name = text(c.name, LIMITS.name);
    if (name !== '') categories.set(c.id, { id: c.id, name });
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
  return { categories: cats, entries: [...entries.values()], files: [...files.values()] };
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
  return { ...data, entries: left };
}

/** Adds a category (no id) or renames one. Returns {data, id}. */
export function putCategory(data, input) {
  let id = String(input.id ?? '');
  const name = text(input.name, LIMITS.name);
  if (name === '') fail('Give the category a name.');
  for (const c of data.categories)
    if (c.id !== id && c.name.toLowerCase() === name.toLowerCase()) fail(`There's a category called “${c.name}” already.`);
  if (data.categories.some((c) => c.id === id))
    return { data: { ...data, categories: data.categories.map((c) => (c.id === id ? { ...c, name } : c)) }, id };
  if (data.categories.length >= MAX_CATEGORIES) fail(`That's enough categories (${MAX_CATEGORIES}).`);
  id = newId();
  return { data: { ...data, categories: [...data.categories, { id, name }] }, id };
}

/** Removes a category; its passwords and files stay, with no category. */
export function deleteCategory(data, id) {
  const left = data.categories.filter((c) => c.id !== id);
  if (left.length === data.categories.length) fail('There\'s no such category.');
  const unset = (x) => (x.category === id ? { ...x, category: null } : x);
  return { ...data, categories: left, entries: data.entries.map(unset), files: data.files.map(unset) };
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
  return { ...data, files: data.files.filter((f) => f.id !== id) };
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
