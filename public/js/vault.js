// xe-vault's page in the desktop app (and on php -S): the lock screen lists the drives plugged in and takes the
// vault's password; app.js is the window once it's open. The files live on the drive, through public/index.php
// (backend.js); the key lives here, in the page (store.js).

import { store } from './store.js';
import { backend } from './backend.js';
import { MIN_PASSWORD } from './format.js';
import { ui, state, qs, qsa, h } from './app.js';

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

ui.onlock = () => {
  drivesSeen = '';
  drawDrives();
  setTimeout(() => qs('[data-pw]')?.focus(), 50);
};

pollDrives();
setInterval(pollDrives, 3000);
