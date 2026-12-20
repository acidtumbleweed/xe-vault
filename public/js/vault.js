// xe-vault's page: the lock screen (the drives plugged in, the vault's password), then the passwords and files by
// category, each password with a copy button, each file with a Save a copy button. Everything comes from /api (see
// public/index.php). The vault key the server hands back at unlocking lives in this module's memory only and goes with
// every request; locking drops it. Nothing secret is ever put into markup: elements are built with h() and passwords
// set as text.

const qs = (sel, root = document) => root.querySelector(sel);
const qsa = (sel, root = document) => [...root.querySelectorAll(sel)];

/** An element: h('li', {class: 'x', onclick: fn}, 'text', child, [more]). Children are text or nodes, never markup. */
function h(tag, attrs = {}, ...children) {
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

async function answer(res) {
  let data = null;
  try { data = await res.json(); } catch { /* not JSON */ }
  if (!res.ok || data?.error) {
    const message = (typeof data?.error === 'string' ? data.error : null) || `${res.status} ${res.statusText}`;
    if (res.status === 404 && /plugged in/.test(message)) lock(message);
    throw new Error(message);
  }
  return data;
}
const headers = { 'Content-Type': 'application/json', 'X-Xe-Vault': '1' };
const get = async (url) => answer(await fetch(url, { headers: { Accept: 'application/json' } }));
const post = async (url, body) => answer(await fetch(url, { method: 'POST', headers, body: JSON.stringify(body ?? {}) }));

let toastTimer = 0;
function toast(text, bad = false) {
  const el = qs('[data-toast]');
  el.textContent = text;
  el.className = 'toast' + (bad ? ' bad' : '');
  el.hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { el.hidden = true; }, bad ? 8000 : 3500);
}
const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;
function when(iso) {
  if (!iso) return '';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  const today = new Date().toDateString() === d.toDateString();
  return today ? d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : d.toLocaleDateString([], { year: 'numeric', month: 'short', day: 'numeric' });
}
const secs = (s) => (s >= 60 ? plural(Math.round(s / 60), 'minute', 'minutes') : plural(s, 'second', 'seconds'));
const size = (n) => (n < 1024 ? plural(n, 'byte', 'bytes') : n < 1048576 ? `${(n / 1024).toFixed(n < 10240 ? 1 : 0)} KB` : `${(n / 1048576).toFixed(n < 10485760 ? 1 : 0)} MB`);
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

const state = { drives: [], minPassword: 10, desktop: false, maxFile: 20 * 1048576, drive: null, key: null, data: null, saved: '', cat: 'all', q: '', shown: new Set() };
const lockEl = qs('[data-lock]');
const appEl = qs('[data-app]');

// region the lock screen

let drivesSeen = '';
async function pollDrives() {
  let d;
  try { d = await get('/api/drives'); } catch (e) {
    if (!state.key) { const box = qs('[data-drives]'); box.replaceChildren(h('p', { class: 'bad-text' }, `The drives can't be read: ${e.message}`)); }
    return;
  }
  state.drives = d.drives;
  state.minPassword = d.min_password;
  state.desktop = d.desktop;
  state.maxFile = d.max_file;
  const seen = JSON.stringify(state.drives.map((x) => [x.path, x.vault, x.passwords, x.writable, x.saved, x.files]));
  if (state.key) {
    if (!state.drives.some((x) => x.path === state.drive)) lock('The drive was unplugged, so the vault is locked.');
    else if (seen !== drivesSeen && !qs('[data-copy-dialog]').hidden) drawCopyDrives();
    drivesSeen = seen;
    return;
  }
  if (seen !== drivesSeen) {
    drivesSeen = seen;
    drawDrives();
  }
}

/** A drive as a row to pick: the radio, what's on it. */
function driveRow(x, name, picked, can) {
  const what = x.vault ? (x.passwords ? `vault · xe-vault saved ${when(x.saved)}` : 'vault · nothing from xe-vault in it yet') : x.writable ? 'no vault yet: one will be made here' : 'no vault, and the drive can\'t be written';
  return h('label', { class: 'drive' },
    h('input', { type: 'radio', name, value: x.path, checked: picked, disabled: !can }),
    h('span', { class: 'icon', 'aria-hidden': 'true' }, '💾'),
    h('span', { class: 'grow' }, h('b', {}, x.name), h('span', { class: 'what' }, what), h('span', { class: 'mono' }, x.path)));
}

function drawDrives() {
  const box = qs('[data-drives]');
  const form = qs('[data-unlock]');
  const before = qs('input[name=drive]:checked', box)?.value;
  box.replaceChildren();
  if (!state.drives.length) {
    box.append(h('p', { class: 'muted lock-note' }, 'No removable drive is plugged in. Plug in the one with your vault (it shows up under /run/media or /media) and it appears here by itself.'));
    form.hidden = true;
    return;
  }
  const usable = state.drives.filter((x) => x.vault || x.writable);
  const pick = state.drives.find((x) => x.path === before && (x.vault || x.writable)) ?? state.drives.find((x) => x.passwords) ?? state.drives.find((x) => x.vault) ?? usable[0];
  for (const x of state.drives) box.append(driveRow(x, 'drive', x === pick, x.vault || x.writable));
  form.hidden = !usable.length;
  if (!usable.length) box.append(h('p', { class: 'muted lock-note' }, 'None of these drives can hold a vault: they can\'t be written.'));
  lockForm();
  if (!form.hidden && (document.activeElement === document.body || document.activeElement === null)) qs('[data-pw]').focus();
}
const chosenDrive = () => state.drives.find((x) => x.path === qs('input[name=drive]:checked')?.value);
function lockForm() {
  const x = chosenDrive();
  const isNew = !!x && !x.vault;
  qsa('[data-new]').forEach((el) => { el.hidden = !isNew; });
  qs('[data-go]').textContent = isNew ? 'Make a vault here' : 'Unlock';
  qs('[data-pw]').setAttribute('autocomplete', isNew ? 'new-password' : 'current-password');
}
qs('[data-drives]').addEventListener('change', lockForm);

/** A form at work: its buttons and fields off, a word in its [data-busy]. */
function busy(form, on, text = '') {
  qsa('button, input', form).forEach((el) => { el.disabled = on; });
  const note = qs('[data-busy]', form);
  if (note) note.textContent = text;
}

qs('[data-unlock]').addEventListener('submit', async (e) => {
  e.preventDefault();
  const form = e.currentTarget;
  const err = qs('[data-error]');
  const x = chosenDrive();
  err.textContent = '';
  if (!x) return;
  const create = !x.vault;
  const password = form.password.value;
  if (password === '') { err.textContent = 'Type the vault\'s password.'; return; }
  if (create && password.length < state.minPassword) { err.textContent = `Use at least ${state.minPassword} characters (a few words is good).`; return; }
  if (create && password !== form.password2.value) { err.textContent = 'The two passwords aren\'t the same.'; return; }
  busy(form, true, create ? 'Making the vault… a strong password takes a moment.' : 'Opening… a strong password takes a moment.');
  try {
    const r = await post('/api/unlock', { drive: x.path, password, create, password2: form.password2.value });
    form.reset();
    opened(x, r, create);
  } catch (e2) {
    err.textContent = e2.message;
    qs('[data-pw]').focus();
    qs('[data-pw]').select();
  } finally {
    busy(form, false);
  }
});

function opened(drive, r, created) {
  state.drive = drive.path;
  state.driveName = drive.name;
  state.key = r.key;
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
  if (created) toast(`A vault is made on ${drive.name}. Add your first password, or drop files in.`);
  qs('[data-search]').value = '';
  if (window.phpxe) window.phpxe.window.setTitle(`xe-vault · ${drive.name}`).catch(() => {});
}

function lock(reason = '') {
  if (!state.key) return;
  state.key = null;
  state.data = null;
  state.drive = null;
  state.shown.clear();
  state.q = '';
  closeDialogs();
  qs('[data-main]').replaceChildren();
  qs('[data-cats]').replaceChildren();
  appEl.hidden = true;
  lockEl.hidden = false;
  drivesSeen = '';
  drawDrives();
  clearTimeout(idleTimer);
  if (reason) toast(reason);
  if (window.phpxe) window.phpxe.window.setTitle('xe-vault').catch(() => {});
  setTimeout(() => qs('[data-pw]')?.focus(), 50);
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
  cat ? h('span', { class: 'edit', role: 'button', tabindex: '0', title: 'Rename or delete', 'aria-label': `Rename or delete ${name}`,
    onclick: (ev) => { ev.stopPropagation(); catDialog(cat); },
    onkeydown: (ev) => { if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); ev.stopPropagation(); catDialog(cat); } } }, '✎') : null);
  nav.append(item('all', 'Everything', d.entries.length + d.files.length));
  if (d.categories.length) {
    nav.append(item('none', 'No category', none));
    nav.append(h('div', { class: 'sep' }));
    for (const c of [...d.categories].sort(byName)) nav.append(item(c.id, c.name, n[c.id] ?? 0, c));
  }
  qs('[data-drive-line]').textContent = `💾 ${state.driveName}`;
  qs('[data-drive-line]').title = state.drive;
  qs('[data-saved]').textContent = state.saved ? `Saved ${when(state.saved)} on the drive.` : 'Nothing saved on the drive yet.';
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
    addFiles(), addPassword()));
  if (!entries.length && !files.length) {
    const nothing = d.entries.length + d.files.length === 0;
    main.append(h('div', { class: 'empty' },
      h('p', {}, q ? 'Nothing matches.' : nothing
        ? 'The vault is empty. Add your first password, or drop files here: they\'re encrypted on the drive the moment they\'re saved, and never kept on this computer.'
        : 'Nothing in this category yet. Add a password, or drop files here.'),
      q ? null : h('div', { class: 'buttons' }, addFiles(), addPassword())));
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
    h('div', { class: 'tools' }, h('button', { type: 'button', class: 'icon', title: 'Edit', 'aria-label': `Edit ${e.title}`, onclick: open }, '✎')));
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
      h('button', { type: 'button', class: 'icon', title: 'Rename, notes, category, delete', 'aria-label': `Edit ${f.name}`, onclick: open }, '✎')));
}

/** Add files: the desktop's own file dialog (PHP reads the files chosen), else the browser's. */
async function pickFiles() {
  if (window.phpxe) {
    let paths;
    try { paths = await window.phpxe.dialog.open({ multiple: true, title: 'Files for the vault' }); } catch { paths = undefined; }
    if (paths !== undefined) {
      const list = Array.isArray(paths) ? paths : typeof paths === 'string' ? [paths] : [];
      if (list.length) await addMany(list.map((p) => ({ name: p.split(/[\\/]/).pop(), path: p })), (it, category) => post('/api/files/add', { drive: state.drive, key: state.key, category, path: it.path }));
      return;
    }
  }
  qs('[data-file-input]').click();
}
qs('[data-file-input]').addEventListener('change', (e) => {
  if (e.target.files.length) addBlobs(e.target.files);
  e.target.value = '';
});

/** Files from the browser (its file input or a drop): each goes as one JSON line + its bytes. */
const addBlobs = (files) => addMany([...files], async (f, category) => {
  if (f.size > state.maxFile) throw new Error(`a file can be ${Math.round(state.maxFile / 1048576)} MB at most; this one is ${size(f.size)}`);
  const head = JSON.stringify({ drive: state.drive, key: state.key, name: f.name, type: f.type, category });
  return answer(await fetch('/api/files/add', { method: 'POST', headers: { 'Content-Type': 'application/octet-stream', 'X-Xe-Vault': '1' }, body: new Blob([`${head}\n`, f]) }));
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
      if (!state.key) break;
      toast(items.length > 1 ? `Adding ${it.name}… (${i + 1} of ${items.length})` : `Adding ${it.name}…`);
      try { apply(await send(it, category)); done++; } catch (e) { errors.push(`${it.name}: ${e.message}`); }
    }
  } finally { adding = false; }
  if (!state.key) return;
  if (errors.length) toast(`${done ? `${plural(done, 'file', 'files')} added. ` : ''}Not added: ${errors.join(' · ')}`, true);
  else if (done) toast(`${plural(done, 'file', 'files')} added to the drive.`);
}

/** The whole main area takes dropped files. */
const mainEl = qs('[data-main]');
const hasFiles = (e) => [...(e.dataTransfer?.types ?? [])].includes('Files');
let dragDepth = 0;
mainEl.addEventListener('dragenter', (e) => { if (!state.key || !hasFiles(e)) return; e.preventDefault(); dragDepth++; mainEl.classList.add('drop'); });
mainEl.addEventListener('dragover', (e) => { if (!state.key || !hasFiles(e)) return; e.preventDefault(); e.dataTransfer.dropEffect = 'copy'; });
mainEl.addEventListener('dragleave', () => { if (--dragDepth <= 0) { dragDepth = 0; mainEl.classList.remove('drop'); } });
mainEl.addEventListener('drop', (e) => {
  if (!state.key || !hasFiles(e)) return;
  e.preventDefault();
  dragDepth = 0;
  mainEl.classList.remove('drop');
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
        const r = await post('/api/files/export', { drive: state.drive, key: state.key, id: f.id, path });
        toast(`A copy is saved at ${r.path}.`);
      } catch (e) { toast(`It couldn't be saved: ${e.message}`, true); }
      return;
    }
  }
  try {
    const res = await fetch('/api/files/get', { method: 'POST', headers, body: JSON.stringify({ drive: state.drive, key: state.key, id: f.id }) });
    if (!res.ok) await answer(res);
    const url = URL.createObjectURL(await res.blob());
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
    const r = await post('/api/categories/save', { drive: state.drive, key: state.key, category: { name } });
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
    const r = await post('/api/entries/save', { drive: state.drive, key: state.key, entry });
    apply(r);
    closeDialogs();
    toast('Saved to the drive.');
  } catch (e) {
    err.textContent = e.message;
  } finally {
    qsa('button', entryForm).forEach((b) => { b.disabled = false; });
  }
});
qs('[data-entry-delete]').addEventListener('click', async () => {
  const id = entryForm.dataset.id;
  const e = state.data?.entries.find((x) => x.id === id);
  if (!e || !await confirmBox(`Delete “${e.title}”? It's gone from the drive for good.`)) return;
  try {
    apply(await post('/api/entries/delete', { drive: state.drive, key: state.key, id }));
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
    const r = await post('/api/files/save', { drive: state.drive, key: state.key, file: { id: fileForm.dataset.id, name: fileForm.name.value, notes: fileForm.notes.value, category } });
    apply(r);
    closeDialogs();
    toast('Saved to the drive.');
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
  if (!f || !await confirmBox(`Delete “${f.name}”? It's gone from the drive for good.`)) return;
  try {
    apply(await post('/api/files/delete', { drive: state.drive, key: state.key, id }));
    closeDialogs();
    toast('Deleted.');
  } catch (err) { qs('[data-file-error]').textContent = err.message; }
});

// endregion

// region the category dialog

const catForm = qs('[data-cat-form]');
function catDialog(c) {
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
    const r = await post('/api/categories/save', { drive: state.drive, key: state.key, category: { id: catForm.dataset.id || undefined, name: catForm.name.value } });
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
    apply(await post('/api/categories/delete', { drive: state.drive, key: state.key, id }));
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
  if (create && password.length < state.minPassword) { err.textContent = `Use at least ${state.minPassword} characters (a few words is good).`; return; }
  if (create && password !== copyForm.password2.value) { err.textContent = 'The two passwords aren\'t the same.'; return; }
  busy(copyForm, true, 'Copying… a strong password takes a moment.');
  try {
    const r = await post('/api/copy', { drive: state.drive, key: state.key, to: x.path, password, create, password2: copyForm.password2.value });
    busy(copyForm, false);
    closeDialogs();
    drivesSeen = '';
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
  qs('[data-password-error]').textContent = '';
  qs('[data-minlength]').minLength = state.minPassword;
  qs('[data-settings-dialog]').hidden = false;
});
qs('[data-autolock]').addEventListener('change', (e) => { settings.autolock = Number(e.target.value); touched(); });
qs('[data-clipclear]').addEventListener('change', (e) => { settings.clipclear = Number(e.target.value); });
qs('[data-password-form]').addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const f = ev.currentTarget;
  const err = qs('[data-password-error]');
  err.textContent = '';
  if (f.new.value.length < state.minPassword) { err.textContent = `Use at least ${state.minPassword} characters.`; return; }
  if (f.new.value !== f.new2.value) { err.textContent = 'The two new passwords aren\'t the same.'; return; }
  qsa('button, input', f).forEach((el) => { el.disabled = true; });
  try {
    await post('/api/password', { drive: state.drive, old: f.old.value, new: f.new.value, new2: f.new2.value });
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
}
qsa('[data-close]').forEach((b) => b.addEventListener('click', closeDialogs));
qsa('.modal').forEach((m) => m.addEventListener('mousedown', (e) => { if (e.target === m) closeDialogs(); }));

let idleTimer = 0;
/** The vault locks by itself after a while without being used (settings). */
function touched() {
  clearTimeout(idleTimer);
  if (!state.key || settings.autolock <= 0) return;
  idleTimer = setTimeout(() => lock(`Locked after ${plural(settings.autolock, 'minute', 'minutes')} without being used.`), settings.autolock * 60_000);
}
for (const ev of ['pointerdown', 'keydown', 'wheel']) document.addEventListener(ev, touched, { passive: true });

qs('[data-lock-now]').addEventListener('click', () => lock());
qs('[data-search]').addEventListener('input', (e) => { state.q = e.target.value; drawSide(); drawMain(); });
document.addEventListener('keydown', (e) => {
  const inField = /^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName);
  if (e.key === 'Escape' && qsa('.modal').some((m) => !m.hidden)) { closeDialogs(); return; }
  if (!state.key) return;
  if (e.key === '/' && !inField) { e.preventDefault(); qs('[data-search]').focus(); }
  else if (e.key.toLowerCase() === 'l' && e.ctrlKey && !e.shiftKey && !e.altKey) { e.preventDefault(); lock(); }
});
window.addEventListener('pagehide', () => lock());

// endregion

pollDrives();
setInterval(pollDrives, 3000);
