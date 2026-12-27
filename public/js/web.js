// xe-vault's page on the web (web/public/index.php). Two ways in:
//  - A drive plugged into this phone or computer: its xe-vault folder (or files) picked, its password typed; the
//    vault is opened in this browser alone (backend-files.js: read, never written; nothing is sent anywhere). An
//    account on this server is optional, from the window's ☁ Account: the drive signs in to it with a key device.js
//    makes from the vault key (the server keeps the account's key sealed for the drive), or an account is made for the
//    drive, or the drive is linked to one; what's on the drive is synced into it (sync.js), and the window switches
//    to the account, which can be written. Without an account, nothing online.
//  - A name and the vault's password (an account made here: "Create an account", with an invite code when the
//    server's signup rule is `invite`, typed or filled in by a /join/<code> link); "Sync from the drive" then brings
//    what's newer on a drive into the account.
// app.js is the window once a vault is open, admin.js the Server panel the admin gets in it. The password is
// stretched here (Argon2id), the key opened here, and the server gets only a one-way sign-in secret and sealed
// items (backend-web.js); it can't open anything.

import { store } from './store.js';
import { backend } from './backend-web.js';
import { filesBackend, ours, canHandle, vaultsUnder, filesOfVault, lookAt, rememberedDrives, rememberDrive, forgetRemembered } from './backend-files.js';
import * as fmt from './format.js';
import * as dev from './device.js';
import { sync, said, backendSide } from './sync.js';
import { signIn, secondStep, forgetSecond, gone, onlineVault } from './signin.js';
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
/** A sign-in waiting for its second step (signin.js: the code mailed after the password; holds the stretched password), or null. */
let second = null;
/** The server's rule for new accounts: open | invite | off, null until asked. */
let signup = null;
/** Whether the first account made becomes the server's admin (the config's first_admin, and none yet). */
let firstAdmin = false;

// region signing in with a name

function draw() {
  qsa('[data-new]').forEach((el) => { el.hidden = !creating; });
  qs('[data-code-field]').hidden = !(creating && signup !== 'open');
  // The second step: the code's field in place of the name and password, until it's typed or given up (Back).
  qs('[data-first-step]').hidden = !!second;
  qs('[data-second-step]').hidden = !second;
  qs('[data-second-back]').hidden = !second;
  if (second) qs('[data-second-note]').textContent = second.sent ? `A code was mailed to ${second.hint}: type it here to finish signing in.` : `The code mailed to ${second.hint} a few minutes ago still stands: type it here to finish signing in.`;
  qs('[data-go]').textContent = second ? 'Continue' : creating ? 'Make my vault' : 'Sign in';
  qs('[data-pw]').setAttribute('autocomplete', creating ? 'new-password' : 'current-password');
  const choose = 'choose a name and a password for your vault: it\'s stretched in this browser and opens the vault here; the server never sees it.';
  const first = firstAdmin ? ' This server has no admin yet: the first account made becomes it.' : '';
  qs('[data-lead]').textContent = byDrive
    ? `Plug the drive with your vault into this phone or computer, ${canHandle ? 'find it below (once: this browser then remembers where to look)' : 'pick it below'} and type the drive\'s password. The vault is opened in this browser alone, read-only: nothing is sent anywhere. An account on this server, for a copy online, is optional.`
    : creating
      ? (signup === 'open' ? 'C' + choose.slice(1) : `Type the invite code you were given, then ${choose}`) + first
      : 'Your passwords and files, encrypted in this browser before they go anywhere.';
  qs('[data-switch]').hidden = byDrive || !!second || signup === null || signup === 'off';
  qs('[data-toggle]').textContent = creating ? 'I have an account: sign in' : 'New here? Create an account';
  // The drive's way in stands first, as a button of its own; the account's form follows under "or".
  qs('[data-drive-switch]').hidden = byDrive || !!second;
  qs('[data-or]').textContent = creating ? 'or make an account on this server' : 'or sign in to an account';
  form.hidden = byDrive;
  driveForm.hidden = !byDrive;
  err.textContent = '';
}

function focusFirst() {
  if (byDrive) { qs('[data-drive-pw]').focus(); return; }
  if (second) { qs('[data-second-code]').focus(); return; }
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

/** Signed in to an account (so lock signs out). */
let signedIn = false;
/** The window, open on an account: who, the vault's document; `admin` shows the Server button. */
function open(who, r, created = false) {
  const wasFirst = firstAdmin;
  firstAdmin = firstAdmin && !who.admin;
  signedIn = true;
  form.reset();
  driveForm.reset();
  note.hidden = true;
  draw();
  ui.opened({ name: who.name, path: location.host, drive: false, where: 'the server' }, r, created && !who.admin);
  qs('[data-server]').hidden = !who.admin;
  qs('[data-cloud]').hidden = true;
  if (created && who.admin && wasFirst) toast('Your vault is ready, and you\'re this server\'s admin: 🛠 Server, in the sidebar, has its settings.');
}

/** The second step given up: back to the name and password (the stretched password waiting is zeroed). */
function dropSecond() {
  forgetSecond(second);
  second = null;
  form.code2.value = '';
}
qs('[data-second-back]').addEventListener('click', () => {
  dropSecond();
  draw();
  focusFirst();
});
/** The second step: the code typed, the sign-in finished (or, the pending sign-in over, started again from the password). */
async function finishSecond() {
  const code = form.code2.value.trim();
  if (!/^\d{6}$/.test(code)) { err.textContent = 'Type the six digits from the mail.'; qs('[data-second-code]').focus(); return; }
  ui.busy(form, true, 'Checking the code…');
  const s = second;
  let pw = null;
  try {
    let who;
    let head;
    ({ who, head, pw } = await secondStep(backend, s, code));
    second = null;
    const r = await store.enter('web', fmt.openVaultWith(head, pw));
    open(who, r);
  } catch (e2) {
    // The pending sign-in over (five misses, ten minutes): the name and password again; else the code again.
    if (s.over) {
      second = null;
      form.code2.value = '';
      draw();
    }
    ui.busy(form, false);
    err.textContent = e2.message;
    if (s.over) focusFirst();
    else qs('[data-second-code]').select();
  } finally {
    memzero(pw);
    ui.busy(form, false);
  }
}
form.addEventListener('submit', async (e) => {
  e.preventDefault();
  err.textContent = '';
  if (second) { await finishSecond(); return; }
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
      const got = await signIn(backend, name, password);
      if (got.second) {
        // The server mailed a code: the form asks for it; the stretched password waits in `second`.
        second = got.second;
        form.password.value = '';
        ui.busy(form, false);
        draw();
        focusFirst();
        return;
      }
      let head;
      ({ who, head, pw } = got);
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

// region a drive, opened in this browser

const driveForm = qs('[data-drive-form]');
const driveErr = qs('[data-drive-error]');
const driveFile = qs('[data-drive-file]');
const driveFolder = qs('[data-drive-folder]');
/** The sign-in card shows the drive's way in. */
let byDrive = false;
/** What the person picked from the drive, by name: vault.json and the .xev items (a folder pick brings them all at once). */
let picked = new Map();
/** The drive's name, when a folder pick told it (the handle's name, or the folder's; 'xe-vault' itself says nothing). */
let pickedName = null;
/** The drive open in this browser (or opened, before the account was): {key, head, secret, backend (over its files), files}; forgotten at lock. */
let drive = null;

/** Takes the files picked (this app's only, backend-files.js ours()) into `into`, by name; a folder is the whole drive, so it replaces what was picked before. Answers the folder's name, if the pick told it. */
function take(files, into, whole = false) {
  if (whole) into.clear();
  let name = null;
  for (const f of ours(files)) {
    into.set(f.name, f);
    const top = (f.webkitRelativePath || '').split('/')[0];
    if (top && top !== 'xe-vault') name = top;
  }
  return name;
}
/**
 * Where the drives appear on this computer: the one folder to pick so that this browser lists every drive plugged in
 * from then on (a browser can't look at the drives by itself; a remembered folder it can look under, so a drive that
 * appears there later is found with no picking). Windows has no such folder: each drive is a root of its own.
 */
function whereDrivesAppear() {
  const p = String(navigator.userAgentData?.platform || navigator.platform || '').toLowerCase();
  if (/android/i.test(navigator.userAgent) || p.startsWith('android')) return 'On Android, pick the drive itself.';
  if (p.startsWith('linux')) return 'On Linux the folder your drives appear in is /media/<your name> (Fedora: /run/media/<your name>): in the chooser, Other Locations → Computer → media → your name. Pick it once and every drive you plug in from then on is listed here.';
  if (p.startsWith('mac')) return 'On a Mac that folder is /Volumes: in the chooser press ⇧⌘G and type /Volumes. Pick it once and every drive you plug in from then on is listed here.';
  if (p.startsWith('win')) return 'On Windows there\'s no folder above the drives: pick the drive itself (its letter), once for each.';
  return '';
}
/** What was picked, in words: the drive's name, whether vault.json is there, how many items. */
function pickedWords(map, opened = false, name = null) {
  const items = [...map.keys()].filter((n) => /\.xev$/i.test(n));
  if (!map.size && !opened) return canHandle ? `Nothing picked yet. A browser can't look at your drives until you point at them once: Find the drive, and pick the drive itself or the folder your drives appear in. This browser remembers the place, lists the vaults it finds there from then on, and nothing pops up. ${whereDrivesAppear()}`.trim()
    : 'Nothing picked yet. Pick the drive itself (or its xe-vault folder): the page finds the vault on it. If your browser\'s picker shows files only, pick vault.json, then the files in com.acidtumbleweed.xevault.';
  const parts = [];
  if (map.has('vault.json')) parts.push(name ? `${name}: vault.json` : 'vault.json');
  else parts.push(opened ? 'the drive you opened' : 'no vault.json yet (it opens the items)');
  parts.push(items.length ? `${plural(items.length, 'item', 'items')}${items.includes('passwords.xev') ? ' with the passwords' : ', but no passwords.xev: the vault will look empty'}` : 'no items yet: the vault will look empty');
  return parts.join(' · ');
}
function drawDrive() {
  qs('[data-drive-picked]').textContent = pickedWords(picked, false, pickedName);
  qs('[data-drive-remember-field]').hidden = !canHandle;
}

/** The browser's permission to read a remembered folder, asked inside the person's tap. */
async function allowed(handle) {
  let perm = 'granted';
  try { perm = await handle.requestPermission({ mode: 'read' }); } catch { /* an older handle: try reading */ }
  if (perm !== 'granted') throw new Error(`The browser wasn't allowed to read ${handle.name || 'that folder'}.`);
}
/** A vault found under a folder handle, taken into `into` (its files read). Answers the drive's name. */
async function takeVault(found, into) {
  let files;
  try { files = await filesOfVault(found.vault); } catch (e) {
    if (e?.name === 'NotFoundError') throw new Error(`${found.name} isn't plugged in any more, or its folder moved.`);
    throw e;
  }
  take(files, into, true);
  return found.name;
}
const folderLabel = (name) => (name === 'folder' ? 'the folder you picked' : name);
/** The vaults found, as buttons: one tap takes one. */
const driveButtons = (drives, onPick) => drives.map((d) => h('button', { type: 'button', class: 'drive', title: `Open the vault on ${d.name}`, onclick: () => onPick(d) },
  `💾 ${d.name}`, h('span', { class: 'what' }, d.items ? ` · ${plural(d.items, 'item', 'items')}` : ' · empty')));
/**
 * The scan: each folder this browser remembers (a drive, or the folder drives appear in) is looked at with no prompt,
 * and the vaults found under it are buttons in `box`. A folder the browser must be allowed to read first says so (one
 * tap, the browser's prompt, then the look); one that isn't plugged in says so too. ✕ forgets a folder; Look again looks.
 */
async function drawKnown(box, onPick, say) {
  const list = await rememberedDrives();
  box.hidden = !list.length;
  if (!list.length) { box.replaceChildren(); return; }
  box.replaceChildren(h('p', { class: 'small muted' }, 'Looking at the drives this browser remembers…'));
  const rows = await Promise.all(list.map(async ({ name, handle }) => ({ name, handle, ...(await lookAt(handle)) })));
  const again = () => drawKnown(box, onPick, say);
  box.replaceChildren(...rows.map((r) => {
    const label = folderLabel(r.name);
    const row = h('div', { class: 'known-row' });
    if (r.state === 'ready' && r.drives.length) {
      if (r.drives.length > 1 || r.drives[0].name !== r.name) row.append(h('span', { class: 'small muted' }, `Under ${label}:`));
      row.append(...driveButtons(r.drives, onPick));
    } else if (r.state === 'ready') {
      row.append(h('span', { class: 'small muted' }, `💾 ${label}: no vault on it now.`));
    } else if (r.state === 'ask') {
      row.append(h('button', { type: 'button', class: 'drive', title: 'The browser asks once to read it; then the vaults on it show here', onclick: async () => {
        try { await allowed(r.handle); } catch (e) { say(e.message); return; }
        again();
      } }, `💾 ${label}`, h('span', { class: 'what' }, ' · tap to look')));
    } else if (r.state === 'gone') {
      row.append(h('span', { class: 'small muted' }, `💾 ${label}: not plugged in.`));
    } else {
      row.append(h('span', { class: 'small muted' }, `💾 ${label}: the browser isn't allowed to read it. Forget it and find it again.`));
    }
    row.append(h('button', { type: 'button', class: 'link forget', title: `Forget ${label} in this browser`, 'aria-label': `Forget ${label}`, onclick: async () => { await forgetRemembered(r.name); again(); } }, '✕'));
    return row;
  }), h('div', { class: 'known-row' }, h('button', { type: 'button', class: 'link small', onclick: again }, 'Look again')));
}
/** The folder picker: the File System Access API's where it exists (a handle that can be remembered), else the input's. */
async function pickFolder(input, got) {
  if (!canHandle) { input.click(); return; }
  let handle;
  try { handle = await window.showDirectoryPicker({ id: 'xe-vault-drive', mode: 'read' }); } catch (e) { if (e?.name === 'AbortError') return; throw e; }
  await got(handle);
}
/**
 * A folder just picked: the vaults under it. One is taken at once; several are listed in `box` to tap one; none is said.
 * Remembered (the card's box ticked, or `remember`), it's in the scan from now on.
 */
async function pickedFolder(handle, box, onPick, say, remember) {
  const found = await vaultsUnder(handle);
  const where = handle.name || 'that folder';
  if (remember) await rememberDrive(handle);
  if (!found.length) say(`No vault under ${where}: no xe-vault folder with a vault.json in it.`);
  else if (found.length === 1) await onPick(found[0]);
  else say(`${plural(found.length, 'vault', 'vaults')} under ${where}: tap the drive to open.`);
  if (remember) await drawKnown(box, onPick, say);
  else if (found.length > 1) { box.hidden = false; box.replaceChildren(h('div', { class: 'known-row' }, h('span', { class: 'small muted' }, `Under ${where}:`), ...driveButtons(found, onPick))); }
}

const knownBox = qs('[data-drive-known]');
const sayDrive = (m) => { driveErr.textContent = m; };
const pickedKnown = async (found) => {
  driveErr.textContent = '';
  try {
    pickedName = await takeVault(found, picked);
    drawDrive();
    qs('[data-drive-pw]').focus();
  } catch (e) { driveErr.textContent = e.message; }
};
qs('[data-drive-toggle]').addEventListener('click', async () => {
  byDrive = true;
  creating = false;
  note.hidden = true;
  driveForm.reset();
  draw();
  drawDrive();
  focusFirst();
  // Nothing pops up: the scan of what this browser remembers, then the person's own pick.
  await drawKnown(knownBox, pickedKnown, sayDrive);
});
qs('[data-drive-back]').addEventListener('click', () => {
  byDrive = false;
  picked = new Map();
  pickedName = null;
  driveForm.reset();
  draw();
  focusFirst();
});
qs('[data-drive-pick-folder]').addEventListener('click', () => pickFolder(driveFolder, (handle) => {
  driveErr.textContent = '';
  return pickedFolder(handle, knownBox, pickedKnown, sayDrive, qs('[data-drive-remember]').checked);
}).catch((e) => { driveErr.textContent = e.message; }));
qs('[data-drive-pick]').addEventListener('click', () => driveFile.click());
for (const input of [driveFile, driveFolder]) {
  input.addEventListener('change', () => {
    const name = take(input.files, picked, input === driveFolder);
    if (input === driveFolder) pickedName = name;
    input.value = '';
    driveErr.textContent = '';
    drawDrive();
    if (picked.has('vault.json')) qs('[data-drive-pw]').focus();
  });
}

/** The drive's files and password: its head (checked), the key, the drive's sign-in secret (for an account made for it). */
async function openDrive(fb, password) {
  const head = await fb.head();
  await tick();
  const pw = fmt.stretch(password, head);
  try {
    return { head, key: fmt.openVaultWith(head, pw), secret: fmt.loginSecret(pw), backend: fb };
  } finally { memzero(pw); }
}

driveForm.addEventListener('submit', async (e) => {
  e.preventDefault();
  driveErr.textContent = '';
  if (!picked.has('vault.json')) { driveErr.textContent = `${canHandle ? 'Find' : 'Pick'} the drive first.`; return; }
  if (driveForm.password.value === '') { driveErr.textContent = 'Type the drive\'s password.'; qs('[data-drive-pw]').focus(); return; }
  ui.busy(driveForm, true, 'Opening the drive… a strong password takes a moment.');
  try {
    await fmt.ready;
    const files = [...picked.values()];
    const fb = filesBackend(files);
    const d = await openDrive(fb, driveForm.password.value);
    store.backend = fb;
    let r;
    // The store gets its own copy of the key (enter() zeroes the last one); the drive's stays here for the account and the sync.
    try { r = await store.enter('drive', new Uint8Array(d.key)); } catch (e2) { memzero(d.key); throw e2; }
    drive = { ...d, files, name: pickedName };
    picked = new Map();
    pickedName = null;
    byDrive = false;
    driveForm.reset();
    draw();
    ui.opened({ name: drive.name ?? 'the drive you plugged in', path: 'the files you picked, read in this browser alone', drive: false, readonly: true, where: 'the drive' }, r);
    qs('[data-server]').hidden = true;
    qs('[data-cloud]').hidden = false;
    const here = r.data.sync?.url && sameServer(r.data.sync.url);
    toast(here ? 'Opened from the drive, in this browser alone. This drive syncs with this server: ☁ Account, in the sidebar, opens yours.'
      : 'Opened from the drive, in this browser alone: nothing was sent anywhere. ☁ Account, in the sidebar, keeps a copy online, if you want one.');
  } catch (e2) {
    driveErr.textContent = e2.message;
    qs('[data-drive-pw]').focus();
    qs('[data-drive-pw]').select();
  } finally {
    ui.busy(driveForm, false);
  }
});
/** Whether a server's address (the document's sync.url) is this site. */
function sameServer(url) {
  try { return new URL(url).host.toLowerCase() === host(); } catch { return false; }
}
function forgetDrive() {
  if (!drive) return;
  memzero(drive.key);
  drive = null;
}

// endregion

// region the account, from a drive opened here (optional)

const cloudForm = qs('[data-cloud-form]');
const cloudErr = qs('[data-cloud-error]');
/** The link step's sign-in waiting for its second step (a code mailed; signin.js), or null. */
let cloudSecond = null;
/** The drive's identity, asked of the server and found unknown: the first-use choices are up; {device} until done or closed. */
let first = null;

function drawCloud() {
  qs('[data-cloud-first]').hidden = !first;
  const make = first && qs('input[name=first]:checked', cloudForm)?.value !== 'link' && signup !== 'off';
  qs('[data-cloud-make-choice]').hidden = signup === 'off';
  qs('[data-cloud-choices]').hidden = !!cloudSecond;
  if (first && signup === 'off') qs('input[name=first][value=link]', cloudForm).checked = true;
  qs('[data-cloud-make]').hidden = !first || !make;
  qs('[data-cloud-link]').hidden = !first || make;
  qs('[data-cloud-link-fields]').hidden = !!cloudSecond;
  qs('[data-cloud-second]').hidden = !cloudSecond;
  if (cloudSecond) qs('[data-cloud-second-note]').textContent = `${cloudSecond.sent ? 'A code was mailed to' : 'The code mailed a few minutes ago still stands, at'} ${cloudSecond.hint}: type it here.`;
  qs('[data-cloud-code-field]').hidden = signup !== 'invite';
  qs('[data-cloud-go]').textContent = !first ? 'Open my account with this drive' : cloudSecond ? 'Continue' : make ? 'Make the account and open it' : 'Link the drive and open it';
  if (first) {
    qs('[data-cloud-first-note]').textContent = 'This drive opens no account on this server yet.'
      + (signup === 'off' ? ' The server isn\'t taking new accounts, so link the drive to one you have.' : signup === 'invite' ? ' An account can be made for it with an invite code from the server\'s admin, or it can be linked to one you have.' : ' An account can be made for it, or it can be linked to one you have.');
  }
}
qs('[data-cloud]').addEventListener('click', () => {
  cloudForm.reset();
  cloudErr.textContent = '';
  forgetFirst();
  const status = qs('[data-cloud-status]');
  const here = state.data?.sync?.url && sameServer(state.data.sync.url);
  status.textContent = here ? 'This drive has synced with this server before, so it has an account here (or had one): open it, and what\'s newer on the drive goes in first.' : '';
  status.hidden = !here;
  drawCloud();
  qs('[data-cloud-dialog]').hidden = false;
  qs('[data-cloud-go]').focus();
});
cloudForm.addEventListener('change', (e) => { if (e.target.name === 'first') { drawCloud(); (qs('[data-cloud-make]').hidden ? cloudForm.name : cloudForm.account).focus(); } });
// A dialog closed (Escape, the backdrop, Close): a link step waiting for its code is given up, its stretched password zeroed.
ui.onclose = forgetFirst;
function forgetFirst() {
  forgetSecond(cloudSecond);
  cloudSecond = null;
  if (!first) return;
  first.device.forget();
  first = null;
}
/** The link step's end: the account's key (from the head and the stretched password) sealed for this drive, the drive added, the account opened. */
async function linkDrive(device, who, head, pw) {
  const key = fmt.openVaultWith(head, pw);
  const sealed = dev.sealKey(key, drive.key);
  try { await backend.devices.add({ pub: device.pub, sig: await signed(device, 'link'), box: sealed.box, nonce: sealed.nonce, device: '' }); } catch (e2) { memzero(key); throw e2; }
  forgetFirst();
  await openAccount(who, key);
  toast(`The drive is linked to ${who.name}: from now on it opens the account on its own.`);
}
/** The drive's answer to a fresh challenge from this server, for one action (login, join or link). */
async function signed(device, action) {
  return device.sign(dev.challengeText(host(), await backend.device.challenge(device.pub), action));
}
/** The account is open: what's on the drive synced in, then the window on the account (writable); the drive stays known for "Sync from the drive". */
async function openAccount(who, key, created = false) {
  ui.busy(cloudForm, true, 'Syncing the drive into the account…');
  let r;
  try {
    r = await sync(backendSide('this account', backend, 'web', key), backendSide('the drive', drive.backend, 'drive', drive.key, false), (text) => ui.busy(cloudForm, true, text));
  } catch (e) { memzero(key); throw e; }
  const words = said(r.a, 'this account');
  store.backend = backend;
  const entered = await store.enter('web', key);
  ui.closeDialogs();
  open(who, entered, created);
  toast(`${created ? `An account called ${who.name} is made for this drive. ` : 'Your account is open. '}${words || 'It has everything the drive has.'}`);
}

cloudForm.addEventListener('submit', async (e) => {
  e.preventDefault();
  cloudErr.textContent = '';
  const mode = cloudSecond ? 'second' : first ? (qs('input[name=first]:checked', cloudForm)?.value === 'link' || signup === 'off' ? 'link' : 'make') : 'login';
  if (mode === 'second' && !/^\d{6}$/.test(cloudForm.code2.value.trim())) { cloudErr.textContent = 'Type the six digits from the mail.'; cloudForm.code2.focus(); return; }
  if (mode === 'make' && signup === 'invite' && cloudForm.code.value.trim() === '') { cloudErr.textContent = 'Type the invite code you were given.'; cloudForm.code.focus(); return; }
  if (mode === 'make' && cloudForm.onlinepw.value === '') { cloudErr.textContent = 'Choose a password for the account online.'; cloudForm.onlinepw.focus(); return; }
  if (mode === 'make' && [...cloudForm.onlinepw.value].length < fmt.MIN_PASSWORD) { cloudErr.textContent = `Use at least ${fmt.MIN_PASSWORD} characters (a few words is good).`; cloudForm.onlinepw.focus(); return; }
  if (mode === 'make' && cloudForm.onlinepw.value !== cloudForm.onlinepw2.value) { cloudErr.textContent = 'The two passwords aren\'t the same.'; cloudForm.onlinepw2.focus(); return; }
  if (mode === 'link' && cloudForm.name.value.trim() === '') { cloudErr.textContent = 'Type your account\'s name.'; cloudForm.name.focus(); return; }
  if (mode === 'link' && cloudForm.webpw.value === '') { cloudErr.textContent = 'Type the account\'s password.'; cloudForm.webpw.focus(); return; }
  ui.busy(cloudForm, true, mode === 'login' ? 'Asking the server about this drive…' : mode === 'make' ? 'Making the account… a strong password takes a moment.' : mode === 'second' ? 'Checking the code…' : 'Signing in… a strong password takes a moment.');
  let pw = null;
  try {
    await fmt.ready;
    if (mode === 'login') {
      const device = dev.deviceOf(drive.key);
      let who;
      try { who = await backend.device.login(device.pub, await signed(device, 'login')); } catch (e2) { device.forget(); throw e2; }
      if (who.unknown) {
        first = { device };
        ui.busy(cloudForm, false);
        drawCloud();
        (signup === 'off' ? cloudForm.name : cloudForm.account).focus();
        return;
      }
      device.forget();
      await openAccount(who, dev.openKey(who, drive.key));
    } else if (mode === 'make') {
      const { device } = first;
      // The account's vault is the drive's, under the online password (a stretch or two: a moment).
      await tick();
      const online = onlineVault(drive.head, drive.key, cloudForm.onlinepw.value);
      pw = online.pw;
      const sealed = dev.sealKey(drive.key, drive.key);
      const who = await backend.device.join({ pub: device.pub, sig: await signed(device, 'join'), name: cloudForm.account.value.trim(), code: signup === 'invite' ? cloudForm.code.value.trim() : '',
        head: online.head, secret: fmt.loginSecret(pw), box: sealed.box, nonce: sealed.nonce, device: '' });
      forgetFirst();
      await openAccount(who, new Uint8Array(drive.key), true);
    } else if (mode === 'second') {
      const { device } = first;
      const s = cloudSecond;
      let who;
      let head;
      try { ({ who, head, pw } = await secondStep(backend, s, cloudForm.code2.value.trim())); } catch (e2) {
        if (s.over) { cloudSecond = null; cloudForm.code2.value = ''; }
        throw e2;
      }
      cloudSecond = null;
      await linkDrive(device, who, head, pw);
    } else {
      const { device } = first;
      await tick();
      const got = await signIn(backend, cloudForm.name.value.trim(), cloudForm.webpw.value);
      if (got.second) {
        cloudSecond = got.second;
        cloudForm.webpw.value = '';
        ui.busy(cloudForm, false);
        drawCloud();
        cloudForm.code2.focus();
        return;
      }
      let who;
      let head;
      ({ who, head, pw } = got);
      await linkDrive(device, who, head, pw);
    }
  } catch (e2) {
    drawCloud();
    cloudErr.textContent = e2.message;
  } finally {
    ui.busy(cloudForm, false);
    memzero(pw);
  }
});

// endregion

// region sync from the drive (into the account)

const syncForm = qs('[data-sync-form]');
const syncFiles = qs('[data-sync-files]');
const syncFolder = qs('[data-sync-folder]');
/** What the person picked for the sync, by name: the .xev items, and vault.json when the drive isn't the one opened here. */
let syncPicked = new Map();

let syncName = null;

function drawSync() {
  const items = [...syncPicked.keys()].filter((n) => /\.xev$/i.test(n));
  const head = syncPicked.has('vault.json');
  qs('[data-sync-need-head]').hidden = !!drive;
  qs('[data-sync-pw-field]').hidden = !!drive && !head;
  qs('[data-sync-picked]').textContent = pickedWords(syncPicked, !!drive, syncName);
  qs('[data-sync-go]').disabled = !items.length || (!drive && !head);
}
/** The vault.json picked is the drive's opened here (the same vault id): its key is at hand, so the file isn't needed and no password is asked. */
async function dropOwnHead() {
  const f = syncPicked.get('vault.json');
  if (!drive || !f) return;
  let same = false;
  try { same = JSON.parse(await f.text()).id === drive.head.id; } catch { /* not a head: left for openDrive to refuse */ }
  if (same) syncPicked.delete('vault.json');
}
const saySync = (m) => { qs('[data-sync-error]').textContent = m; };
const syncKnown = async (found) => {
  saySync('');
  try { syncName = await takeVault(found, syncPicked); await dropOwnHead(); } catch (e) { saySync(e.message); }
  drawSync();
};
qs('[data-sync-drive]').addEventListener('click', async () => {
  syncForm.reset();
  // The drive opened here (then the account): its items are at hand; pick again if the stick has changed since.
  syncPicked = new Map();
  syncName = drive?.name ?? null;
  if (drive) { take(drive.files, syncPicked); syncPicked.delete('vault.json'); }
  qs('[data-sync-error]').textContent = '';
  qs('[data-sync-summary]').hidden = true;
  drawSync();
  qs('[data-sync-dialog]').hidden = false;
  await drawKnown(qs('[data-sync-known]'), syncKnown, saySync);
});
qs('[data-sync-pick-folder]').addEventListener('click', () => pickFolder(syncFolder, (handle) => { saySync(''); return pickedFolder(handle, qs('[data-sync-known]'), syncKnown, saySync, false); }).catch((e) => saySync(e.message)));
qs('[data-sync-pick]').addEventListener('click', () => syncFiles.click());
for (const input of [syncFiles, syncFolder]) {
  input.addEventListener('change', async () => {
    const name = take(input.files, syncPicked, input === syncFolder);
    if (input === syncFolder) syncName = name;
    input.value = '';
    qs('[data-sync-error]').textContent = '';
    await dropOwnHead();
    drawSync();
  });
}
syncForm.addEventListener('submit', async (e) => {
  e.preventDefault();
  const errEl = qs('[data-sync-error]');
  errEl.textContent = '';
  const head = syncPicked.has('vault.json');
  if (![...syncPicked.keys()].some((n) => /\.xev$/i.test(n))) { errEl.textContent = 'Pick the drive\'s items first.'; return; }
  if (!drive && !head) { errEl.textContent = 'Pick the drive\'s xe-vault folder, or its vault.json too: it opens the items.'; return; }
  if (head && syncForm.password.value === '') { errEl.textContent = 'Type the drive\'s password.'; syncForm.password.focus(); return; }
  ui.busy(syncForm, true, 'Opening the drive…');
  let key = null;
  try {
    await fmt.ready;
    const fb = filesBackend([...syncPicked.values()]);
    if (head) key = (await openDrive(fb, syncForm.password.value)).key;
    const r = await sync(backendSide('this account', backend, 'web', store.key), backendSide('the drive', fb, 'drive', key ?? drive.key, false), (text) => ui.busy(syncForm, true, text));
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
    memzero(key);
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
  let driveOnly;
  try { ({ devices: list, driveOnly } = await backend.devices.list()); } catch (e) { box.replaceChildren(h('p', { class: 'small bad-text' }, e.message)); return; }
  box.replaceChildren();
  qs('[data-only-drives]').checked = driveOnly === true;
  qs('[data-only-drives]').disabled = !list.length;
  qs('[data-only-drives-field]').classList.toggle('muted', !list.length);
  // A new password doesn't shut a drive out (a drive proves itself with a key of its own), so the password form below says so while any is linked.
  const n = list.length;
  qs('[data-password-drives]').textContent = n ? `${n === 1 ? 'The drive above keeps' : `The ${n} drives above keep`} opening this account whatever its password is: a drive proves itself with a key of its own, not the password. Lost one? Remove it above first, or whoever finds it and knows its password keeps a way in.` : '';
  if (!n) { box.append(h('p', { class: 'small muted' }, 'None yet. Lock, open the drive here, and link it from ☁ Account; or sync with this account from the desktop app.')); return; }
  const mine = drive ? (() => { const dv = dev.deviceOf(drive.key); const pub = dv.pub; dv.forget(); return pub; })() : null;
  for (const d of list) {
    const isMine = d.pub === mine;
    const row = h('div', { class: 'device' + (isMine ? ' mine' : '') },
      h('span', { class: 'grow' }, h('b', {}, d.name || `Drive ${d.pub.slice(0, 10)}`), isMine ? ' (the one you opened here)' : '',
        h('span', { class: 'what' }, `Linked ${when(d.added)}${d.seen ? `, last signed in ${when(d.seen)}` : ', never signed in yet'} · ${d.pub.slice(0, 16)}…`)),
      h('button', { type: 'button', class: 'small danger', onclick: async () => {
        try { await backend.devices.remove(d.pub); toast('The drive no longer opens this account.'); } catch (e) { toast(e.message, true); }
        drawDevices();
      } }, 'Remove'));
    box.append(row);
  }
}
qs('[data-settings]').addEventListener('click', () => {
  if (state.place?.drive || state.place?.readonly) return;
  qs('[data-account-name]').value = state.place?.name ?? '';
  qs('[data-account-error]').textContent = '';
  deleteForm.reset();
  qs('[data-delete-error]').textContent = '';
  drawDevices();
  loadSecond();
});

// The second step when signing in (web/src/Second.php): off, an address and a code to it, the code back (on), off again with the password.
const secondForm = qs('[data-second-form]');
/** What the server says of this account's second step ({kind, hint} or null), whether it can send mail, and the enrolment's pending code (and the address's hint) while one is out. */
let secondState = { on: null, mail: false, pending: null, hint: '' };
const secondMode = () => (secondState.on ? 'stop' : secondState.pending ? 'confirm' : 'ask');
function drawSecondForm() {
  const { on, mail, pending, hint } = secondState;
  const mode = secondMode();
  qs('[data-second-ask]').hidden = mode !== 'ask' || !mail;
  qs('[data-second-confirm]').hidden = mode !== 'confirm';
  qs('[data-second-stop]').hidden = mode !== 'stop';
  qs('[data-second-cancel]').hidden = mode !== 'confirm';
  const go = qs('[data-second-go]');
  go.hidden = mode === 'ask' && !mail;
  go.textContent = mode === 'ask' ? 'Send a code' : mode === 'confirm' ? 'Turn it on' : 'Turn it off';
  go.classList.toggle('danger', mode === 'stop');
  qs('[data-second-status]').textContent = on
    ? `On: after your password, a code mailed to ${on.hint} is asked for too, so the password alone isn't enough. Your drives open the account without it: a drive is already something you have. Lost the mailbox? A drive still opens the account; otherwise the server's admin turns this off (php web/bin/xevault second <name> off, on the server).`
    : pending ? `A code was mailed to ${hint}: type it here, and the step is on. Nothing came? Look in the spam folder, or Cancel and check the address.`
      : mail ? 'Off. With it on, signing in with your name and password also takes a code mailed to you, so the password alone isn\'t enough. Your drives open the account without it: a drive is already something you have.'
        : 'Off, and it can\'t be turned on here yet: this server can\'t send mail. Its admin sets that up on the server (php web/bin/xevault mail).';
}
async function loadSecond() {
  secondForm.reset();
  qs('[data-second-error]').textContent = '';
  secondState = { on: null, mail: false, pending: null, hint: '' };
  qs('[data-second-status]').textContent = 'Looking…';
  qsa('[data-second-ask], [data-second-confirm], [data-second-stop], [data-second-cancel], [data-second-go]').forEach((el) => { el.hidden = true; });
  let me;
  try { me = await backend.me(); } catch (e) { qs('[data-second-status]').textContent = e.message; return; }
  secondState.on = me.second ?? null;
  secondState.mail = me.mail === true;
  drawSecondForm();
}
qs('[data-second-cancel]').addEventListener('click', () => {
  secondState.pending = null;
  secondForm.code.value = '';
  qs('[data-second-error]').textContent = '';
  drawSecondForm();
});
secondForm.addEventListener('submit', async (e) => {
  e.preventDefault();
  const errEl = qs('[data-second-error]');
  errEl.textContent = '';
  const mode = secondMode();
  if (mode === 'ask' && secondForm.to.value.trim() === '') { errEl.textContent = 'Type your email address.'; secondForm.to.focus(); return; }
  if (mode === 'confirm' && !/^\d{6}$/.test(secondForm.code.value.trim())) { errEl.textContent = 'Type the six digits from the mail.'; secondForm.code.focus(); return; }
  if (mode === 'stop' && secondForm.password.value === '') { errEl.textContent = 'Type the account\'s password.'; secondForm.password.focus(); return; }
  qsa('button, input', secondForm).forEach((el) => { el.disabled = true; });
  let pw = null;
  let focus = null;
  try {
    if (mode === 'ask') {
      const r = await backend.second.ask(secondForm.to.value.trim());
      secondState.pending = r.pending;
      secondState.hint = r.hint;
      drawSecondForm();
      focus = secondForm.code;
    } else if (mode === 'confirm') {
      const r = await backend.second.confirm(secondState.pending, secondForm.code.value.trim());
      secondState.on = r.second;
      secondState.pending = null;
      secondForm.reset();
      drawSecondForm();
      toast(`From now on, signing in as ${state.place.name} with the password also takes a code mailed to ${r.second.hint}.`);
    } else {
      // The password once more: its sign-in secret, stretched with the account's own head, as a sign-in makes it.
      const head = await backend.head();
      await tick();
      pw = fmt.stretch(secondForm.password.value, head);
      await backend.second.off(fmt.loginSecret(pw));
      secondState.on = null;
      secondForm.reset();
      drawSecondForm();
      toast('The second step is off: the name and password alone sign in again.');
    }
  } catch (e2) {
    errEl.textContent = e2.message;
    if (gone(e2)) {
      secondState.pending = null;
      secondForm.code.value = '';
      drawSecondForm();
    }
  } finally {
    memzero(pw);
    qsa('button, input', secondForm).forEach((el) => { el.disabled = false; });
    focus?.focus();
  }
});
qs('[data-only-drives]').addEventListener('change', async (e) => {
  const on = e.target.checked;
  try {
    const r = await backend.driveOnly(on);
    e.target.checked = r.driveOnly;
    toast(r.driveOnly ? 'From now on this account opens only with one of its drives.' : 'A name and password sign in to this account again.');
  } catch (e2) {
    e.target.checked = !on;
    toast(e2.message, true);
  }
});
qs('[data-end-others]').addEventListener('click', async () => {
  try {
    const r = await backend.endOtherSessions();
    toast(r.ended ? `Signed out ${plural(r.ended, 'other session', 'other sessions')}.` : 'Nothing else was signed in.');
  } catch (e) { toast(e.message, true); }
});
const deleteForm = qs('[data-delete-form]');
deleteForm.addEventListener('submit', async (e) => {
  e.preventDefault();
  const errEl = qs('[data-delete-error]');
  errEl.textContent = '';
  const password = deleteForm.password.value;
  if (password === '') { errEl.textContent = 'Type the account\'s password.'; deleteForm.password.focus(); return; }
  qsa('button, input', deleteForm).forEach((el) => { el.disabled = true; });
  let pw = null;
  try {
    // The password's sign-in secret, as a sign-in makes it: stretched with the account's own head.
    const head = await backend.head();
    await tick();
    pw = fmt.stretch(password, head);
    await backend.deleteAccount(fmt.loginSecret(pw));
    deleteForm.reset();
    ui.lock('Your account on this server is deleted. Your drives keep their own copies.');
  } catch (e2) { errEl.textContent = e2.message; } finally {
    memzero(pw);
    qsa('button, input', deleteForm).forEach((el) => { el.disabled = false; });
  }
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
  if (signedIn) backend.logout();
  signedIn = false;
  dropSecond();
  store.backend = backend;
  forgetDrive();
  forgetFirst();
  creating = false;
  byDrive = false;
  picked = new Map();
  pickedName = null;
  syncPicked = new Map();
  syncName = null;
  qs('[data-server]').hidden = true;
  qs('[data-cloud]').hidden = true;
  draw();
  setTimeout(focusFirst, 50);
};

wireServer();
start();
