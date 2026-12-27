// xe-vault's page in the desktop app (and on php -S): the lock screen lists the drives plugged in and takes the
// vault's password; app.js is the window once it's open. The files live on the drive, through public/index.php
// (backend.js); the key lives here, in the page (store.js). "Sync with the web" makes the drive and an account on an
// xe-vault web server the same, both ways (sync.js): the drive signs in there with the key device.js makes from its
// vault key (backend-web.js against that server, a token instead of a cookie), the first time making an account for
// the drive or linking it to one the person has.

import { store } from './store.js';
import { backend } from './backend.js';
import { webBackend } from './backend-web.js';
import * as fmt from './format.js';
import * as dev from './device.js';
import { sync, said, backendSide } from './sync.js';
import { signIn, secondStep, forgetSecond, onlineVault } from './signin.js';
import { ui, state, qs, qsa, h, toast } from './app.js';
const { MIN_PASSWORD } = fmt;

store.backend = backend;
let drivesSeen = '';

async function pollDrives() {
  let d;
  try { d = await backend.drives(); } catch (e) {
    if (!state.unlocked) qs('[data-drives]').replaceChildren(h('p', { class: 'bad-text' }, `The drives can't be read: ${e.message}`));
    return;
  }
  const seen = JSON.stringify(d.drives.map((x) => [x.path, x.vault, x.passwords, x.writable, x.saved, x.files]));
  if (state.unlocked) {
    if (!d.drives.some((x) => x.path === state.drive)) ui.lock('The drive was unplugged, so the vault is locked.');
    else if (seen !== drivesSeen) ui.setDrives(d.drives);
    drivesSeen = seen;
    return;
  }
  ui.setDrives(d.drives);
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
  for (const x of state.drives) box.append(ui.driveRow(x, 'drive', x === pick, x.vault || x.writable));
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
  if (create && [...password].length < MIN_PASSWORD) { err.textContent = `Use at least ${MIN_PASSWORD} characters (a few words is good).`; return; }
  if (create && password !== form.password2.value) { err.textContent = 'The two passwords aren\'t the same.'; return; }
  ui.busy(form, true, create ? 'Making the vault… a strong password takes a moment.' : 'Opening… a strong password takes a moment.');
  try {
    const r = await store.unlock(x.path, password, create);
    form.reset();
    ui.opened({ name: x.name, path: x.path, drive: true, where: 'the drive' }, r, create);
  } catch (e2) {
    err.textContent = e2.message;
    qs('[data-pw]').focus();
    qs('[data-pw]').select();
  } finally {
    ui.busy(form, false);
  }
});

// region sync with the web

const syncForm = qs('[data-sync-web-form]');
const syncErr = qs('[data-sync-web-error]');
const tick = () => new Promise((r) => setTimeout(r, 30));
const memzero = (b) => { if (b) fmt.sodium.memzero(b); };
/** The server signed in to with this drive, while the vault is open: {url, host, backend, key (the account's), who}. */
let web = null;
/** The server found not to know this drive: what the first use needs, until done or the dialog closes: {url, host, backend, device, signup}. */
let first = null;

function drawSyncWeb() {
  qs('[data-sync-web-first]').hidden = !first;
  qs('[data-sync-url]').disabled = !!first || !!web;
  const make = first && qs('input[name=first]:checked', syncForm)?.value !== 'link' && first.signup !== 'off';
  qs('[data-sync-web-make-choice]').hidden = !!first && first.signup === 'off';
  qs('[data-sync-web-choices]').hidden = !!second;
  if (first && first.signup === 'off') qs('input[name=first][value=link]', syncForm).checked = true;
  qs('[data-sync-web-make]').hidden = !first || !make;
  qs('[data-sync-web-link]').hidden = !first || make;
  qs('[data-sync-web-link-fields]').hidden = !!second;
  qs('[data-sync-web-second]').hidden = !second;
  if (second) qs('[data-sync-web-second-note]').textContent = `${second.sent ? 'A code was mailed to' : 'The code mailed a few minutes ago still stands, at'} ${second.hint}: type it here.`;
  qs('[data-sync-web-code-field]').hidden = first?.signup !== 'invite';
  qs('[data-sync-web-go]').textContent = !first ? (web ? 'Sync again' : 'Sync') : second ? 'Continue' : make ? 'Make the account and sync' : 'Link the drive and sync';
  if (first) {
    qs('[data-sync-web-first-note]').textContent = `This drive opens no account on ${first.host} yet.`
      + (first.signup === 'off' ? ' The server isn\'t taking new accounts, so link the drive to one you have there.' : first.signup === 'invite' ? ' An account can be made for it with an invite code from that server\'s admin, or it can be linked to one you have there.' : ' An account can be made for it, or it can be linked to one you have there.');
  }
}
qs('[data-sync-web]').addEventListener('click', () => {
  syncForm.reset();
  syncErr.textContent = '';
  qs('[data-sync-web-summary]').hidden = true;
  qs('[data-sync-url]').value = web?.url ?? state.data.sync?.url ?? '';
  forgetFirst();
  drawSyncWeb();
  qs('[data-sync-web-dialog]').hidden = false;
  (web ? qs('[data-sync-web-go]') : qs('[data-sync-url]')).focus();
});
syncForm.addEventListener('change', (e) => { if (e.target.name === 'first') drawSyncWeb(); });
// The dialog closed (Escape, the backdrop, Close): a link step waiting for its code is given up, its stretched password zeroed.
ui.onclose = forgetFirst;
/** The link step's sign-in waiting for its second step (a code mailed; signin.js), or null. */
let second = null;
function forgetFirst() {
  forgetSecond(second);
  second = null;
  if (!first) return;
  first.device.forget();
  first = null;
}
function forgetWeb() {
  if (!web) return;
  web.backend.logout();
  memzero(web.key);
  web = null;
}
/** The server's URL as typed: https (http on this computer only), no path. */
function serverOf(text) {
  let u;
  try { u = new URL(/^[a-z]+:\/\//i.test(text) ? text : `https://${text}`); } catch { throw new Error('Type the server\'s address, like https://vault.example.com.'); }
  if (u.protocol !== 'https:' && !(u.protocol === 'http:' && /^(127\.0\.0\.1|localhost|\[::1\])$/.test(u.hostname))) throw new Error('The server is reached over https (http only for one on this computer).');
  if (u.username || u.password) throw new Error('No name or password in the address: the drive signs in.');
  return { url: `${u.protocol}//${u.host}`, host: u.host.toLowerCase() };
}
/** The drive's answer to a fresh challenge from that server, for one action (login, join or link). */
const signed = async (b, device, host, action) => device.sign(dev.challengeText(host, await b.device.challenge(device.pub), action));

syncForm.addEventListener('submit', async (ev) => {
  ev.preventDefault();
  syncErr.textContent = '';
  qs('[data-sync-web-summary]').hidden = true;
  const mode = second ? 'second' : first ? (qs('input[name=first]:checked', syncForm)?.value === 'link' || first.signup === 'off' ? 'link' : 'make') : web ? 'again' : 'login';
  if (mode === 'second' && !/^\d{6}$/.test(syncForm.code2.value.trim())) { syncErr.textContent = 'Type the six digits from the mail.'; syncForm.code2.focus(); return; }
  if (mode === 'make' && first.signup === 'invite' && syncForm.code.value.trim() === '') { syncErr.textContent = 'Type the invite code you were given.'; syncForm.code.focus(); return; }
  if (mode === 'make' && syncForm.onlinepw.value === '') { syncErr.textContent = 'Choose a password for the account online.'; syncForm.onlinepw.focus(); return; }
  if (mode === 'make' && [...syncForm.onlinepw.value].length < MIN_PASSWORD) { syncErr.textContent = `Use at least ${MIN_PASSWORD} characters (a few words is good).`; syncForm.onlinepw.focus(); return; }
  if (mode === 'make' && syncForm.onlinepw.value !== syncForm.onlinepw2.value) { syncErr.textContent = 'The two passwords aren\'t the same.'; syncForm.onlinepw2.focus(); return; }
  if (mode === 'link' && syncForm.name.value.trim() === '') { syncErr.textContent = 'Type the account\'s name.'; syncForm.name.focus(); return; }
  if (mode === 'link' && syncForm.webpw.value === '') { syncErr.textContent = 'Type the account\'s password.'; syncForm.webpw.focus(); return; }
  ui.busy(syncForm, true, mode === 'login' || mode === 'again' ? 'Signing in with the drive…' : mode === 'make' ? 'Making the account… a strong password takes a moment.' : mode === 'second' ? 'Checking the code…' : 'Signing in… a strong password takes a moment.');
  let pw = null;
  try {
    await fmt.ready;
    if (mode === 'login') {
      const { url, host } = serverOf(syncForm.url.value.trim());
      const b = webBackend(url);
      const device = dev.deviceOf(store.key);
      let who;
      try { who = await b.device.login(device.pub, await signed(b, device, host, 'login')); } catch (e) {
        device.forget();
        throw e;
      }
      if (who.unknown) {
        let signup = 'invite';
        try { signup = (await b.me()).signup ?? 'invite'; } catch { /* a guess; the server says when a code is needed */ }
        first = { url, host, backend: b, device, signup };
        ui.busy(syncForm, false);
        drawSyncWeb();
        qs('input[name=account]', syncForm).focus();
        return;
      }
      const key = dev.openKey(who, store.key);
      device.forget();
      web = { url, host, backend: b, key, who };
    } else if (mode === 'make') {
      const { url, host, backend: b, device, signup } = first;
      // The account's vault is this drive's, under the online password (not the drive's; a stretch or two: a moment), the key sealed for the drive.
      const head = await backend.head(state.drive);
      await tick();
      const online = onlineVault(head, store.key, syncForm.onlinepw.value);
      pw = online.pw;
      const sealed = dev.sealKey(store.key, store.key);
      const who = await b.device.join({ pub: device.pub, sig: await signed(b, device, host, 'join'), name: syncForm.account.value.trim(), code: signup === 'invite' ? syncForm.code.value.trim() : '',
        head: online.head, secret: fmt.loginSecret(pw), box: sealed.box, nonce: sealed.nonce, device: state.place.name });
      device.forget();
      first = null;
      web = { url, host, backend: b, key: new Uint8Array(store.key), who };
      toast(`An account called ${who.name} is made for this drive on ${host}.`);
    } else if (mode === 'link' || mode === 'second') {
      const { url, host, backend: b, device } = first;
      let who;
      let head;
      if (mode === 'second') {
        const s = second;
        try { ({ who, head, pw } = await secondStep(b, s, syncForm.code2.value.trim())); } catch (e) {
          if (s.over) { second = null; syncForm.code2.value = ''; }
          throw e;
        }
        second = null;
      } else {
        await tick();
        const got = await signIn(b, syncForm.name.value.trim(), syncForm.webpw.value);
        if (got.second) {
          // The account has a second step: the server mailed a code, and the dialog asks for it.
          second = got.second;
          syncForm.webpw.value = '';
          ui.busy(syncForm, false);
          drawSyncWeb();
          syncForm.code2.focus();
          return;
        }
        ({ who, head, pw } = got);
      }
      const key = fmt.openVaultWith(head, pw);
      const sealed = dev.sealKey(key, store.key);
      await b.devices.add({ pub: device.pub, sig: await signed(b, device, host, 'link'), box: sealed.box, nonce: sealed.nonce, device: state.place.name });
      device.forget();
      first = null;
      web = { url, host, backend: b, key, who };
      toast(`This drive is linked to ${who.name} on ${host}: from now on it signs in there on its own.`);
    }
    syncForm.reset();
    drawSyncWeb();
    qs('[data-sync-url]').value = web.url;
    // The server's address goes in the document, so the drive remembers it (and the copy on the web does too).
    if (state.data.sync?.url !== web.url) ui.apply(await store.save({ ...store.data, sync: { url: web.url } }));
    const r = await sync(backendSide('the drive', backend, state.drive, store.key), backendSide(web.host, web.backend, 'web', web.key), (text) => ui.busy(syncForm, true, text));
    store.data = r.data;
    store.saved = r.a.saved;
    ui.apply({ data: r.data, saved: r.a.saved });
    const words = [said(r.a, 'the drive'), said(r.b, web.host)].filter(Boolean).join(' ');
    ui.busy(syncForm, false);
    qs('[data-sync-web-summary]').textContent = `Done: the drive and ${web.who.name} on ${web.host} are the same now. ${words || 'Nothing had changed on either side.'}`;
    qs('[data-sync-web-summary]').hidden = false;
    toast(words ? `Synced with ${web.host}. ${words}` : `Synced with ${web.host}: nothing had changed.`);
  } catch (e) {
    ui.busy(syncForm, false);
    drawSyncWeb();
    syncErr.textContent = e.message;
    if (e.status === 401) forgetWeb();
  } finally {
    memzero(pw);
  }
});
// endregion

ui.onlock = () => {
  drivesSeen = '';
  forgetWeb();
  forgetFirst();
  drawDrives();
  setTimeout(() => qs('[data-pw]')?.focus(), 50);
};

pollDrives();
setInterval(pollDrives, 3000);
