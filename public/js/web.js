// xe-vault's page on the web (web/public/index.php): sign in with a name and the vault's password, or make an account
// (a name, a password, and an invite code when the server's signup rule is `invite`: typed, or filled in by a
// /join/<code> link); app.js is the window once the vault is open, and admin.js the Server panel the admin gets in it.
// The password is stretched here (Argon2id), the key opened here, and the server gets only a one-way sign-in secret and
// sealed items (backend-web.js); it can't open anything.

import { store } from './store.js';
import { backend } from './backend-web.js';
import * as fmt from './format.js';
import { ui, qs, qsa, toast } from './app.js';
import { wireServer } from './admin.js';

store.backend = backend;
const form = qs('[data-signin]');
const err = qs('[data-error]');
const note = qs('[data-note]');
const tick = () => new Promise((r) => setTimeout(r, 30));
/** The form makes an account (else it signs in). */
let creating = false;
/** The server's rule for new accounts: open | invite | off, null until asked. */
let signup = null;
/** Whether the first account made becomes the server's admin (the config's first_admin, and none yet). */
let firstAdmin = false;

function draw() {
  qsa('[data-new]').forEach((el) => { el.hidden = !creating; });
  qs('[data-code-field]').hidden = !(creating && signup !== 'open');
  qs('[data-go]').textContent = creating ? 'Make my vault' : 'Sign in';
  qs('[data-pw]').setAttribute('autocomplete', creating ? 'new-password' : 'current-password');
  const choose = 'choose a name and a password for your vault: it\'s stretched in this browser and opens the vault here; the server never sees it.';
  const first = firstAdmin ? ' This server has no admin yet: the first account made becomes it.' : '';
  qs('[data-lead]').textContent = creating
    ? (signup === 'open' ? 'C' + choose.slice(1) : `Type the invite code you were given, then ${choose}`) + first
    : 'Your passwords and files, encrypted in this browser before they go anywhere. Sign in to open your vault.';
  qs('[data-switch]').hidden = signup === null || signup === 'off';
  qs('[data-toggle]').textContent = creating ? 'I have an account: sign in' : 'New here? Create an account';
  err.textContent = '';
}

function focusFirst() {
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
  let key = null;
  try {
    await fmt.ready;
    await tick();
    let who;
    let r;
    if (creating) {
      const v = fmt.newVault(password);
      key = v.key;
      pw = v.pw;
      who = await backend.join(name, code === '' ? null : code, v.head, fmt.loginSecret(pw));
      r = await store.enter('web', key);
    } else {
      const k = await backend.kdf(name);
      pw = fmt.stretch(password, fmt.hex.to(k.salt), Number(k.ops), Number(k.mem));
      who = await backend.login(name, fmt.loginSecret(pw));
      const head = await backend.head();
      if (!head) throw new Error('Your account has no vault yet: ask for a new invite.');
      key = fmt.openVaultWith(head, pw);
      r = await store.enter('web', key);
    }
    const created = creating;
    creating = false;
    firstAdmin = firstAdmin && !who.admin;
    form.reset();
    note.hidden = true;
    draw();
    ui.opened({ name: who.name, path: location.host, drive: false, where: 'the server' }, r, created && !who.admin);
    qs('[data-server]').hidden = !who.admin;
    if (created && who.admin) toast('Your vault is ready, and you\'re this server\'s admin: 🛠 Server, in the sidebar, has its settings.');
  } catch (e2) {
    err.textContent = e2.message;
    const at = /name/i.test(e2.message) && creating ? qs('[data-name]') : /invite/i.test(e2.message) ? qs('[data-code]') : qs('[data-pw]');
    at.focus();
    at.select();
  } finally {
    if (pw) fmt.sodium.memzero(pw);
    ui.busy(form, false);
  }
});

ui.onlock = () => {
  backend.logout();
  creating = false;
  qs('[data-server]').hidden = true;
  draw();
  setTimeout(focusFirst, 50);
};

wireServer();
start();
