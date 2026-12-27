// xe-vault's window once the vault is open: the passwords and files by category, each password with a copy button,
// each file with a Save a copy button, the dialogs, locking by itself. The same on a drive and on the web: the entry
// module (vault.js for the desktop app, web.js for a browser) owns the lock screen, gives the store its backend and
// calls ui.opened(); this module calls ui.onlock() when the vault locks. The vault itself is store.js: the password is
// stretched and the items are sealed and opened in the page (format.js, document.js); the server only keeps files.
// Nothing secret is ever put into markup: elements are built with h() and passwords set as text.

import { store } from './store.js';
import { hooks } from './http.js';
import { MIN_PASSWORD } from './format.js';
import { MAX_FILE, sizeText as size } from './document.js';

export const qs = (sel, root = document) => root.querySelector(sel);
export const qsa = (sel, root = document) => [...root.querySelectorAll(sel)];

/** An element: h('li', {class: 'x', onclick: fn}, 'text', child, [more]). Children are text or nodes, never markup. */
export function h(tag, attrs = {}, ...children) {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (v === false || v == null) continue;
    if (k === 'class') el.className = v;
    else if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
    else if (k in el && typeof v === 'boolean') el[k] = v;
    else el.setAttribute(k, v === true ? '' : v);
  }
  for (const c of children.flat()) if (c != null && c !== false) el.append(c instanceof Node ? c : String(c));
  return el;
}
const svg = (d) => {
  const s = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
  s.setAttribute('viewBox', '0 0 16 16'); s.setAttribute('width', '14'); s.setAttribute('height', '14'); s.setAttribute('aria-hidden', 'true');
  const p = document.createElementNS('http://www.w3.org/2000/svg', 'path');
  p.setAttribute('d', d); p.setAttribute('fill', 'none'); p.setAttribute('stroke', 'currentColor'); p.setAttribute('stroke-width', '1.6'); p.setAttribute('stroke-linejoin', 'round');
  s.append(p);
  return s;
};
const copyIcon = () => svg('M5.5 5.5V3.3a1 1 0 0 1 1-1h6.2a1 1 0 0 1 1 1v6.2a1 1 0 0 1-1 1h-2.2M3.3 5.5h6.2a1 1 0 0 1 1 1v6.2a1 1 0 0 1-1 1H3.3a1 1 0 0 1-1-1V6.5a1 1 0 0 1 1-1z');

let toastTimer = 0;
export function toast(text, bad = false) {
  const el = qs('[data-toast]');
  el.textContent = text;
  el.className = 'toast' + (bad ? ' bad' : '');
  el.hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { el.hidden = true; }, bad ? 8000 : 3500);
}
export const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;
export function when(iso) {
  if (!iso) return '';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  const today = new Date().toDateString() === d.toDateString();
  return today ? d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : d.toLocaleDateString([], { year: 'numeric', month: 'short', day: 'numeric' });
}
const secs = (s) => (s >= 60 ? plural(Math.round(s / 60), 'minute', 'minutes') : plural(s, 'second', 'seconds'));
const byName = (a, b) => a.name.localeCompare(b.name, undefined, { sensitivity: 'base' });

/** Settings of the page itself (nothing secret): kept in the window's own storage. */
const settings = {
  get autolock() { return numberSetting('xevault.autolock', 10); },
  set autolock(v) { localStorage.setItem('xevault.autolock', String(v)); },
  get clipclear() { return numberSetting('xevault.clipclear', 30); },
  set clipclear(v) { localStorage.setItem('xevault.clipclear', String(v)); },
};
function numberSetting(name, fallback) {
  const v = Number(localStorage.getItem(name));
  return localStorage.getItem(name) === null || Number.isNaN(v) ? fallback : v;
}

/**
 * What the window shows: the other drives (for a copy), and, unlocked, where the vault is (`place`: {name, path, drive
 * (a drive, not a server), where ('the drive' or 'the server', for sentences)}) and the store's document as last drawn.
 */
export const state = { drives: [], drive: null, place: null, unlocked: false, data: null, saved: '', cat: 'all', q: '', shown: new Set() };
hooks.gone = (message) => lock(message);
store.onreload = (r) => apply(r);
/** What the entry module uses: open the window, lock it, hand it the drives, show a document it took (a sync), close the dialogs; onlock and onclose (every dialog closed: Escape, the backdrop, a Close button) are its hooks. */
export const ui = { opened, lock, setDrives, drawCopyDrives, driveRow, busy, apply, closeDialogs, onlock: null, onclose: null };
const where = () => state.place?.where ?? 'the drive';
/** False for a drive the browser was handed (place.readonly: it can read the files, not write them): the window shows, and changes nothing. */
const canWrite = () => !state.place?.readonly;
const READ_ONLY = 'A browser can read the drive it was handed, not write it: changes are made in the desktop app, or in an account on this server.';

const lockEl = qs('[data-lock]');
const appEl = qs('[data-app]');

// region open and locked

/** A drive as a row to pick: the radio, what's on it. */
function driveRow(x, name, picked, can) {
  const what = x.vault ? (x.passwords ? `vault · xe-vault saved ${when(x.saved)}` : 'vault · nothing from xe-vault in it yet') : x.writable ? 'no vault yet: one will be made here' : 'no vault, and the drive can\'t be written';
  return h('label', { class: 'drive' },
    h('input', { type: 'radio', name, value: x.path, checked: picked, disabled: !can }),
    h('span', { class: 'icon', 'aria-hidden': 'true' }, '💾'),
    h('span', { class: 'grow' }, h('b', {}, x.name), h('span', { class: 'what' }, what), h('span', { class: 'mono' }, x.path)));
}

/** A form at work: its buttons and fields off, a word in its [data-busy]. */
function busy(form, on, text = '') {
  qsa('button, input', form).forEach((el) => { el.disabled = on; });
  const note = qs('[data-busy]', form);
  if (note) note.textContent = text;
}

/** The vault is open: show it. place = {name, path, drive, where}. */
function opened(place, r, created = false) {
  state.drive = place.path;
  state.place = place;
  state.unlocked = true;
  state.data = r.data;
  state.saved = r.saved;
  state.cat = 'all';
  state.q = '';
  state.shown.clear();
  lockEl.hidden = true;
  appEl.hidden = false;
  drawSide();
  drawMain();
  touched();
  qs('[data-copy]').hidden = !place.drive;
  qsa('[data-drive-only]').forEach((el) => { el.hidden = !place.drive; });
  qsa('[data-web-only]').forEach((el) => { el.hidden = place.drive || !!place.readonly; });
  qsa('[data-writable]').forEach((el) => { el.hidden = !canWrite(); });
  if (created) toast(place.drive ? `A vault is made on ${place.name}. Add your first password, or drop files in.` : 'Your vault is ready. Add your first password, or drop files in.');
  qs('[data-search]').value = '';
  if (window.phpxe) window.phpxe.window.setTitle(`xe-vault · ${place.name}`).catch(() => {});
}

function lock(reason = '') {
  if (!state.unlocked) return;
  store.lock();
  state.unlocked = false;
  state.data = null;
  state.drive = null;
  state.shown.clear();
  state.q = '';
  closeDialogs();
  setMenu(false);
  qs('[data-main]').replaceChildren();
  qs('[data-cats]').replaceChildren();
  appEl.hidden = true;
  lockEl.hidden = false;
  clearTimeout(idleTimer);
  ui.onlock?.();
  if (reason) toast(reason);
  if (window.phpxe) window.phpxe.window.setTitle('xe-vault').catch(() => {});
}
/** The drives plugged in, from the entry module's polling (the copy dialog lists the others). */
function setDrives(list) {
  state.drives = list;
  if (state.unlocked && !qs('[data-copy-dialog]').hidden) drawCopyDrives();
}

// endregion

// region unlocked: the side

function drawSide() {
  const d = state.data;
  const nav = qs('[data-cats]');
  nav.replaceChildren();
  const n = {};
  let none = 0;
  for (const x of [...d.entries, ...d.files]) {
    if (x.category) n[x.category] = (n[x.category] ?? 0) + 1;
    else none++;
  }
  const item = (id, name, count, cat = null) => h('button', {
    type: 'button', class: state.cat === id && !state.q ? 'active' : '',
    onclick: () => { state.cat = id; state.q = ''; qs('[data-search]').value = ''; drawSide(); drawMain(); },
  }, h('span', { class: 'name' }, name), h('span', { class: 'count' }, String(count)),
  cat && canWrite() ? h('span', { class: 'edit', role: 'button', tabindex: '0', title: 'Rename or delete', 'aria-label': `Rename or delete ${name}`,
    onclick: (ev) => { ev.stopPropagation(); catDialog(cat); },
    onkeydown: (ev) => { if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); ev.stopPropagation(); catDialog(cat); } } }, '✎') : null);
  nav.append(item('all', 'Everything', d.entries.length + d.files.length));
  if (d.categories.length) {
    nav.append(item('none', 'No category', none));
    nav.append(h('div', { class: 'sep' }));
    for (const c of [...d.categories].sort(byName)) nav.append(item(c.id, c.name, n[c.id] ?? 0, c));
  }
  qs('[data-drive-line]').textContent = `${state.place.drive || state.place.readonly ? '💾' : '☁'} ${state.place.name}`;
  qs('[data-drive-line]').title = state.place.path;
  qs('[data-saved]').textContent = !canWrite() ? `Read from ${where()}, which a browser can't write.` : state.saved ? `Saved ${when(state.saved)} on ${where()}.` : `Nothing saved on ${where()} yet.`;
}

/** The page took an answer with the whole document: show it. */
function apply(r) {
  state.data = r.data;
  state.saved = r.saved;
  if (state.cat !== 'all' && state.cat !== 'none' && !state.data.categories.some((c) => c.id === state.cat)) state.cat = 'all';
  drawSide();
  drawMain();
}

/** The category a new password or file goes into: the one being looked at, if any. */
const currentCat = () => (state.cat !== 'all' && state.cat !== 'none' && state.data.categories.some((c) => c.id === state.cat) ? state.cat : null);

// endregion

// region unlocked: the passwords and files

function visible() {
  const q = state.q.trim().toLowerCase();
  const pick = (list, fields) => {
    if (q) return list.filter((x) => fields(x).some((v) => v && v.toLowerCase().includes(q)));
    if (state.cat === 'none') return list.filter((x) => !x.category);
    if (state.cat !== 'all') return list.filter((x) => x.category === state.cat);
    return [...list];
  };
  return {
    entries: pick(state.data.entries, (e) => [e.title, e.username, e.url, e.notes]).sort((a, b) => a.title.localeCompare(b.title, undefined, { sensitivity: 'base' }) || a.username.localeCompare(b.username)),
    files: pick(state.data.files, (f) => [f.name, f.notes, f.type]).sort(byName),
  };
}

function drawMain() {
  const main = qs('[data-main]');
  main.replaceChildren();
  const d = state.data;
  const q = state.q.trim();
  const cat = d.categories.find((c) => c.id === state.cat);
  const title = q ? `Search: ${q}` : state.cat === 'all' ? 'Everything' : state.cat === 'none' ? 'No category' : cat?.name ?? 'Everything';
  const { entries, files } = visible();
  const addFiles = () => h('button', { type: 'button', onclick: pickFiles, title: 'Put files in the vault (or drop them here)' }, '＋ Add files');
  const addPassword = () => h('button', { type: 'button', class: 'primary', onclick: () => entryDialog(null) }, '＋ Add a password');
  main.append(h('div', { class: 'head' },
    h('h2', {}, title, h('span', { class: 'count' }, [plural(entries.length, 'password', 'passwords'), files.length ? plural(files.length, 'file', 'files') : null].filter(Boolean).join(' · '))),
    canWrite() ? addFiles() : null, canWrite() ? addPassword() : null));
  if (!entries.length && !files.length) {
    const nothing = d.entries.length + d.files.length === 0;
    main.append(h('div', { class: 'empty' },
      h('p', {}, q ? 'Nothing matches.' : !canWrite() ? (nothing ? `The vault on ${where()} is empty.` : 'Nothing in this category.') : nothing
        ? 'The vault is empty. Add your first password, or drop files here: they\'re encrypted on the drive the moment they\'re saved, and never kept on this computer.'
        : 'Nothing in this category yet. Add a password, or drop files here.'),
      q || !canWrite() ? null : h('div', { class: 'buttons' }, addFiles(), addPassword())));
    return;
  }
  if (entries.length) {
    const ul = h('ul', { class: 'entries' });
    for (const e of entries) ul.append(row(e, !!q || state.cat === 'all'));
    main.append(ul);
  }
  if (files.length) {
    if (entries.length) main.append(h('h3', { class: 'section' }, 'Files', h('span', { class: 'count' }, String(files.length))));
    const ul = h('ul', { class: 'entries' });
    for (const f of files) ul.append(fileRow(f, !!q || state.cat === 'all'));
    main.append(ul);
  }
}

const initial = (title) => (title.trim()[0] ?? '?').toUpperCase();
function hostOf(url) {
  try { return new URL(/^[a-z][a-z0-9+.-]*:/i.test(url) ? url : `https://${url}`).hostname.replace(/^www\./, ''); } catch { return url; }
}
function link(url, text) {
  let u;
  try { u = new URL(/^[a-z][a-z0-9+.-]*:/i.test(url) ? url : `https://${url}`); } catch { return h('span', {}, text); }
  if (!/^https?:$/.test(u.protocol)) return h('span', {}, text);
  return h('a', { href: u.href, target: '_blank', rel: 'noopener noreferrer', title: u.href }, text);
}

function row(e, withCategory) {
  const catName = e.category ? state.data.categories.find((c) => c.id === e.category)?.name : null;
  const shown = state.shown.has(e.id);
  const secret = h('span', { class: 'text secret' + (shown ? '' : ' hidden-pw') });
  secret.textContent = shown ? e.password : '•'.repeat(10);
  const open = () => entryDialog(e);
  return h('li', { class: 'entry', 'data-id': e.id },
    h('button', { type: 'button', class: 'mark', 'aria-label': `Edit ${e.title}`, onclick: open }, initial(e.title)),
    h('div', { class: 'cell' }, h('div', { class: 'grow' },
      h('div', { class: 'title', title: e.title }, e.title, withCategory && catName ? h('span', { class: 'badge' }, catName) : null),
      e.url ? h('div', { class: 'sub' }, link(e.url, hostOf(e.url))) : e.notes ? h('div', { class: 'sub', title: e.notes }, e.notes) : null)),
    h('div', { class: 'cell user' }, e.username
      ? [h('span', { class: 'text', title: e.username }, e.username), copyButton(() => e.username, 'Copy the username', false)]
      : h('span', { class: 'none' }, 'no username')),
    h('div', { class: 'cell pw' }, e.password
      ? [secret,
        h('button', { type: 'button', class: 'icon', title: shown ? 'Hide the password' : 'Show the password', 'aria-label': shown ? 'Hide the password' : 'Show the password',
          onclick: () => { if (shown) state.shown.delete(e.id); else state.shown.add(e.id); drawMain(); } }, shown ? '🙈' : '👁'),
        copyButton(() => e.password, 'Copy the password', true)]
      : h('span', { class: 'none' }, 'no password')),
    h('div', { class: 'tools' }, h('button', { type: 'button', class: 'icon', title: canWrite() ? 'Edit' : 'Details', 'aria-label': `${canWrite() ? 'Edit' : 'Details of'} ${e.title}`, onclick: open }, canWrite() ? '✎' : '…')));
}

/** The copy button: the text it copies is only read when clicked (never in the markup). */
function copyButton(text, title, isPassword) {
  const label = isPassword ? 'Copy' : null;
  const content = () => (label ? [copyIcon(), ' ', label] : [copyIcon()]);
  const b = h('button', { type: 'button', class: 'copy' + (isPassword ? ' primary' : ' icon'), title, 'aria-label': title }, content());
  let back = 0;
  b.addEventListener('click', async () => {
    try {
      await copyText(text(), isPassword);
    } catch (e) {
      toast(`It couldn't be copied: ${e.message}`, true);
      return;
    }
    b.classList.add('copied');
    b.replaceChildren(label ? '✓ Copied' : '✓');
    clearTimeout(back);
    back = setTimeout(() => { b.classList.remove('copied'); b.replaceChildren(...content()); }, 1500);
  });
  return b;
}

let clipTimer = 0;
const clipboard = {
  write: (t) => (window.phpxe ? window.phpxe.clipboard.write(t) : navigator.clipboard.writeText(t)),
  read: () => (window.phpxe ? window.phpxe.clipboard.read() : navigator.clipboard.readText()),
};
/** Copies; a password is taken back out of the clipboard after a while, if it's still there. */
async function copyText(text, isPassword) {
  await clipboard.write(text);
  clearTimeout(clipTimer);
  if (!isPassword) return;
  const after = settings.clipclear;
  if (after > 0) {
    clipTimer = setTimeout(async () => {
      try {
        if (await clipboard.read() === text) await clipboard.write('');
      } catch { /* the clipboard can't be read here: it stays */ }
    }, after * 1000);
    toast(`Password copied. It leaves the clipboard in ${secs(after)}.`);
  } else toast('Password copied.');
}

// endregion

// region files: rows, putting them in, getting a copy out

function fileIcon(f) {
  const ext = (f.name.match(/\.([a-z0-9]+)$/i)?.[1] ?? '').toLowerCase();
  const t = (f.type || '').toLowerCase();
  if (t.startsWith('image/') || /^(png|jpe?g|gif|webp|svg|heic|bmp|tiff?)$/.test(ext)) return '🖼';
  if (t === 'application/pdf' || ext === 'pdf') return '📕';
  if (/^(zip|7z|rar|gz|tgz|tar|bz2|xz)$/.test(ext)) return '📦';
  if (/^(key|pem|p12|pfx|crt|cer|gpg|asc|kdbx|ovpn|ppk)$/.test(ext)) return '🔑';
  if (t.startsWith('audio/') || /^(mp3|flac|ogg|wav|m4a)$/.test(ext)) return '🎵';
  if (t.startsWith('video/') || /^(mp4|mkv|mov|webm|avi)$/.test(ext)) return '🎬';
  if (/^(xlsx?|ods|csv|numbers)$/.test(ext)) return '📊';
  if (t.startsWith('text/') || /^(txt|md|docx?|odt|rtf|pages)$/.test(ext)) return '📝';
  return '📄';
}
const fileFacts = (f) => [size(f.size), f.type && f.type !== 'application/octet-stream' ? f.type : null, `added ${when(f.added)}`].filter(Boolean).join(' · ');

function fileRow(f, withCategory) {
  const catName = f.category ? state.data.categories.find((c) => c.id === f.category)?.name : null;
  const open = () => fileDialog(f);
  return h('li', { class: 'entry file', 'data-id': f.id },
    h('button', { type: 'button', class: 'mark', 'aria-label': `Edit ${f.name}`, title: f.type || '', onclick: open }, fileIcon(f)),
    h('div', { class: 'cell' }, h('div', { class: 'grow' },
      h('div', { class: 'title', title: f.name }, f.name, withCategory && catName ? h('span', { class: 'badge' }, catName) : null),
      h('div', { class: 'sub', title: f.notes || '' }, f.notes ? `${size(f.size)} · ${f.notes}` : fileFacts(f)))),
    h('div', { class: 'tools' },
      h('button', { type: 'button', class: 'primary', title: 'Save a copy of the file where you choose', onclick: () => saveCopy(f) }, '⤓ Save a copy'),
      h('button', { type: 'button', class: 'icon', title: canWrite() ? 'Rename, notes, category, delete' : 'Details', 'aria-label': `${canWrite() ? 'Edit' : 'Details of'} ${f.name}`, onclick: open }, canWrite() ? '✎' : '…')));
}

/** Add files: the desktop's own file dialog (PHP reads the files chosen), else the browser's. */
async function pickFiles() {
  if (!canWrite()) { toast(READ_ONLY, true); return; }
  if (window.phpxe) {
    let paths;
    try { paths = await window.phpxe.dialog.open({ multiple: true, title: 'Files for the vault' }); } catch { paths = undefined; }
    if (paths !== undefined) {
      const list = Array.isArray(paths) ? paths : typeof paths === 'string' ? [paths] : [];
      if (list.length) await addMany(list.map((p) => ({ name: p.split(/[\\/]/).pop(), path: p })), async (it, category) => store.addFile(it.name, '', await store.backend.readFile(it.path), category));
      return;
    }
  }
  qs('[data-file-input]').click();
}
qs('[data-file-input]').addEventListener('change', (e) => {
  if (e.target.files.length) addBlobs(e.target.files);
  e.target.value = '';
});

/** Files from the browser (its file input or a drop): read here, sealed here. */
const addBlobs = (files) => addMany([...files], async (f, category) => {
  if (f.size > MAX_FILE) throw new Error(`a file can be ${Math.round(MAX_FILE / 1048576)} MB at most; this one is ${size(f.size)}`);
  return store.addFile(f.name, f.type, new Uint8Array(await f.arrayBuffer()), category);
});

let adding = false;
/** Puts files in one by one (so one that fails doesn't stop the rest), telling as it goes. */
async function addMany(items, send) {
  if (adding) { toast('The last files are still going in: a moment.'); return; }
  adding = true;
  const category = currentCat();
  let done = 0;
  const errors = [];
  try {
    for (const [i, it] of items.entries()) {
      if (!state.unlocked) break;
      toast(items.length > 1 ? `Adding ${it.name}… (${i + 1} of ${items.length})` : `Adding ${it.name}…`);
      try { apply(await send(it, category)); done++; } catch (e) { errors.push(`${it.name}: ${e.message}`); }
    }
  } finally { adding = false; }
  if (!state.unlocked) return;
  if (errors.length) toast(`${done ? `${plural(done, 'file', 'files')} added. ` : ''}Not added: ${errors.join(' · ')}`, true);
  else if (done) toast(`${plural(done, 'file', 'files')} added to ${where()}.`);
}

/** On a phone the sidebar's buttons drop down from ☰ (app.css); a tap on one, on the list, or locking closes it. */
const sideEl = qs('.side');
const menuBtn = qs('[data-side-menu]');
function setMenu(open) {
  sideEl.classList.toggle('menu-open', open);
  menuBtn.setAttribute('aria-expanded', String(open));
}
menuBtn.addEventListener('click', () => setMenu(!sideEl.classList.contains('menu-open')));
qs('.side-foot').addEventListener('click', (e) => { if (e.target.closest('button')) setMenu(false); });
qs('[data-main]').addEventListener('pointerdown', () => setMenu(false));
document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && sideEl.classList.contains('menu-open')) setMenu(false); });

/** The whole main area takes dropped files. */
const mainEl = qs('[data-main]');
const hasFiles = (e) => [...(e.dataTransfer?.types ?? [])].includes('Files');
let dragDepth = 0;
mainEl.addEventListener('dragenter', (e) => { if (!state.unlocked || !hasFiles(e)) return; e.preventDefault(); dragDepth++; mainEl.classList.add('drop'); });
mainEl.addEventListener('dragover', (e) => { if (!state.unlocked || !hasFiles(e)) return; e.preventDefault(); e.dataTransfer.dropEffect = 'copy'; });
mainEl.addEventListener('dragleave', () => { if (--dragDepth <= 0) { dragDepth = 0; mainEl.classList.remove('drop'); } });
mainEl.addEventListener('drop', (e) => {
  if (!state.unlocked || !hasFiles(e)) return;
  e.preventDefault();
  dragDepth = 0;
  mainEl.classList.remove('drop');
  if (!canWrite()) { toast(READ_ONLY, true); return; }
  if (e.dataTransfer.files.length) addBlobs(e.dataTransfer.files);
});
document.addEventListener('dragover', (e) => e.preventDefault());
document.addEventListener('drop', (e) => e.preventDefault());

/** A copy of a file out of the vault: in the desktop app to a place chosen in its save dialog, in a browser as a download. */
async function saveCopy(f) {
  if (window.phpxe) {
    let path;
    try { path = await window.phpxe.dialog.save({ name: f.name, title: 'Save a copy of the file' }); } catch { path = undefined; }
    if (path === null) return;
    if (typeof path === 'string' && path !== '') {
      try {
        const { data } = await store.getFile(f.id);
        const r = await store.backend.writeFile(path, data);
        toast(`A copy is saved at ${r.path}.`);
      } catch (e) { toast(`It couldn't be saved: ${e.message}`, true); }
      return;
    }
  }
  try {
    const { data } = await store.getFile(f.id);
    const url = URL.createObjectURL(new Blob([data], { type: f.type || 'application/octet-stream' }));
    const a = h('a', { href: url, download: f.name });
    document.body.append(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 30_000);
    toast(`${f.name} is on its way to your downloads.`);
  } catch (e) { toast(`It couldn't be saved: ${e.message}`, true); }
}

// endregion

// region the password dialog

const entryForm = qs('[data-entry-form]');
/** The category list of a dialog: none, each category, a new one. */
function fillCats(sel, value) {
  sel.replaceChildren(h('option', { value: '' }, 'No category'), ...[...state.data.categories].sort(byName).map((c) => h('option', { value: c.id }, c.name)), h('option', { value: '+new' }, '＋ A new category…'));
  sel.value = value ?? '';
}
function entryDialog(e) {
  entryForm.reset();
  qs('[data-entry-error]').textContent = '';
  qs('[data-entry-heading]').textContent = e ? e.title : 'New password';
  qs('[data-entry-delete]').hidden = !e;
  fillCats(qs('[data-entry-cats]'), e?.category ?? currentCat());
  entryForm.title.value = e?.title ?? '';
  entryForm.username.value = e?.username ?? '';
  entryForm.password.value = e?.password ?? '';
  entryForm.url.value = e?.url ?? '';
  entryForm.notes.value = e?.notes ?? '';
  qs('[data-new-cat-field]').hidden = true;
  entryForm.password.type = 'password';
  qs('[data-generator]').hidden = true;
  entryForm.dataset.id = e?.id ?? '';
  strength(entryForm.password.value);
  // On a drive the browser was handed: the fields to read (and the password to show), nothing to save.
  const ro = !canWrite();
  qsa('input, textarea', entryForm).forEach((el) => { el.readOnly = ro; });
  entryForm.category.disabled = ro;
  qs('[data-generate]').hidden = ro;
  qs('button[type=submit]', entryForm).hidden = ro;
  if (ro) qs('[data-entry-delete]').hidden = true;
  qs('[data-entry-dialog]').hidden = false;
  (e ? entryForm.password : entryForm.title).focus();
}
entryForm.category.addEventListener('change', () => {
  const isNew = entryForm.category.value === '+new';
  qs('[data-new-cat-field]').hidden = !isNew;
  if (isNew) entryForm.new_category.focus();
});
qs('[data-toggle-pw]').addEventListener('click', () => { entryForm.password.type = entryForm.password.type === 'password' ? 'text' : 'password'; });
qs('[data-generate]').addEventListener('click', () => {
  const g = qs('[data-generator]');
  g.hidden = !g.hidden;
  if (!g.hidden) { entryForm.password.value = generate(); entryForm.password.type = 'text'; strength(entryForm.password.value); }
});
qs('[data-gen-again]').addEventListener('click', () => { entryForm.password.value = generate(); entryForm.password.type = 'text'; strength(entryForm.password.value); });
qs('[data-generator]').addEventListener('input', (ev) => {
  qs('[data-gen-len]').value = entryForm.gen_len.value;
  if (ev.target.name !== 'gen_len' || ev.type === 'input') { entryForm.password.value = generate(); entryForm.password.type = 'text'; strength(entryForm.password.value); }
});
entryForm.password.addEventListener('input', () => strength(entryForm.password.value));

/** A random number below n, evenly (no modulo bias). */
function below(n) {
  const a = new Uint32Array(1);
  const limit = Math.floor(2 ** 32 / n) * n;
  do { crypto.getRandomValues(a); } while (a[0] >= limit);
  return a[0] % n;
}
const LOWER = 'abcdefghijkmnopqrstuvwxyz', UPPER = 'ABCDEFGHJKLMNPQRSTUVWXYZ', DIGITS = '23456789', SYMBOLS = '!@#$%&*-_=+?';
/** A password of the asked length with at least one of each chosen kind (no look-alikes: l, 1, I, O, 0). */
function generate() {
  const len = Math.min(64, Math.max(8, Number(entryForm.gen_len.value) || 20));
  const sets = [LOWER, UPPER];
  if (entryForm.gen_digits.checked) sets.push(DIGITS);
  if (entryForm.gen_symbols.checked) sets.push(SYMBOLS);
  const all = sets.join('');
  const chars = sets.map((s) => s[below(s.length)]);
  while (chars.length < len) chars.push(all[below(all.length)]);
  for (let i = chars.length - 1; i > 0; i--) {
    const j = below(i + 1);
    [chars[i], chars[j]] = [chars[j], chars[i]];
  }
  return chars.join('');
}
/** A rough strength: bits = length × log2(the kinds of characters it mixes). */
function strength(pw) {
  const box = qs('[data-strength]');
  box.hidden = pw === '';
  if (pw === '') return;
  let pool = 0;
  if (/[a-z]/.test(pw)) pool += 26;
  if (/[A-Z]/.test(pw)) pool += 26;
  if (/[0-9]/.test(pw)) pool += 10;
  if (/[^a-zA-Z0-9]/.test(pw)) pool += 33;
  const bits = Math.round(pw.length * Math.log2(pool || 1));
  const level = bits < 45 ? 'weak' : bits < 70 ? 'fair' : 'strong';
  box.className = `strength ${level}`;
  qs('[data-strength-bar]').style.width = `${Math.min(100, bits)}%`;
  qs('[data-strength-text]').textContent = `${level} · about ${bits} bits`;
}

/** The category a dialog's form chose, making the new one first when it asked for one. */
async function chosenCategory(form) {
  let category = form.category.value;
  if (category === '+new') {
    const name = form.new_category.value.trim();
    if (name === '') throw new Error('Name the new category (or pick one).');
    const r = await store.putCategory({ name });
    category = r.id;
    apply(r);
  }
  return category;
}

entryForm.addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const err = qs('[data-entry-error]');
  err.textContent = '';
  qsa('button', entryForm).forEach((b) => { b.disabled = true; });
  try {
    const category = await chosenCategory(entryForm);
    const entry = { id: entryForm.dataset.id || undefined, title: entryForm.title.value, username: entryForm.username.value, password: entryForm.password.value,
      url: entryForm.url.value, notes: entryForm.notes.value, category };
    const r = await store.putEntry(entry);
    apply(r);
    closeDialogs();
    toast(`Saved to ${where()}.`);
  } catch (e) {
    err.textContent = e.message;
  } finally {
    qsa('button', entryForm).forEach((b) => { b.disabled = false; });
  }
});
qs('[data-entry-delete]').addEventListener('click', async () => {
  const id = entryForm.dataset.id;
  const e = state.data?.entries.find((x) => x.id === id);
  if (!e || !await confirmBox(`Delete “${e.title}”? It's gone from ${where()} for good.`)) return;
  try {
    apply(await store.deleteEntry(id));
    closeDialogs();
    toast('Deleted.');
  } catch (err) { qs('[data-entry-error]').textContent = err.message; }
});

async function confirmBox(text) {
  if (window.phpxe) {
    try { return await window.phpxe.dialog.message(text, { buttons: 'yesno', kind: 'warning', title: 'xe-vault' }); } catch { /* fall through */ }
  }
  return window.confirm(text);
}

// endregion

// region the file dialog

const fileForm = qs('[data-file-form]');
function fileDialog(f) {
  fileForm.reset();
  qs('[data-file-error]').textContent = '';
  qs('[data-file-heading]').textContent = f.name;
  qs('[data-file-facts]').textContent = fileFacts(f);
  fillCats(qs('[data-file-cats]'), f.category);
  fileForm.name.value = f.name;
  fileForm.notes.value = f.notes ?? '';
  qs('[data-file-new-cat-field]').hidden = true;
  fileForm.dataset.id = f.id;
  const ro = !canWrite();
  qsa('input, textarea', fileForm).forEach((el) => { el.readOnly = ro; });
  fileForm.category.disabled = ro;
  qs('button[type=submit]', fileForm).hidden = ro;
  qs('[data-file-delete]').hidden = ro;
  qs('[data-file-dialog]').hidden = false;
  fileForm.name.focus();
  const dot = f.name.lastIndexOf('.');
  fileForm.name.setSelectionRange(0, dot > 0 ? dot : f.name.length);
}
fileForm.category.addEventListener('change', () => {
  const isNew = fileForm.category.value === '+new';
  qs('[data-file-new-cat-field]').hidden = !isNew;
  if (isNew) fileForm.new_category.focus();
});
fileForm.addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const err = qs('[data-file-error]');
  err.textContent = '';
  qsa('button', fileForm).forEach((b) => { b.disabled = true; });
  try {
    const category = await chosenCategory(fileForm);
    const r = await store.putFile({ id: fileForm.dataset.id, name: fileForm.name.value, notes: fileForm.notes.value, category });
    apply(r);
    closeDialogs();
    toast(`Saved to ${where()}.`);
  } catch (e) {
    err.textContent = e.message;
  } finally {
    qsa('button', fileForm).forEach((b) => { b.disabled = false; });
  }
});
qs('[data-file-save-copy]').addEventListener('click', () => {
  const f = state.data?.files.find((x) => x.id === fileForm.dataset.id);
  if (f) saveCopy(f);
});
qs('[data-file-delete]').addEventListener('click', async () => {
  const id = fileForm.dataset.id;
  const f = state.data?.files.find((x) => x.id === id);
  if (!f || !await confirmBox(`Delete “${f.name}”? It's gone from ${where()} for good.`)) return;
  try {
    apply(await store.deleteFile(id));
    closeDialogs();
    toast('Deleted.');
  } catch (err) { qs('[data-file-error]').textContent = err.message; }
});

// endregion

// region the category dialog

const catForm = qs('[data-cat-form]');
function catDialog(c) {
  if (!canWrite()) return;
  catForm.reset();
  qs('[data-cat-error]').textContent = '';
  qs('[data-cat-heading]').textContent = c ? 'Rename the category' : 'New category';
  qs('[data-cat-delete]').hidden = !c;
  qs('[data-cat-note]').hidden = !c;
  catForm.name.value = c?.name ?? '';
  catForm.dataset.id = c?.id ?? '';
  qs('[data-cat-dialog]').hidden = false;
  catForm.name.focus();
  catForm.name.select();
}
qs('[data-new-cat]').addEventListener('click', () => catDialog(null));
catForm.addEventListener('submit', async (ev) => {
  ev.preventDefault();
  try {
    const r = await store.putCategory({ id: catForm.dataset.id || undefined, name: catForm.name.value });
    if (!catForm.dataset.id) state.cat = r.id;
    apply(r);
    closeDialogs();
  } catch (e) { qs('[data-cat-error]').textContent = e.message; }
});
qs('[data-cat-delete]').addEventListener('click', async () => {
  const id = catForm.dataset.id;
  const c = state.data?.categories.find((x) => x.id === id);
  if (!c || !await confirmBox(`Delete the category “${c.name}”? Its passwords and files stay, with no category.`)) return;
  try {
    apply(await store.deleteCategory(id));
    closeDialogs();
  } catch (e) { qs('[data-cat-error]').textContent = e.message; }
});

// endregion

// region copying to another drive

const copyForm = qs('[data-copy-form]');
qs('[data-copy]').addEventListener('click', () => {
  copyForm.reset();
  qs('[data-copy-error]').textContent = '';
  drawCopyDrives();
  qs('[data-copy-dialog]').hidden = false;
  const pw = qs('[data-copy-field] input');
  if (!pw.hidden && !qs('[data-copy-field]').hidden) pw.focus();
});
const copyTarget = () => state.drives.find((x) => x.path === qs('input[name=to]:checked', copyForm)?.value);
/** The other drives plugged in, to pick the one to copy to. */
function drawCopyDrives() {
  const box = qs('[data-copy-drives]');
  const before = qs('input[name=to]:checked', box)?.value;
  box.replaceChildren();
  const others = state.drives.filter((x) => x.path !== state.drive);
  const usable = others.filter((x) => x.vault || x.writable);
  if (!others.length) box.append(h('p', { class: 'muted' }, 'Plug in the drive to copy to: it appears here by itself.'));
  const pick = others.find((x) => x.path === before && (x.vault || x.writable)) ?? usable[0];
  for (const x of others) box.append(driveRow(x, 'to', x === pick, x.vault || x.writable));
  if (others.length && !usable.length) box.append(h('p', { class: 'muted' }, 'None of these can take a copy: they can\'t be written.'));
  qs('[data-copy-field]').hidden = !usable.length;
  copyFormState();
}
function copyFormState() {
  const x = copyTarget();
  const isNew = !!x && !x.vault;
  qsa('[data-copy-new]').forEach((el) => { el.hidden = !isNew || !x; });
  qs('[data-copy-pw-label]').textContent = isNew ? 'A password for the new vault' : 'That vault\'s password';
  const d = state.data;
  const summary = qs('[data-copy-summary]');
  summary.hidden = !x;
  if (x) {
    const bytes = d.files.reduce((n, f) => n + f.size, 0);
    summary.textContent = `${plural(d.entries.length, 'password', 'passwords')} and ${plural(d.files.length, 'file', 'files')}${bytes ? ` (${size(bytes)})` : ''} go to ${x.name}. `
      + (x.passwords ? 'What xe-vault keeps there now is replaced by this copy; other apps\' items on that drive stay.' : 'Other apps\' items on that drive stay as they are.');
  }
  qs('[data-copy-go]').disabled = !x;
}
copyForm.addEventListener('change', (e) => { if (e.target.name === 'to') copyFormState(); });
copyForm.addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const x = copyTarget();
  const err = qs('[data-copy-error]');
  err.textContent = '';
  if (!x) return;
  const create = !x.vault;
  const password = copyForm.password.value;
  if (password === '') { err.textContent = create ? 'Choose a password for the new vault.' : 'Type that vault\'s password.'; copyForm.password.focus(); return; }
  if (create && [...password].length < MIN_PASSWORD) { err.textContent = `Use at least ${MIN_PASSWORD} characters (a few words is good).`; return; }
  if (create && password !== copyForm.password2.value) { err.textContent = 'The two passwords aren\'t the same.'; return; }
  busy(copyForm, true, 'Copying… a strong password takes a moment.');
  try {
    const r = await store.copyTo(x.path, password, create);
    busy(copyForm, false);
    closeDialogs();
    toast(`Copied ${plural(r.passwords, 'password', 'passwords')} and ${plural(r.files, 'file', 'files')} to ${x.name}.`
      + (r.removed ? ` ${plural(r.removed, 'file', 'files')} only there before ${r.removed === 1 ? 'was' : 'were'} removed.` : ''));
  } catch (e) {
    busy(copyForm, false);
    qs('[data-copy-go]').disabled = !copyTarget();
    err.textContent = e.message;
    copyForm.password.focus();
    copyForm.password.select();
  }
});

// endregion

// region settings

qs('[data-settings]').addEventListener('click', () => {
  qs('[data-autolock]').value = String(settings.autolock);
  qs('[data-clipclear]').value = String(settings.clipclear);
  qs('[data-password-form]').reset();
  qs('[data-password-form]').hidden = !canWrite();
  qs('[data-password-error]').textContent = '';
  qs('[data-minlength]').minLength = MIN_PASSWORD;
  qs('[data-settings-dialog]').hidden = false;
});
qs('[data-autolock]').addEventListener('change', (e) => { settings.autolock = Number(e.target.value); touched(); });
qs('[data-clipclear]').addEventListener('change', (e) => { settings.clipclear = Number(e.target.value); });
qs('[data-password-form]').addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const f = ev.currentTarget;
  const err = qs('[data-password-error]');
  err.textContent = '';
  if ([...f.new.value].length < MIN_PASSWORD) { err.textContent = `Use at least ${MIN_PASSWORD} characters.`; return; }
  if (f.new.value !== f.new2.value) { err.textContent = 'The two new passwords aren\'t the same.'; return; }
  qsa('button, input', f).forEach((el) => { el.disabled = true; });
  try {
    await store.changePassword(f.old.value, f.new.value);
    f.reset();
    toast('The vault\'s password is changed.');
  } catch (e) { err.textContent = e.message; } finally { qsa('button, input', f).forEach((el) => { el.disabled = false; }); }
});

// endregion

// region dialogs, locking by itself, keys

function closeDialogs() {
  qsa('.modal').forEach((m) => { m.hidden = true; });
  entryForm.reset();
  fileForm.reset();
  copyForm.reset();
  qs('[data-strength]').hidden = true;
  ui.onclose?.();
}
qsa('[data-close]').forEach((b) => b.addEventListener('click', closeDialogs));
qsa('.modal').forEach((m) => m.addEventListener('mousedown', (e) => { if (e.target === m) closeDialogs(); }));

let idleTimer = 0;
/** The vault locks by itself after a while without being used (settings). */
function touched() {
  clearTimeout(idleTimer);
  if (!state.unlocked || settings.autolock <= 0) return;
  idleTimer = setTimeout(() => lock(`Locked after ${plural(settings.autolock, 'minute', 'minutes')} without being used.`), settings.autolock * 60_000);
}
for (const ev of ['pointerdown', 'keydown', 'wheel']) document.addEventListener(ev, touched, { passive: true });

qs('[data-lock-now]').addEventListener('click', () => lock());
qs('[data-search]').addEventListener('input', (e) => { state.q = e.target.value; drawSide(); drawMain(); });
document.addEventListener('keydown', (e) => {
  const inField = /^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName);
  if (e.key === 'Escape' && qsa('.modal').some((m) => !m.hidden)) { closeDialogs(); return; }
  if (!state.unlocked) return;
  if (e.key === '/' && !inField) { e.preventDefault(); qs('[data-search]').focus(); }
  else if (e.key.toLowerCase() === 'l' && e.ctrlKey && !e.shiftKey && !e.altKey) { e.preventDefault(); lock(); }
});
window.addEventListener('pagehide', () => lock());

// endregion
