// xe-vault's page on the web (web/public/index.php): sign in with a name and the vault's password, or join with an
// invite link (/join/<token>) and choose a password; app.js is the window once the vault is open. The password is
// stretched here (Argon2id), the key opened here, and the server gets only a one-way sign-in secret and sealed items
// (backend-web.js); it can't open anything.

import { store } from './store.js';
import { backend } from './backend-web.js';
import * as fmt from './format.js';
import { ui, qs, qsa } from './app.js';

store.backend = backend;
const form = qs('[data-signin]');
const err = qs('[data-error]');
const note = qs('[data-note]');
const tick = () => new Promise((r) => setTimeout(r, 30));
/** An invite being used: {token, name}, else null. */
let joining = null;

function draw() {
  qsa('[data-new]').forEach((el) => { el.hidden = !joining; });
  qs('[data-name-field]').hidden = !!joining;
  qs('[data-go]').textContent = joining ? 'Make my vault' : 'Sign in';
  qs('[data-pw]').setAttribute('autocomplete', joining ? 'new-password' : 'current-password');
  qs('[data-lead]').textContent = joining
    ? `Welcome, ${joining.name}. Choose the password for your vault: it's stretched in this browser and opens the vault here; the server never sees it.`
    : 'Your passwords and files, encrypted in this browser before they go anywhere. Sign in to open your vault.';
}

async function start() {
  const m = /^\/join\/([A-Za-z0-9_-]{16,})\/?$/.exec(location.pathname);
  if (m) {
    try {
      const { name } = await backend.invite(m[1]);
      joining = { token: m[1], name };
    } catch (e) {
      note.textContent = `That invite can't be used: ${e.message}`;
      note.hidden = false;
      history.replaceState(null, '', '/');
    }
  }
  draw();
  (joining ? qs('[data-pw]') : qs('[data-name]')).focus();
}

form.addEventListener('submit', async (e) => {
  e.preventDefault();
  err.textContent = '';
  const password = form.password.value;
  const name = form.name.value.trim();
  if (!joining && name === '') { err.textContent = 'Type your name.'; qs('[data-name]').focus(); return; }
  if (password === '') { err.textContent = 'Type the vault\'s password.'; qs('[data-pw]').focus(); return; }
  if (joining && [...password].length < fmt.MIN_PASSWORD) { err.textContent = `Use at least ${fmt.MIN_PASSWORD} characters (a few words is good).`; return; }
  if (joining && password !== form.password2.value) { err.textContent = 'The two passwords aren\'t the same.'; return; }
  ui.busy(form, true, joining ? 'Making your vault… a strong password takes a moment.' : 'Opening… a strong password takes a moment.');
  let pw = null;
  let key = null;
  try {
    await fmt.ready;
    await tick();
    let who;
    let r;
    if (joining) {
      const v = fmt.newVault(password);
      key = v.key;
      pw = v.pw;
      who = await backend.join(joining.token, v.head, fmt.loginSecret(pw));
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
    const created = !!joining;
    joining = null;
    history.replaceState(null, '', '/');
    form.reset();
    note.hidden = true;
    draw();
    ui.opened({ name: who.name, path: location.host, drive: false, where: 'the server' }, r, created);
  } catch (e2) {
    err.textContent = e2.message;
    qs('[data-pw]').focus();
    qs('[data-pw]').select();
  } finally {
    if (pw) fmt.sodium.memzero(pw);
    ui.busy(form, false);
  }
});

ui.onlock = () => {
  backend.logout();
  draw();
  setTimeout(() => (joining ? qs('[data-pw]') : qs('[data-name]'))?.focus(), 50);
};

start();
