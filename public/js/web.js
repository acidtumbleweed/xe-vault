// xe-vault's page on the web (web/public/index.php): sign in with a name and the vault's password, or make an account
// (a name, a password, and an invite code when the server's signup rule is `invite`: typed, or filled in by a
// /join/<code> link), or sign in with a drive plugged into this phone or computer (its vault.json picked, its
// password typed: device.js makes the drive's signing key from its vault key, and the server keeps the account's key
// sealed for the drive); app.js is the window once the vault is open, admin.js the Server panel the admin gets in
// it, and sync.js brings what's newer on the drive into the account ("Sync from the drive"). The password is
// stretched here (Argon2id), the key opened here, and the server gets only a one-way sign-in secret and sealed
// items (backend-web.js); it can't open anything.

import { store } from './store.js';
import { backend } from './backend-web.js';
import * as fmt from './format.js';
import * as doc from './document.js';
import * as dev from './device.js';
import { sync, said, backendSide, filesSide } from './sync.js';
import { ui, state, qs, qsa, h, toast, when, plural } from './app.js';
import { wireServer } from './admin.js';

store.backend = backend;
const form = qs('[data-signin]');
const err = qs('[data-error]');
const note = qs('[data-note]');
const tick = () => new Promise((r) => setTimeout(r, 30));
const memzero = (b) => { if (b) fmt.sodium.memzero(b); };
const host = () => location.host.toLowerCase();
/** The form makes an account (else it signs in). */
let creating = false;
/** The server's rule for new accounts: open | invite | off, null until asked. */
let signup = null;
/** Whether the first account made becomes the server's admin (the config's first_admin, and none yet). */
let firstAdmin = false;

// region signing in with a name

function draw() {
  qsa('[data-new]').forEach((el) => { el.hidden = !creating; });
  qs('[data-code-field]').hidden = !(creating && signup !== 'open');
  qs('[data-go]').textContent = creating ? 'Make my vault' : 'Sign in';
  qs('[data-pw]').setAttribute('autocomplete', creating ? 'new-password' : 'current-password');
  const choose = 'choose a name and a password for your vault: it\'s stretched in this browser and opens the vault here; the server never sees it.';
  const first = firstAdmin ? ' This server has no admin yet: the first account made becomes it.' : '';
  qs('[data-lead]').textContent = byDrive
    ? 'Plug the drive with your vault into this phone or computer, pick xe-vault/vault.json on it and type the drive\'s password. The drive proves itself to the server with a key made from its vault\'s; nothing of it is kept here or there.'
    : creating
      ? (signup === 'open' ? 'C' + choose.slice(1) : `Type the invite code you were given, then ${choose}`) + first
      : 'Your passwords and files, encrypted in this browser before they go anywhere. Sign in to open your vault.';
  qs('[data-switch]').hidden = byDrive || signup === null || signup === 'off';
  qs('[data-toggle]').textContent = creating ? 'I have an account: sign in' : 'New here? Create an account';
  qs('[data-drive-switch]').hidden = byDrive;
  form.hidden = byDrive;
  driveForm.hidden = !byDrive;
  err.textContent = '';
}

function focusFirst() {
  if (byDrive) { (first ? qs('input[name=account]', driveForm) : qs('[data-drive-pw]')).focus(); return; }
  const code = qs('[data-code]');
  (creating && signup !== 'open' && code.value === '' ? code : qs('[data-name]')).focus();
}

async function start() {
  const m = /^\/join\/([A-Za-z0-9_-]{16,})\/?$/.exec(location.pathname);
  try {
    const me = await backend.me();
    signup = me.signup ?? 'invite';
    firstAdmin = me.firstAdmin === true;
  } catch { signup = 'invite'; }
  if (m) {
    history.replaceState(null, '', '/');
    if (signup === 'off') {
      note.textContent = 'This server isn\'t taking new accounts right now.';
      note.hidden = false;
    } else {
      creating = true;
      qs('[data-code]').value = m[1];
      if (signup === 'invite') {
        try { await backend.invite(m[1]); } catch (e) {
          note.textContent = `That invite can't be used: ${e.message}`;
          note.hidden = false;
        }
      }
    }
  }
  draw();
  focusFirst();
}

qs('[data-toggle]').addEventListener('click', () => {
  creating = !creating;
  note.hidden = true;
  draw();
  focusFirst();
});

/** The window, open: who, the vault's document; `admin` shows the Server button. */
function open(who, r, created = false) {
  const wasFirst = firstAdmin;
  firstAdmin = firstAdmin && !who.admin;
  form.reset();
  driveForm.reset();
  note.hidden = true;
  draw();
  ui.opened({ name: who.name, path: location.host, drive: false, where: 'the server' }, r, created && !who.admin);
  qs('[data-server]').hidden = !who.admin;
  if (created && who.admin && wasFirst) toast('Your vault is ready, and you\'re this server\'s admin: 🛠 Server, in the sidebar, has its settings.');
}

form.addEventListener('submit', async (e) => {
  e.preventDefault();
  err.textContent = '';
  const password = form.password.value;
  const name = form.name.value.trim();
  const code = creating && signup !== 'open' ? form.code.value.trim() : '';
  if (name === '') { err.textContent = creating ? 'Choose a name.' : 'Type your name.'; qs('[data-name]').focus(); return; }
  if (creating && signup === 'invite' && code === '') { err.textContent = 'Type the invite code you were given.'; qs('[data-code]').focus(); return; }
  if (password === '') { err.textContent = creating ? 'Choose the vault\'s password.' : 'Type the vault\'s password.'; qs('[data-pw]').focus(); return; }
  if (creating && [...password].length < fmt.MIN_PASSWORD) { err.textContent = `Use at least ${fmt.MIN_PASSWORD} characters (a few words is good).`; return; }
  if (creating && password !== form.password2.value) { err.textContent = 'The two passwords aren\'t the same.'; return; }
  ui.busy(form, true, creating ? 'Making your vault… a strong password takes a moment.' : 'Opening… a strong password takes a moment.');
  let pw = null;
  try {
    await fmt.ready;
    await tick();
    let who;
    let r;
    if (creating) {
      const v = fmt.newVault(password);
      pw = v.pw;
      who = await backend.join(name, code === '' ? null : code, v.head, fmt.loginSecret(pw));
      r = await store.enter('web', v.key);
    } else {
      const k = await backend.kdf(name);
      pw = fmt.stretch(password, fmt.hex.to(k.salt), Number(k.ops), Number(k.mem));
      who = await backend.login(name, fmt.loginSecret(pw));
      const head = await backend.head();
      if (!head) throw new Error('Your account has no vault yet: ask for a new invite.');
      r = await store.enter('web', fmt.openVaultWith(head, pw));
    }
    const created = creating;
    creating = false;
    open(who, r, created);
  } catch (e2) {
    err.textContent = e2.message;
    const at = /name/i.test(e2.message) && creating ? qs('[data-name]') : /invite/i.test(e2.message) ? qs('[data-code]') : qs('[data-pw]');
    at.focus();
    at.select();
  } finally {
    memzero(pw);
    ui.busy(form, false);
  }
});

// endregion

// region signing in with a drive

const driveForm = qs('[data-drive-form]');
const driveErr = qs('[data-drive-error]');
const driveFile = qs('[data-drive-file]');
/** The sign-in card shows the drive's way in. */
let byDrive = false;
/** The vault.json picked from the drive (a File), or null. */
let picked = null;
/** The drive opened and found unknown to the server: what the first use needs, until it's done or the person goes back. */
let first = null;
/** The drive the vault was opened with, while it's open: {key, device, head}; "Sync from the drive" uses it without asking again. */
let drive = null;

function drawDrive() {
  qs('[data-drive-file-name]').textContent = picked ? `${picked.name} (${doc.sizeText(picked.size)})` : 'In the drive\'s xe-vault folder.';
  qs('[data-drive-pw-field]').hidden = !!first;
  qs('[data-drive-first]').hidden = !first;
  qs('[data-drive-pick]').hidden = !!first;
  qs('[data-drive-file-name]').hidden = !!first;
  const make = first && qs('input[name=first]:checked', driveForm)?.value !== 'link' && signup !== 'off';
  qs('[data-drive-make-choice]').hidden = signup === 'off';
  if (first && signup === 'off') qs('input[name=first][value=link]', driveForm).checked = true;
  qs('[data-drive-make]').hidden = !first || !make;
  qs('[data-drive-link]').hidden = !first || make;
  qs('[data-drive-code-field]').hidden = signup !== 'invite';
  qs('[data-drive-go]').textContent = !first ? 'Sign in with the drive' : make ? 'Make the account' : 'Link the drive';
  if (first) {
    qs('[data-drive-first-note]').textContent = 'This drive opens no account on this server yet.'
      + (signup === 'off' ? ' The server isn\'t taking new accounts, so link it to one you have.' : signup === 'invite' ? ' An account can be made for it with an invite code, or it can be linked to one you have.' : ' An account can be made for it, or it can be linked to one you have.');
  }
}
qs('[data-drive-toggle]').addEventListener('click', () => {
  byDrive = true;
  creating = false;
  first = null;
  note.hidden = true;
  driveForm.reset();
  draw();
  drawDrive();
  if (!picked) driveFile.click();
  else focusFirst();
});
qs('[data-drive-back]').addEventListener('click', () => {
  if (first) { forgetFirst(); drawDrive(); driveErr.textContent = ''; focusFirst(); return; }
  byDrive = false;
  picked = null;
  driveForm.reset();
  draw();
  focusFirst();
});
qs('[data-drive-pick]').addEventListener('click', () => driveFile.click());
driveFile.addEventListener('change', () => {
  picked = driveFile.files[0] ?? picked;
  driveFile.value = '';
  driveErr.textContent = '';
  drawDrive();
  if (picked) qs('[data-drive-pw]').focus();
});
driveForm.addEventListener('change', (e) => { if (e.target.name === 'first') { drawDrive(); focusFirst(); } });
function forgetFirst() {
  if (!first) return;
  memzero(first.key);
  first.device.forget();
  first = null;
}

/** vault.json as picked: its head (checked) and the key it opens with the password; the drive's identity from the key. */
async function openDrive(file, password) {
  let head;
  try { head = fmt.checkHead(JSON.parse(await file.text())); } catch { throw new Error(`${file.name} isn't a vault's vault.json: pick the one in the drive's xe-vault folder.`); }
  await tick();
  const pw = fmt.stretch(password, head);
  try {
    const key = fmt.openVaultWith(head, pw);
    return { head, key, device: dev.deviceOf(key), secret: fmt.loginSecret(pw) };
  } finally { memzero(pw); }
}
/** The drive's answer to a fresh challenge from this server. */
async function signed(device) {
  return device.sign(dev.challengeText(host(), await backend.device.challenge(device.pub)));
}
/** The drive is the way in from now on: kept for "Sync from the drive", forgotten at lock. */
function keepDrive(d) {
  drive = { key: d.key, device: d.device, head: d.head };
  first = null;
  picked = null;
}

driveForm.addEventListener('submit', async (e) => {
  e.preventDefault();
  driveErr.textContent = '';
  if (!first && !picked) { driveErr.textContent = 'Pick vault.json on the drive first.'; driveFile.click(); return; }
  if (!first && driveForm.password.value === '') { driveErr.textContent = 'Type the drive\'s password.'; qs('[data-drive-pw]').focus(); return; }
  const mode = first ? (qs('input[name=first]:checked', driveForm)?.value === 'link' || signup === 'off' ? 'link' : 'make') : 'login';
  if (mode === 'make' && signup === 'invite' && driveForm.code.value.trim() === '') { driveErr.textContent = 'Type the invite code you were given.'; driveForm.code.focus(); return; }
  if (mode === 'link' && driveForm.name.value.trim() === '') { driveErr.textContent = 'Type your account\'s name.'; driveForm.name.focus(); return; }
  if (mode === 'link' && driveForm.webpw.value === '') { driveErr.textContent = 'Type the account\'s password.'; driveForm.webpw.focus(); return; }
  ui.busy(driveForm, true, mode === 'login' ? 'Opening the drive… a strong password takes a moment.' : mode === 'make' ? 'Making the account…' : 'Signing in… a strong password takes a moment.');
  let pw = null;
  try {
    await fmt.ready;
    if (mode === 'login') {
      const d = await openDrive(picked, driveForm.password.value);
      let who;
      try { who = await backend.device.login(d.device.pub, await signed(d.device)); } catch (e2) {
        memzero(d.key);
        d.device.forget();
        throw e2;
      }
      if (who.unknown) {
        first = d;
        driveForm.password.value = '';
        drawDrive();
        ui.busy(driveForm, false);
        focusFirst();
        return;
      }
      const key = dev.openKey(who, d.key);
      const r = await store.enter('web', key);
      keepDrive(d);
      open(who, r);
    } else if (mode === 'make') {
      const d = first;
      const sealed = dev.sealKey(d.key, d.key);
      const who = await backend.device.join({ pub: d.device.pub, sig: await signed(d.device), name: driveForm.account.value.trim(), code: signup === 'invite' ? driveForm.code.value.trim() : '',
        head: d.head, secret: d.secret, box: sealed.box, nonce: sealed.nonce, device: '' });
      const r = await store.enter('web', new Uint8Array(d.key));
      keepDrive(d);
      open(who, r, true);
    } else {
      const d = first;
      const name = driveForm.name.value.trim();
      const k = await backend.kdf(name);
      pw = fmt.stretch(driveForm.webpw.value, fmt.hex.to(k.salt), Number(k.ops), Number(k.mem));
      const who = await backend.login(name, fmt.loginSecret(pw));
      const head = await backend.head();
      if (!head) throw new Error('That account has no vault yet.');
      const key = fmt.openVaultWith(head, pw);
      const sealed = dev.sealKey(key, d.key);
      await backend.devices.add({ pub: d.device.pub, sig: await signed(d.device), box: sealed.box, nonce: sealed.nonce, device: '' });
      const r = await store.enter('web', key);
      keepDrive(d);
      open(who, r);
      toast(`The drive is linked to ${who.name}: from now on it signs in on its own.`);
    }
  } catch (e2) {
    driveErr.textContent = e2.message;
    if (mode === 'login') { qs('[data-drive-pw]').focus(); qs('[data-drive-pw]').select(); }
  } finally {
    memzero(pw);
    ui.busy(driveForm, false);
  }
});

// endregion

// region sync from the drive

const syncForm = qs('[data-sync-form]');
const syncFiles = qs('[data-sync-files]');
/** What the person picked for the sync, by name: the .xev items, and vault.json when the drive isn't the one signed in with. */
let syncPicked = new Map();

function drawSync() {
  const items = [...syncPicked.keys()].filter((n) => /\.xev$/i.test(n));
  const head = syncPicked.get('vault.json') ?? null;
  const needHead = !drive && !head;
  qs('[data-sync-need-head]').hidden = !!drive;
  qs('[data-sync-pw-field]').hidden = !!drive && !head;
  qs('[data-sync-picked]').textContent = !syncPicked.size ? 'Nothing picked yet.'
    : [items.length ? `${plural(items.length, 'item', 'items')}${items.includes('passwords.xev') ? ' (the passwords among them)' : ' (no passwords.xev yet)'}` : 'no items yet', head ? 'vault.json' : drive ? 'the drive you signed in with' : 'no vault.json yet'].join(' · ');
  qs('[data-sync-go]').disabled = !items.length || needHead;
}
qs('[data-sync-drive]').addEventListener('click', () => {
  syncForm.reset();
  syncPicked = new Map();
  qs('[data-sync-error]').textContent = '';
  qs('[data-sync-summary]').hidden = true;
  drawSync();
  qs('[data-sync-dialog]').hidden = false;
  syncFiles.click();
});
qs('[data-sync-pick]').addEventListener('click', () => syncFiles.click());
syncFiles.addEventListener('change', () => {
  for (const f of syncFiles.files) if (/\.xev$/i.test(f.name) || f.name === 'vault.json') syncPicked.set(f.name, f);
  syncFiles.value = '';
  qs('[data-sync-error]').textContent = '';
  drawSync();
});
syncForm.addEventListener('submit', async (e) => {
  e.preventDefault();
  const errEl = qs('[data-sync-error]');
  errEl.textContent = '';
  const head = syncPicked.get('vault.json') ?? null;
  const items = [...syncPicked.values()].filter((f) => /\.xev$/i.test(f.name));
  if (!items.length) { errEl.textContent = 'Pick the drive\'s items first.'; return; }
  if (!drive && !head) { errEl.textContent = 'Pick the drive\'s vault.json too: it opens the items.'; return; }
  if (head && syncForm.password.value === '') { errEl.textContent = 'Type the drive\'s password.'; syncForm.password.focus(); return; }
  ui.busy(syncForm, true, 'Opening the drive…');
  let key = null;
  try {
    if (head) {
      await fmt.ready;
      await tick();
      const d = await openDrive(head, syncForm.password.value);
      d.device.forget();
      key = d.key;
    }
    const r = await sync(backendSide('this account', backend, 'web', store.key), filesSide('the drive', items, key ?? drive.key), (text) => ui.busy(syncForm, true, text));
    store.data = r.data;
    store.saved = r.a.saved;
    ui.apply({ data: r.data, saved: r.a.saved });
    const words = said(r.a, 'this account');
    ui.busy(syncForm, false);
    qs('[data-sync-summary]').textContent = `Done. ${words || 'Nothing was newer on the drive: this account has it all.'}`;
    qs('[data-sync-summary]').hidden = false;
    toast(words ? `Synced from the drive. ${words}` : 'Synced: nothing was newer on the drive.');
  } catch (e2) {
    ui.busy(syncForm, false);
    errEl.textContent = e2.message;
  } finally {
    if (key && key !== drive?.key) memzero(key);
    drawSync();
  }
});

// endregion

// region the account in Settings: its name, the drives that open it

const accountForm = qs('[data-account-form]');
async function drawDevices() {
  const box = qs('[data-devices]');
  box.replaceChildren(h('p', { class: 'small muted' }, 'Looking…'));
  let list;
  try { list = await backend.devices.list(); } catch (e) { box.replaceChildren(h('p', { class: 'small bad-text' }, e.message)); return; }
  box.replaceChildren();
  if (!list.length) { box.append(h('p', { class: 'small muted' }, 'None yet. Sign out, then "Sign in with a drive" and link it; or sync with this account from the desktop app.')); return; }
  for (const d of list) {
    const mine = drive && d.pub === drive.device.pub;
    const row = h('div', { class: 'device' + (mine ? ' mine' : '') },
      h('span', { class: 'grow' }, h('b', {}, d.name || `Drive ${d.pub.slice(0, 10)}`), mine ? ' (the one you\'re signed in with)' : '',
        h('span', { class: 'what' }, `Linked ${when(d.added)}${d.seen ? `, last signed in ${when(d.seen)}` : ', never signed in yet'} · ${d.pub.slice(0, 16)}…`)),
      h('button', { type: 'button', class: 'small danger', onclick: async () => {
        try { await backend.devices.remove(d.pub); toast('The drive no longer opens this account.'); } catch (e) { toast(e.message, true); }
        drawDevices();
      } }, 'Remove'));
    box.append(row);
  }
}
qs('[data-settings]').addEventListener('click', () => {
  if (state.place?.drive) return;
  qs('[data-account-name]').value = state.place?.name ?? '';
  qs('[data-account-error]').textContent = '';
  drawDevices();
});
accountForm.addEventListener('submit', async (e) => {
  e.preventDefault();
  const errEl = qs('[data-account-error]');
  errEl.textContent = '';
  const name = accountForm.name.value.trim();
  if (name === state.place.name) return;
  qsa('button, input', accountForm).forEach((el) => { el.disabled = true; });
  try {
    const r = await backend.rename(name);
    state.place.name = r.name;
    accountForm.name.value = r.name;
    qs('[data-drive-line]').textContent = `☁ ${r.name}`;
    toast(`This account is called ${r.name} now.`);
  } catch (e2) { errEl.textContent = e2.message; } finally { qsa('button, input', accountForm).forEach((el) => { el.disabled = false; }); }
});

// endregion

ui.onlock = () => {
  backend.logout();
  if (drive) { memzero(drive.key); drive.device.forget(); drive = null; }
  forgetFirst();
  creating = false;
  byDrive = false;
  picked = null;
  syncPicked = new Map();
  qs('[data-server]').hidden = true;
  draw();
  setTimeout(focusFirst, 50);
};

wireServer();
start();
