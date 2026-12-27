// node --test tests/js/*.test.mjs: a drive's identity for a web server (public/js/device.js): the same key, the same
// device; a signature the server (PHP) verifies; the account key sealed for the drive alone.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import * as f from '../../public/js/format.js';
import * as dev from '../../public/js/device.js';

await f.ready;
const havePhp = spawnSync('php', ['-r', 'exit(extension_loaded("sodium") ? 0 : 1);']).status === 0;

test('a drive\'s identity: from its key, the same every time; a signature over the host and challenge; the account key sealed for it', () => {
  const key = f.sodium.randombytes_buf(32);
  const a = dev.deviceOf(key);
  const b = dev.deviceOf(new Uint8Array(key));
  assert.equal(a.pub, b.pub, 'the same key gives the same device');
  assert.match(a.pub, /^[0-9a-f]{64}$/);
  assert.notEqual(dev.deviceOf(f.sodium.randombytes_buf(32)).pub, a.pub);
  const text = dev.challengeText('vault.example.com', 'abc123');
  assert.equal(text, 'xe-vault device v2\nlogin\nvault.example.com\nabc123');
  assert.equal(dev.challengeText('vault.example.com', 'abc123', 'join'), 'xe-vault device v2\njoin\nvault.example.com\nabc123');
  const sig = a.sign(text);
  assert.ok(f.sodium.crypto_sign_verify_detached(f.hex.to(sig), f.utf8.encode(text), f.hex.to(a.pub)));
  assert.ok(!f.sodium.crypto_sign_verify_detached(f.hex.to(sig), f.utf8.encode(dev.challengeText('other.example.com', 'abc123')), f.hex.to(a.pub)), 'bound to the host');
  assert.ok(!f.sodium.crypto_sign_verify_detached(f.hex.to(sig), f.utf8.encode(dev.challengeText('vault.example.com', 'abc124')), f.hex.to(a.pub)), 'and to the challenge');
  assert.ok(!f.sodium.crypto_sign_verify_detached(f.hex.to(sig), f.utf8.encode(dev.challengeText('vault.example.com', 'abc123', 'link')), f.hex.to(a.pub)), 'and to the action');
  const account = f.sodium.randombytes_buf(32);
  const sealed = dev.sealKey(account, key);
  assert.match(sealed.nonce, /^[0-9a-f]{48}$/);
  assert.match(sealed.box, /^[0-9a-f]{96}$/);
  assert.deepEqual(dev.openKey(sealed, key), account);
  assert.notDeepEqual(dev.sealKey(account, key).box, sealed.box, 'a fresh nonce each time');
  assert.throws(() => dev.openKey(sealed, f.sodium.randombytes_buf(32)), /link the drive again/);
  assert.throws(() => dev.openKey({ nonce: sealed.nonce, box: sealed.box.replace(/^../, '00') }, key), /link the drive again/);
  assert.equal(dev.driveName(a.pub), `drive-${a.pub.slice(0, 10)}`);
  a.forget();
  assert.throws(() => a.sign(text), undefined, 'forgotten: no more signing');
});

test('PHP verifies what the page signed', { skip: !havePhp && 'php with sodium is needed' }, () => {
  const d = dev.deviceOf(f.sodium.randombytes_buf(32));
  const text = dev.challengeText('127.0.0.1:8200', 'ff00');
  const sig = d.sign(text);
  const php = (t) => spawnSync('php', ['-r', 'exit(sodium_crypto_sign_verify_detached(hex2bin($argv[1]), $argv[3], hex2bin($argv[2])) ? 0 : 1);', '--', sig, d.pub, t]).status;
  assert.equal(php(text), 0, 'the signature verifies in PHP');
  assert.equal(php(text + ' '), 1, 'and not over other words');
});
