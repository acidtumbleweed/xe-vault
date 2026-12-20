// xe-vault's page: the lock screen (the drives plugged in, the vault's password), then the passwords by category, each
// with a copy button. Everything comes from /api (see public/index.php). The vault key the server hands back at
// unlocking lives in this module's memory only and goes with every request; locking drops it. Nothing secret is ever
// put into markup: elements are built with h() and passwords set as text.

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
const get = async (url) => answer(await fetch(url, { headers: { Accept: 'application/json' } }));
const post = async (url, body) => answer(await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Xe-Vault': '1' }, body: JSON.stringify(body ?? {}) }));

let toastTimer = 0;
function toast(text, bad = false) {
  const el = qs('[data-toast]');
  el.textContent = text;
  el.className = 'toast' + (bad ? ' bad' : '');
  el.hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { el.hidden = true; }, bad ? 7000 : 3500);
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

const state = { drives: [], minPassword: 10, desktop: false, drive: null, key: null, data: null, saved: '', cat: 'all', q: '', shown: new Set() };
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
  if (state.key) {
    if (!state.drives.some((x) => x.path === state.drive)) lock('The drive was unplugged, so the vault is locked.');
    return;
  }
  const seen = JSON.stringify(state.drives.map((x) => [x.path, x.vault, x.passwords, x.writable, x.saved]));
  if (seen !== drivesSeen) {
    drivesSeen = seen;
    drawDrives();
  }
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
  for (const x of state.drives) {
    const can = x.vault || x.writable;
    const what = x.vault ? (x.passwords ? `vault · passwords saved ${when(x.saved)}` : 'vault · no passwords in it yet') : x.writable ? 'no vault yet: one will be made here' : 'no vault, and the drive can\'t be written';
    box.append(h('label', { class: 'drive' },
      h('input', { type: 'radio', name: 'drive', value: x.path, checked: x === pick, disabled: !can }),
      h('span', { class: 'icon', 'aria-hidden': 'true' }, '💾'),
      h('span', { class: 'grow' }, h('b', {}, x.name), h('span', { class: 'what' }, what), h('span', { class: 'mono' }, x.path))));
  }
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

function busy(form, on, text = '') {
  qsa('button, input', form).forEach((el) => { el.disabled = on; });
  qs('[data-busy]').textContent = text;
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
  if (created) toast(`A vault is made on ${drive.name}. Add your first password.`);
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
  for (const e of d.entries) {
    if (e.category) n[e.category] = (n[e.category] ?? 0) + 1;
    else none++;
  }
  const item = (id, name, count, cat = null) => h('button', {
    type: 'button', class: state.cat === id && !state.q ? 'active' : '',
    onclick: () => { state.cat = id; state.q = ''; qs('[data-search]').value = ''; drawSide(); drawMain(); },
  }, h('span', { class: 'name' }, name), h('span', { class: 'count' }, String(count)),
  cat ? h('span', { class: 'edit', role: 'button', tabindex: '0', title: 'Rename or delete', 'aria-label': `Rename or delete ${name}`,
    onclick: (ev) => { ev.stopPropagation(); catDialog(cat); },
    onkeydown: (ev) => { if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); ev.stopPropagation(); catDialog(cat); } } }, '✎') : null);
  nav.append(item('all', 'All passwords', d.entries.length));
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

// endregion

// region unlocked: the passwords

function visible() {
  const q = state.q.trim().toLowerCase();
  let list = state.data.entries;
  if (q) list = list.filter((e) => [e.title, e.username, e.url, e.notes].some((v) => v && v.toLowerCase().includes(q)));
  else if (state.cat === 'none') list = list.filter((e) => !e.category);
  else if (state.cat !== 'all') list = list.filter((e) => e.category === state.cat);
  return [...list].sort((a, b) => a.title.localeCompare(b.title, undefined, { sensitivity: 'base' }) || a.username.localeCompare(b.username));
}

function drawMain() {
  const main = qs('[data-main]');
  main.replaceChildren();
  const d = state.data;
  const q = state.q.trim();
  const cat = d.categories.find((c) => c.id === state.cat);
  const title = q ? `Search: ${q}` : state.cat === 'all' ? 'All passwords' : state.cat === 'none' ? 'No category' : cat?.name ?? 'All passwords';
  const list = visible();
  main.append(h('div', { class: 'head' },
    h('h2', {}, title, h('span', { class: 'count' }, plural(list.length, 'password', 'passwords'))),
    h('button', { type: 'button', class: 'primary', onclick: () => entryDialog(null) }, '＋ Add a password')));
  if (!list.length) {
    main.append(h('div', { class: 'empty' },
      h('p', {}, q ? 'Nothing matches.' : d.entries.length ? 'Nothing in this category yet.' : 'The vault is empty. Add your first password: it\'s encrypted on the drive the moment you save it, and never kept on this computer.'),
      q ? null : h('button', { type: 'button', class: 'primary', onclick: () => entryDialog(null) }, '＋ Add a password')));
    return;
  }
  const ul = h('ul', { class: 'entries' });
  for (const e of list) ul.append(row(e, !!q || state.cat === 'all'));
  main.append(ul);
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

// region the password dialog

const entryForm = qs('[data-entry-form]');
function entryDialog(e) {
  entryForm.reset();
  qs('[data-entry-error]').textContent = '';
  qs('[data-entry-heading]').textContent = e ? e.title : 'New password';
  qs('[data-entry-delete]').hidden = !e;
  const sel = qs('[data-entry-cats]');
  sel.replaceChildren(h('option', { value: '' }, 'No category'), ...[...state.data.categories].sort(byName).map((c) => h('option', { value: c.id }, c.name)), h('option', { value: '+new' }, '＋ A new category…'));
  entryForm.title.value = e?.title ?? '';
  entryForm.username.value = e?.username ?? '';
  entryForm.password.value = e?.password ?? '';
  entryForm.url.value = e?.url ?? '';
  entryForm.notes.value = e?.notes ?? '';
  entryForm.category.value = e?.category ?? (state.cat !== 'all' && state.cat !== 'none' && state.data.categories.some((c) => c.id === state.cat) ? state.cat : '');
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

entryForm.addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const err = qs('[data-entry-error]');
  err.textContent = '';
  let category = entryForm.category.value;
  qsa('button', entryForm).forEach((b) => { b.disabled = true; });
  try {
    if (category === '+new') {
      const name = entryForm.new_category.value.trim();
      if (name === '') throw new Error('Name the new category (or pick one).');
      const r = await post('/api/categories/save', { drive: state.drive, key: state.key, category: { name } });
      category = r.id;
      apply(r);
    }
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
  if (!c || !await confirmBox(`Delete the category “${c.name}”? Its passwords stay, with no category.`)) return;
  try {
    apply(await post('/api/categories/delete', { drive: state.drive, key: state.key, id }));
    closeDialogs();
  } catch (e) { qs('[data-cat-error]').textContent = e.message; }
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
