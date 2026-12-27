// The Server panel: the admin's, on the web only (🛠 Server in the sidebar, shown to the admin alone). Who may make an
// account, invite codes, the accounts: the same things web/bin/xevault does on the server. The admin is an account like
// any other (made at setup, named by `xevault admin`, or the first account made when the config says so), and the
// server answers these calls for it alone. Nothing here can open a vault: the server can't.

import { backend } from './backend-web.js';
import { h, qs, qsa, toast, when, plural } from './app.js';

const dialog = qs('[data-server-dialog]');
const err = qs('[data-server-error]');
const mb = (bytes) => `${(bytes / 1048576).toFixed(bytes < 1048576 && bytes > 0 ? 2 : 1)} MB`;
/** The last invite made, shown until the dialog closes. */
let code = '';

/** Wires the button and the dialog once; the dialog's facts come from the server each time it opens. */
export function wireServer() {
  qs('[data-server]').addEventListener('click', open);
  qsa('[data-server-rule] input').forEach((r) => r.addEventListener('change', async () => {
    err.textContent = '';
    try {
      const d = await backend.admin.signup(r.value);
      toast({ open: 'Anyone who finds the page can make an account now.', invite: 'An account takes an invite code now.', off: 'Nobody can make an account now; sign-ins go on.' }[d.signup]);
    } catch (e) { err.textContent = e.message; }
  }));
  qs('[data-server-invite]').addEventListener('click', async () => {
    err.textContent = '';
    try {
      const d = await backend.admin.invite(7);
      code = d.code;
      qs('[data-server-code-text]').textContent = code;
      qs('[data-server-code]').hidden = false;
      await refresh();
    } catch (e) { err.textContent = e.message; }
  });
  qs('[data-server-copy-code]').addEventListener('click', () => copy(code, 'The code is copied.'));
  qs('[data-server-copy-link]').addEventListener('click', () => copy(`${location.origin}/join/${code}`, 'The link is copied: it fills the code in.'));
}

async function copy(text, said) {
  try { await navigator.clipboard.writeText(text); toast(said); } catch { toast('The browser wouldn\'t copy it: select it and copy by hand.', true); }
}

async function open() {
  err.textContent = '';
  code = '';
  qs('[data-server-code]').hidden = true;
  qs('[data-server-accounts]').replaceChildren(h('p', { class: 'small muted' }, 'Asking the server…'));
  dialog.hidden = false;
  await refresh();
}

async function refresh() {
  try { draw(await backend.admin.state()); } catch (e) { err.textContent = e.message; }
}

function draw(s) {
  qsa('[data-server-rule] input').forEach((r) => { r.checked = r.value === s.signup; });
  qs('[data-server-lead]').textContent = `You're this server's admin (${s.admin}). It has ${plural(s.accounts.length, 'account', 'accounts')} of at most ${s.maxAccounts}; each vault may hold ${mb(s.quota)}.`;
  qs('[data-server-invites]').textContent = s.invites ? `${plural(s.invites, 'invite', 'invites')} waiting to be used.` : 'No invite is waiting to be used.';
  qs('[data-server-accounts]').replaceChildren(...s.accounts.map(row));
}

/** An account's row: its name, what the server can see of it, and Remove (not for the admin's own). */
function row(a) {
  const facts = `made ${a.created.slice(0, 10)} · ${a.seen ? `signed in ${when(a.seen)}` : 'never signed in'} · ${mb(a.bytes)} in ${plural(a.items, 'item', 'items')}${a.drives ? ` · ${plural(a.drives, 'drive opens it', 'drives open it')}` : ''}`;
  const el = h('div', { class: 'server-account' });
  const plain = () => el.replaceChildren(
    h('span', { class: 'grow' }, h('b', {}, a.name), a.admin ? h('span', { class: 'badge' }, 'admin') : null, h('span', { class: 'what' }, facts)),
    a.admin ? h('span', { class: 'small muted' }, 'you') : h('button', { type: 'button', class: 'small danger', onclick: asking }, 'Remove…'));
  const asking = () => {
    const field = h('input', { type: 'text', placeholder: `type ${a.name}`, autocomplete: 'off', spellcheck: 'false', 'aria-label': `Type ${a.name} to remove the account` });
    const go = h('button', { type: 'button', class: 'small danger', disabled: true, onclick: async () => {
      err.textContent = '';
      qsa('button, input', el).forEach((x) => { x.disabled = true; });
      try {
        await backend.admin.remove(a.name);
        toast(`${a.name}'s account and vault are gone.`);
        await refresh();
      } catch (e) { err.textContent = e.message; plain(); }
    } }, 'Remove for good');
    field.addEventListener('input', () => { go.disabled = field.value.trim().toLowerCase() !== a.name; });
    el.replaceChildren(
      h('span', { class: 'grow' }, h('b', {}, a.name), h('span', { class: 'what bad-text' }, `Removing the account deletes its vault: every password and file in it, for good. The server can't read them, so it can't give them back. Type the name to go on.`)),
      field, go, h('button', { type: 'button', class: 'small', onclick: plain }, 'Keep it'));
    field.focus();
  };
  plain();
  return el;
}
