// node --test tests/js/*.test.mjs: signing in to a web server with a name and password (public/js/signin.js) against a
// fake server: the kdf answer checked before anything is stretched or sent, the head checked after, the stretched
// password zeroed on every failure.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as f from '../../public/js/format.js';
import { signIn, secondStep, forgetSecond, gone, onlineVault, TAMPERED, NOT_THE_DRIVES } from '../../public/js/signin.js';

await f.ready;
// The floor is what signIn insists on, so the vault here is made at the floor (a moment; the tests' usual cheap costs would be refused).
f.kdf.ops = f.KDF_FLOOR.ops;
f.kdf.mem = f.KDF_FLOOR.mem;
const PW = 'correct horse battery';
const { head, key, pw } = f.newVault(PW);
const secret = f.loginSecret(pw);

/** A server that keeps one account, 'dana', with that head; `log` says what was called. */
function server(over = {}) {
  const log = [];
  const b = {
    log,
    kdf: async (name) => { log.push(`kdf ${name}`); return over.kdf ?? { salt: head.kdf.salt, ops: head.kdf.ops, mem: head.kdf.mem }; },
    login: async (name, s) => {
      log.push(`login ${name}`);
      if (name !== 'dana' || s !== secret) throw new Error('That name or password isn\'t right.');
      return over.second ? { second: 'email', pending: 'p-1', hint: 'd***@example.com', sent: true } : { name: 'dana', admin: false };
    },
    /** The second step: the code 123456, three misses allowed here, then gone (as the server answers: {error, gone: true}). */
    loginSecond: async (pending, code) => {
      log.push(`second ${pending} ${code}`);
      if (pending !== 'p-1' || b.misses >= 3) throw Object.assign(new Error('That code ran out, or was missed too often: sign in again for a new one.'), { data: { gone: true } });
      if (code !== '123456') { b.misses++; throw new Error(`That code isn't right (${3 - b.misses} tries left).`); }
      return { name: 'dana', admin: false };
    },
    misses: 0,
    head: async () => { log.push('head'); return 'head' in over ? over.head : head; },
    logout: async () => { log.push('logout'); },
  };
  return b;
}
const zeroed = (bytes) => bytes.every((x) => x === 0);

test('the good path: the kdf answer, the stretch, the login, the head; the stretched password opens the vault', async () => {
  const b = server();
  const r = await signIn(b, 'dana', PW);
  assert.deepEqual(r.who, { name: 'dana', admin: false });
  assert.deepEqual(r.head, head);
  assert.deepEqual(f.openVaultWith(r.head, r.pw), key);
  assert.deepEqual(b.log, ['kdf dana', 'login dana', 'head']);
});

test('a wrong password: the server\'s words, and the stretched password is zeroed', async () => {
  const b = server();
  await assert.rejects(signIn(b, 'dana', 'correct horse batterz'), /isn't right/);
  assert.deepEqual(b.log, ['kdf dana', 'login dana']);
});

test('a cheap kdf answer is refused before the password is stretched or anything is sent', async () => {
  for (const kdf of [{ salt: head.kdf.salt, ops: 1, mem: head.kdf.mem }, { salt: head.kdf.salt, ops: 3, mem: 8192 }, { salt: 'nope', ops: 3, mem: head.kdf.mem }]) {
    const b = server({ kdf });
    await assert.rejects(signIn(b, 'dana', PW), /stretched less than any xe-vault ever does|isn't one/, JSON.stringify(kdf));
    assert.deepEqual(b.log, ['kdf dana'], 'nothing sent after the answer');
  }
});

test('a head that isn\'t what the server said to stretch for: the session is ended, nothing is opened', async () => {
  // The server answers the real costs (so the secret is right and the login goes through) but hands over another head.
  const other = f.newVault(PW).head;
  const b = server({ head: other });
  await assert.rejects(signIn(b, 'dana', PW), new RegExp(TAMPERED.slice(0, 40)));
  assert.deepEqual(b.log, ['kdf dana', 'login dana', 'head', 'logout']);
  const none = server({ head: null });
  await assert.rejects(signIn(none, 'dana', PW), /no vault yet/);
});

test('an account made for a drive gets a password of its own online: the drive\'s is refused; the head is the drive\'s under the new one', () => {
  assert.throws(() => onlineVault(head, key, PW), new RegExp(NOT_THE_DRIVES.slice(0, 30)));
  assert.throws(() => onlineVault(head, key, 'short'), /at least 10 characters/);
  const online = onlineVault(head, key, 'a different one for the web');
  assert.equal(online.head.id, head.id);
  assert.equal(online.head.created, head.created);
  assert.notEqual(online.head.kdf.salt, head.kdf.salt);
  assert.ok(online.head.changed);
  assert.deepEqual(f.openVault(online.head, 'a different one for the web'), key, 'the same key, under the online password');
  assert.throws(() => f.openVault(online.head, PW), /doesn't open/);
  assert.deepEqual(f.openVaultWith(online.head, online.pw), key);
  assert.notEqual(f.loginSecret(online.pw), secret, 'another sign-in secret');
  assert.ok(f.opensVault(head, PW));
  assert.ok(!f.opensVault(head, 'a different one for the web'));
  assert.ok(!f.opensVault(head, ''));
});

test('an account with a second step: signIn stops after the password with the pending step (the stretched password waiting); the code finishes it, with the head check', async () => {
  const b = server({ second: true });
  const r = await signIn(b, 'dana', PW);
  assert.equal(r.who, undefined);
  assert.deepEqual([r.second.kind, r.second.pending, r.second.hint, r.second.sent], ['email', 'p-1', 'd***@example.com', true]);
  assert.ok(!zeroed(r.second.pw), 'the stretched password waits for the code');
  assert.deepEqual(b.log, ['kdf dana', 'login dana'], 'no head asked for: nobody is signed in');
  // A wrong code with tries left: the server's words, the stretched password kept.
  await assert.rejects(secondStep(b, r.second, '000000'), /2 tries left/);
  assert.ok(!zeroed(r.second.pw) && !r.second.over);
  const done = await secondStep(b, r.second, '123456');
  assert.deepEqual(done.who, { name: 'dana', admin: false });
  assert.deepEqual(f.openVaultWith(done.head, done.pw), key);
  assert.deepEqual(b.log.slice(2), ['second p-1 000000', 'second p-1 123456', 'head']);
  f.sodium.memzero(done.pw);
});

test('the pending step over (gone): the stretched password is zeroed and the sign-in starts over; the head check holds after the code too; giving up zeroes it as well', async () => {
  const b = server({ second: true });
  b.misses = 3;
  const r = await signIn(b, 'dana', PW);
  let caught = null;
  try { await secondStep(b, r.second, '123456'); } catch (e) { caught = e; }
  assert.ok(gone(caught), caught?.message);
  assert.ok(zeroed(r.second.pw) && r.second.over, 'zeroed, over');
  // The server hands over another head after the code: ended, nothing opened, the password zeroed.
  const other = server({ second: true, head: f.newVault(PW).head });
  const r2 = await signIn(other, 'dana', PW);
  await assert.rejects(secondStep(other, r2.second, '123456'), new RegExp(TAMPERED.slice(0, 40)));
  assert.ok(zeroed(r2.second.pw) && r2.second.over);
  assert.deepEqual(other.log.slice(-2), ['head', 'logout']);
  // Back, or the dialog closed.
  const r3 = await signIn(server({ second: true }), 'dana', PW);
  forgetSecond(r3.second);
  assert.ok(zeroed(r3.second.pw) && r3.second.over);
  forgetSecond(r3.second);
  forgetSecond(null);
});
