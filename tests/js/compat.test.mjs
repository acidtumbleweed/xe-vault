// PHP (xe-agent's Vault, the copy in lib/Vault.php) and the JavaScript core open each other's vaults and items.
// Skipped, with a note, when php isn't there (the release workflow doesn't run tests; a developer's computer has it).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import { mkdtempSync, mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import * as f from '../../public/js/format.js';
import { clock } from '../../public/js/clock.js';

await f.ready;
f.kdf.ops = 1;
f.kdf.mem = 8192 * 1024;
clock.now = () => new Date('2026-12-20T10:00:00Z');
const APP = 'com.acidtumbleweed.xevault';
const ORACLE = new URL('./oracle.php', import.meta.url).pathname;
const havePhp = spawnSync('php', ['-r', 'exit(extension_loaded("sodium") ? 0 : 1);']).status === 0;
const php = (...args) => JSON.parse(execFileSync('php', [ORACLE, ...args], { encoding: 'utf8' }));
const tmp = mkdtempSync(join(tmpdir(), 'xe-vault-js-'));
process.on('exit', () => rmSync(tmp, { recursive: true, force: true }));

test('JavaScript opens a vault and items PHP made', { skip: !havePhp && 'php with sodium is needed' }, () => {
  const drive = join(tmp, 'php-made');
  mkdirSync(drive);
  const { key: hexKey } = php('make', drive, 'the vault password', 'the item password');
  const head = JSON.parse(readText(`${drive}/xe-vault/vault.json`));
  const key = f.openVault(head, 'the vault password');
  assert.equal(f.hex.of(key), hexKey);
  assert.throws(() => f.openVault(head, 'the vault passwore'), /doesn't open the vault/);
  const plain = f.unseal(key, readText(`${drive}/xe-vault/${APP}/plain.xev`));
  assert.deepEqual(plain.meta, { app: APP, name: 'plain', label: 'Plain ✓', saved: '2026-12-20T10:00:00Z', bytes: 1009, locked: false });
  assert.equal(f.utf8.decode(plain.data), `from php\n${'x'.repeat(1000)}`);
  const lockedText = readText(`${drive}/xe-vault/${APP}/locked.xev`);
  assert.throws(() => f.unseal(key, lockedText), /password of its own/);
  assert.throws(() => f.unseal(key, lockedText, { password: 'not it, not it' }), /item password doesn't open/);
  assert.equal(f.utf8.decode(f.unseal(key, lockedText, { password: 'the item password' }).data), 'secret from php');
  const empty = f.unseal(key, readText(`${drive}/xe-vault/${APP}/empty.xev`));
  assert.deepEqual([empty.meta.label, empty.meta.bytes, empty.data.length], ['', 0, 0]);
  assert.equal(readText(`${drive}/xe-vault/README.txt`), f.README);
});

test('PHP opens a vault and items JavaScript made, before and after a password change', { skip: !havePhp && 'php with sodium is needed' }, () => {
  const drive = join(tmp, 'js-made');
  mkdirSync(`${drive}/xe-vault/${APP}`, { recursive: true });
  const { head, key } = f.newVault('made in the page');
  writeFileSync(`${drive}/xe-vault/vault.json`, `${JSON.stringify(head, null, 4)}\n`);
  writeFileSync(`${drive}/xe-vault/${APP}/plain.xev`, f.seal(key, APP, 'plain', 'From JS', 'hello from js ✓').text);
  const lock = f.newItemLock('the item password');
  writeFileSync(`${drive}/xe-vault/${APP}/locked.xev`, f.seal(key, APP, 'locked', 'Locked', new Uint8Array([0, 1, 2, 255]), lock).text);
  let r = php('open', drive, 'made in the page', 'plain');
  assert.deepEqual(r.meta, { app: APP, name: 'plain', label: 'From JS', saved: '2026-12-20T10:00:00Z', bytes: 17, locked: false });
  assert.equal(Buffer.from(r.data, 'base64').toString(), 'hello from js ✓');
  r = php('open', drive, 'made in the page', 'locked', 'the item password');
  assert.deepEqual([...Buffer.from(r.data, 'base64')], [0, 1, 2, 255]);
  assert.equal(r.meta.locked, true);
  assert.throws(() => php('open', drive, 'made in the page', 'locked', 'wrong item password'), /item password doesn't open/);
  assert.throws(() => php('open', drive, 'made in the pagf', 'plain'), /doesn't open the vault/);
  // The password changed in JavaScript: PHP opens the same items with the new one
  writeFileSync(`${drive}/xe-vault/vault.json`, `${JSON.stringify(f.rewrap(head, key, 'changed in the page').head, null, 4)}\n`);
  r = php('open', drive, 'changed in the page', 'plain');
  assert.equal(Buffer.from(r.data, 'base64').toString(), 'hello from js ✓');
  assert.throws(() => php('open', drive, 'made in the page', 'plain'), /doesn't open the vault/);
});

function readText(file) {
  return readFileSync(file, 'utf8');
}
