// node --test tests/js/*.test.mjs: the vault format in JavaScript (public/js/format.js) on its own.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as f from '../../public/js/format.js';
import { clock } from '../../public/js/clock.js';

await f.ready;
f.kdf.ops = 1;
f.kdf.mem = 8192 * 1024;
clock.now = () => new Date('2026-12-20T10:00:00Z');
const PW = 'correct horse battery';

test('a new vault: its head is as xe-agent writes it, and only the password opens it', () => {
  const { head, key } = f.newVault(PW);
  assert.equal(head.format, 'xe-vault v1');
  assert.match(head.id, /^[0-9a-f]{16}$/);
  assert.equal(head.created, '2026-12-20T10:00:00Z');
  assert.deepEqual(Object.keys(head), ['format', 'id', 'created', 'kdf', 'key']);
  assert.deepEqual({ ...head.kdf, salt: head.kdf.salt.length }, { alg: 'argon2id13', ops: 1, mem: 8388608, salt: 32 });
  assert.equal(head.key.nonce.length, 48);
  assert.equal(head.key.box.length, 2 * (32 + 16));
  assert.equal(key.length, 32);
  assert.deepEqual(f.openVault(head, PW), key);
  assert.throws(() => f.openVault(head, 'correct horse batterz'), /doesn't open the vault/);
  assert.throws(() => f.openVault(head, ''), /Type the vault's password/);
  assert.throws(() => f.newVault('short'), /at least 10 characters/);
  assert.throws(() => f.checkHead({ ...head, format: 'xe-vault v9' }), /damaged/);
  assert.throws(() => f.checkHead({ ...head, kdf: { ...head.kdf, mem: 2 ** 31 } }), /damaged/);
});

test('the stretched password opens the key without stretching again, and makes a sign-in secret that says nothing', () => {
  const { head, key, pw } = f.newVault(PW);
  assert.equal(pw.length, 32);
  assert.deepEqual(f.stretch(PW, head), pw, 'the same from the head\'s salt and costs');
  assert.deepEqual(f.openVaultWith(head, pw), key);
  assert.throws(() => f.openVaultWith(head, f.stretch('correct horse batterz', head)), /doesn't open/);
  assert.throws(() => f.stretch('', head), /Type the vault's password/);
  const secret = f.loginSecret(pw);
  assert.match(secret, /^[0-9a-f]{64}$/);
  assert.equal(f.loginSecret(f.stretch(PW, head)), secret, 'the same each time');
  assert.notEqual(f.loginSecret(f.stretch('correct horse batterz', head)), secret);
  assert.notEqual(secret, f.hex.of(pw), 'not the stretched password itself');
  assert.notEqual(secret, f.hex.of(key), 'not the key');
});

test('a server\'s kdf answer: the shape and the floor checked before the password is stretched; the head must say the same', () => {
  const good = { salt: '00'.repeat(16), ops: 3, mem: 128 * 1024 * 1024 };
  assert.deepEqual(f.checkKdf(good), good);
  assert.deepEqual(f.checkKdf({ ...good, ops: '3', mem: String(good.mem) }), good, 'numbers as strings are numbers');
  assert.deepEqual(f.KDF_FLOOR, { ops: 2, mem: 64 * 1024 * 1024 });
  assert.deepEqual(f.checkKdf({ ...good, ...f.KDF_FLOOR }), { ...good, ...f.KDF_FLOOR }, 'the floor itself passes');
  for (const bad of [{ ...good, ops: 1 }, { ...good, mem: 8192 }, { ...good, mem: 64 * 1024 * 1024 - 1 }]) assert.throws(() => f.checkKdf(bad), /stretched less than any xe-vault ever does/, JSON.stringify(bad));
  for (const bad of [null, 'x', {}, { ...good, salt: 'zz' }, { ...good, salt: '00'.repeat(15) }, { ...good, ops: 2.5 }, { ...good, mem: 'lots' }]) assert.throws(() => f.checkKdf(bad), /isn't one/, JSON.stringify(bad));
  const head = { kdf: { alg: 'argon2id13', ops: 3, mem: 128 * 1024 * 1024, salt: '00'.repeat(16) } };
  assert.ok(f.sameKdf(good, head));
  assert.ok(!f.sameKdf({ ...good, ops: 2 }, head), 'other costs');
  assert.ok(!f.sameKdf({ ...good, salt: '11'.repeat(16) }, head), 'another salt');
  assert.ok(!f.sameKdf(good, null));
  assert.ok(!f.sameKdf(good, {}));
});

test('a new password keeps the key, the id and the date', () => {
  const { head, key } = f.newVault(PW);
  clock.now = () => new Date('2026-12-21T10:00:00Z');
  const { head: h2, pw } = f.rewrap(head, key, 'a brand new password');
  clock.now = () => new Date('2026-12-20T10:00:00Z');
  assert.deepEqual(f.stretch('a brand new password', h2), pw);
  assert.equal(h2.id, head.id);
  assert.equal(h2.created, head.created);
  assert.equal(h2.changed, '2026-12-21T10:00:00Z');
  assert.notEqual(h2.kdf.salt, head.kdf.salt);
  assert.deepEqual(f.openVault(h2, 'a brand new password'), key);
  assert.throws(() => f.openVault(h2, PW), /doesn't open/);
  assert.throws(() => f.rewrap(head, key, 'short'), /at least 10/);
});

test('an item seals and opens, its facts in the clear, and is bound to its facts', () => {
  const { key } = f.newVault(PW);
  const { text, meta } = f.seal(key, 'Com.Example', 'Thing', " A\x01label\n here ", 'hello ✓');
  assert.deepEqual(meta, { app: 'com.example', name: 'thing', label: 'A label  here', saved: '2026-12-20T10:00:00Z', bytes: 9, locked: false });
  const lines = text.split('\n');
  assert.equal(lines[0], 'xe-vault item v1');
  assert.equal(lines[1], '{"app":"com.example","name":"thing","label":"A label  here","saved":"2026-12-20T10:00:00Z","bytes":9,"locked":false}');
  assert.equal(lines.length, 5);
  assert.equal(lines[4], '');
  assert.deepEqual(f.parseItem(text).meta, meta);
  const u = f.unseal(key, text);
  assert.equal(f.utf8.decode(u.data), 'hello ✓');
  assert.deepEqual(u.meta, meta);
  // Another vault's key, a changed label, a damaged line
  assert.throws(() => f.unseal(f.newVault(PW).key, text), /doesn't open with this vault/);
  assert.throws(() => f.unseal(key, text.replace('A label  here', 'B label  here')), /doesn't open with this vault/);
  assert.throws(() => f.parseItem(text.replace('xe-vault item v1', 'xe-vault item v2')), /damaged/);
  assert.throws(() => f.parseItem('xe-vault item v1\n{"app":1}\nAAAA\nAAAA\n'), /damaged/);
  assert.throws(() => f.seal(key, 'com.example', '../x', '', ''), /name is letters/);
  assert.throws(() => f.seal(key, 'bad app!', 'x', '', ''), /can't be a folder/);
  assert.throws(() => f.seal(key, 'com.example', 'big', '', new Uint8Array(f.MAX_ITEM + 1)), /20 MB at most/);
});

test('an item with a password of its own', () => {
  const { key } = f.newVault(PW);
  const lock = f.newItemLock('the item password');
  const { text, meta } = f.seal(key, 'com.example', 'locked', 'Locked', 'secret', lock);
  assert.equal(meta.locked, true);
  const raw = JSON.parse(text.split('\n')[1]);
  assert.deepEqual([raw.locked, raw.salt.length, raw.ops, raw.mem], [true, 32, 1, 8388608]);
  assert.equal(f.utf8.decode(f.unseal(key, text, { password: 'the item password' }).data), 'secret');
  assert.equal(f.utf8.decode(f.unseal(key, text, { part: lock.part }).data), 'secret');
  assert.throws(() => f.unseal(key, text), /has a password of its own/);
  assert.throws(() => f.unseal(key, text, { password: 'not the item password' }), /item password doesn't open/);
  assert.throws(() => f.newItemLock('short'), /at least 10/);
});

test('the README is xe-agent\'s', () => {
  assert.ok(f.README.startsWith('xe-vault\n========\n'));
  assert.ok(f.README.endsWith("Don't edit these files by hand.\n"));
});
