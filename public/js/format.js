// The drive vault's format, as xe-agent defined it (its src/Vault.php; lib/Vault.php here is a copy and the tests
// check the two agree byte for byte), in libsodium.js so that the page does every bit of the crypto itself and the
// server, PHP on this computer or a web host, only moves files:
//
//   xe-vault/vault.json    {format, id, created, kdf: {alg argon2id13, ops, mem, salt}, key: {nonce, box}, changed?}:
//                          the vault's random key, locked with the password (Argon2id, then XSalsa20-Poly1305)
//   xe-vault/<app>/<name>.xev   "xe-vault item v1" \n {app, name, label, saved, bytes, locked[, salt, ops, mem]} \n
//                          base64 nonce \n base64 box \n: XChaCha20-Poly1305 with the vault key (or with a key made
//                          from it and an item password), the header and the clear-facts line bound in as AD
//
// Keys are Uint8Arrays and are zeroed when a caller is done with them (sodium.memzero). Nothing here touches a file.

import sodium from '../vendor/sodium.js';
import { clock } from './clock.js';

export const FORMAT = 'xe-vault v1';
export const ITEM_HEADER = 'xe-vault item v1';
export const MIN_PASSWORD = 10;
export const MAX_ITEM = 20 * 1024 * 1024;
/** Argon2id cost for new vaults and item passwords (kept in the files, so it can change later): libsodium's MODERATE ops, 128 MB. */
export const kdf = { ops: 3, mem: 128 * 1024 * 1024 };
export const ready = sodium.ready;
export { sodium };

export const utf8 = {
  encode: (s) => new TextEncoder().encode(s),
  decode: (b) => new TextDecoder().decode(b),
};
export const hex = { of: (b) => sodium.to_hex(b), to: (s) => sodium.from_hex(s) };
const b64 = { of: (b) => sodium.to_base64(b, sodium.base64_variants.ORIGINAL), to: (s) => sodium.from_base64(s, sodium.base64_variants.ORIGINAL) };
const isHex = (v, bytes = null) => typeof v === 'string' && /^[0-9a-f]+$/.test(v) && v.length % 2 === 0 && (bytes === null || v.length === 2 * bytes);
const codepoints = (s) => [...s].length;

export const README = `xe-vault
========

This folder is an encrypted vault that xe apps (phpxe-desktop apps such as xe-tube and xe-deploy) keep
things in through xe-agent. Plug the drive into a computer with xe-agent and an app can save to it or load
from it; you type the vault's password in xe-agent's own window each time.

vault.json      the vault's key, locked with your password (Argon2id + XSalsa20-Poly1305, libsodium)
<app>/*.xev     each app's items (XChaCha20-Poly1305); some also have a password of their own

Names, dates and sizes can be read without the password; what's inside can't. Without the password nothing
can open it, so keep the password somewhere safe. Don't edit these files by hand.
`;

// region checks

export function checkPassword(p) {
  if (codepoints(p) < MIN_PASSWORD) throw new Error(`Use a password of at least ${MIN_PASSWORD} characters (a few words is good). Nothing can open the vault without it, so keep it somewhere safe too.`);
}
export function checkApp(app) {
  app = String(app).trim().toLowerCase();
  if (!/^[a-z0-9][a-z0-9._-]{0,99}$/.test(app)) throw new Error('That app name can\'t be a folder.');
  return app;
}
/** An item's name: letters, digits, . _ - (64 at most), lower case. */
export function checkName(name) {
  name = String(name).trim().toLowerCase();
  if (!/^[a-z0-9][a-z0-9._-]{0,63}$/.test(name) || name.includes('..')) throw new Error('An item\'s name is letters, digits, dots, dashes and underscores (64 at most), starting with a letter or digit.');
  return name;
}
/** vault.json as an object, checked the way xe-agent checks it; throws when it isn't a vault's. */
export function checkHead(h) {
  if (!h || typeof h !== 'object' || h.format !== FORMAT || h.kdf?.alg !== 'argon2id13' || !isHex(h.kdf.salt, sodium.crypto_pwhash_SALTBYTES)
    || !isHex(h.key?.nonce, sodium.crypto_secretbox_NONCEBYTES) || !isHex(h.key?.box) || !(Number(h.kdf.mem) <= 1024 * 1024 * 1024) || !(Number(h.kdf.ops) >= 1))
    throw new Error('The vault on that drive is damaged (xe-vault/vault.json).');
  return h;
}

// endregion

// region the vault's key

/**
 * The password stretched with Argon2id: the 32 bytes that lock the vault key (the one slow step; a moment). With a
 * head, its salt and costs are used (then openVaultWith() opens the key without stretching again). The caller zeroes it.
 */
export function stretch(password, salt, ops = kdf.ops, mem = kdf.mem) {
  if (salt && !(salt instanceof Uint8Array)) { const h = checkHead(salt); return stretch(password, hex.to(h.kdf.salt), Number(h.kdf.ops), Number(h.kdf.mem)); }
  if (password === '') throw new Error('Type the vault\'s password.');
  return sodium.crypto_pwhash(sodium.crypto_secretbox_KEYBYTES, utf8.encode(password), salt, ops, mem, sodium.crypto_pwhash_ALG_ARGON2ID13);
}
/** A key locked with a fresh salt and the password: {kdf, key (the box), pw (the stretched password, for loginSecret)}. */
function wrap(key, password) {
  const salt = sodium.randombytes_buf(sodium.crypto_pwhash_SALTBYTES);
  const nonce = sodium.randombytes_buf(sodium.crypto_secretbox_NONCEBYTES);
  const pw = stretch(password, salt);
  const box = sodium.crypto_secretbox_easy(key, nonce, pw);
  return { kdf: { alg: 'argon2id13', ops: kdf.ops, mem: kdf.mem, salt: hex.of(salt) }, key: { nonce: hex.of(nonce), box: hex.of(box) }, pw };
}

/**
 * A new vault: {head (to write as vault.json, with README beside it), key, pw}. Argon2id takes a moment. `pw` is the
 * stretched password (for loginSecret() on the web); zero it, or ignore it.
 */
export function newVault(password) {
  checkPassword(password);
  const key = sodium.randombytes_buf(sodium.crypto_secretbox_KEYBYTES);
  const { pw, ...wrapped } = wrap(key, password);
  const head = { format: FORMAT, id: hex.of(sodium.randombytes_buf(8)), created: clock.stamp(), ...wrapped };
  return { head, key, pw };
}

/** The vault key from its head and the password, or an Error when the password doesn't open it. */
export function openVault(head, password) {
  const pw = stretch(password, head);
  try { return openVaultWith(head, pw); } finally { sodium.memzero(pw); }
}

/** Whether a password opens a vault's head (a stretch, a moment); the key is dropped. For telling two passwords apart without keeping either. */
export function opensVault(head, password) {
  let key = null;
  try { key = openVault(head, password); return true; } catch { return false; } finally { if (key) sodium.memzero(key); }
}

/** The vault key from its head and the stretched password (stretch(password, head)). */
export function openVaultWith(head, pw) {
  const h = checkHead(head);
  let key = null;
  try { key = sodium.crypto_secretbox_open_easy(hex.to(h.key.box), hex.to(h.key.nonce), pw); } catch { /* not the password */ }
  if (!key || key.length !== sodium.crypto_secretbox_KEYBYTES) throw new Error('That password doesn\'t open the vault.');
  return key;
}

/**
 * The same key locked with a new password: {head (id and created kept, `changed` set), pw (the new stretched
 * password)}. The items stay as they are.
 */
export function rewrap(head, key, newPassword) {
  checkPassword(newPassword);
  const { pw, ...wrapped } = wrap(key, newPassword);
  return { head: { ...checkHead(head), ...wrapped, changed: clock.stamp() }, pw };
}

/**
 * What a web server gets to check who's signing in: a secret made from the stretched password, one way, so it says
 * nothing about the password or the key that opens the vault (the server never sees those). The server keeps a hash
 * of it. Hex.
 */
export function loginSecret(pw) {
  return hex.of(sodium.crypto_generichash(32, utf8.encode('xe-vault web sign-in v1'), pw));
}

/**
 * The least a password may be stretched with before a sign-in secret is made from it: libsodium's INTERACTIVE costs.
 * Every vault these apps make uses more (kdf above: MODERATE ops, 128 MB), so a server that answers less is asking for
 * a secret that's cheap to guess the password from offline, and with the password it opens the vault it keeps.
 */
export const KDF_FLOOR = { ops: 2, mem: 64 * 1024 * 1024 };

/**
 * A server's answer to "what do I stretch this name's password with?" ({salt, ops, mem}, backend-web.js kdf), checked
 * before the password is stretched: the shape, and the floor. Throws for anything else. {salt (hex), ops, mem}.
 */
export function checkKdf(k) {
  const ops = Number(k?.ops);
  const mem = Number(k?.mem);
  if (!k || typeof k !== 'object' || !isHex(k.salt, sodium.crypto_pwhash_SALTBYTES) || !Number.isInteger(ops) || !Number.isInteger(mem)) throw new Error('The server\'s answer to what to stretch the password with isn\'t one.');
  if (ops < KDF_FLOOR.ops || mem < KDF_FLOOR.mem) throw new Error('The server asked for the password to be stretched less than any xe-vault ever does, which only a tampered server (or connection) would: not signing in. Change your password from a device you trust.');
  return { salt: k.salt, ops, mem };
}

/** Whether a kdf answer and a vault's head say the same (salt, ops, mem): after a sign-in, the head the server hands over must be the one it said to stretch for. */
export const sameKdf = (k, head) => !!head?.kdf && k.salt === head.kdf.salt && Number(k.ops) === Number(head.kdf.ops) && Number(k.mem) === Number(head.kdf.mem);

// endregion

// region items

/** The extra key part an item password makes (with the item's own salt and costs). */
export function itemPart(password, salt, ops, mem) {
  if (mem > 1024 * 1024 * 1024 || ops < 1) throw new Error('The item is damaged.');
  return sodium.crypto_pwhash(32, utf8.encode(password), salt, ops, mem, sodium.crypto_pwhash_ALG_ARGON2ID13);
}
/** A new salt and costs for an item password: {salt, ops, mem, part}. */
export function newItemLock(password) {
  checkPassword(password);
  const salt = sodium.randombytes_buf(sodium.crypto_pwhash_SALTBYTES);
  return { salt, ops: kdf.ops, mem: kdf.mem, part: itemPart(password, salt, kdf.ops, kdf.mem) };
}
function itemKey(vaultKey, part) {
  if (!part) return vaultKey;
  const both = new Uint8Array(vaultKey.length + part.length);
  both.set(vaultKey); both.set(part, vaultKey.length);
  const k = sodium.crypto_generichash(32, both);
  sodium.memzero(both);
  return k;
}
const cleanLabel = (label) => [...String(label).replace(/[\x00-\x1f]+/g, ' ').trim()].slice(0, 120).join('');

/**
 * An item's text, ready to be written as <app>/<name>.xev. data: a Uint8Array or a string (UTF-8). lock: null (the
 * vault's password is enough) or newItemLock()'s {salt, ops, mem, part}. Returns {text, meta}.
 */
export function seal(key, app, name, label, data, lock = null) {
  const bytes = typeof data === 'string' ? utf8.encode(data) : data;
  if (bytes.length > MAX_ITEM) throw new Error(`An item can hold ${MAX_ITEM >> 20} MB at most.`);
  const meta = { app: checkApp(app), name: checkName(name), label: cleanLabel(label), saved: clock.stamp(), bytes: bytes.length, locked: lock !== null };
  if (lock !== null) Object.assign(meta, { salt: hex.of(lock.salt), ops: Number(lock.ops), mem: Number(lock.mem) });
  const line = JSON.stringify(meta);
  const nonce = sodium.randombytes_buf(sodium.crypto_aead_xchacha20poly1305_ietf_NPUBBYTES);
  const k = itemKey(key, lock?.part ?? null);
  const box = sodium.crypto_aead_xchacha20poly1305_ietf_encrypt(bytes, utf8.encode(`${ITEM_HEADER}\n${line}`), null, nonce, k);
  if (k !== key) sodium.memzero(k);
  return { text: `${ITEM_HEADER}\n${line}\n${b64.of(nonce)}\n${b64.of(box)}\n`, meta: view(meta) };
}

/** An item's clear facts and parts, without the key: {meta, raw, line, nonce, box}; throws when it isn't an item. */
export function parseItem(text) {
  const lines = String(text).split('\n');
  let meta = null, nonce = null, box = null;
  try { meta = JSON.parse(lines[1] ?? ''); nonce = b64.to(lines[2] ?? ''); box = b64.to(lines[3] ?? ''); } catch { /* damaged */ }
  if (lines[0] !== ITEM_HEADER || !meta || typeof meta !== 'object' || typeof meta.app !== 'string' || typeof meta.name !== 'string'
    || !nonce || nonce.length !== sodium.crypto_aead_xchacha20poly1305_ietf_NPUBBYTES || !box)
    throw new Error('The item is damaged.');
  return { meta: view(meta), raw: meta, line: lines[1], nonce, box };
}
function view(m) {
  return { app: String(m.app), name: String(m.name), label: String(m.label ?? ''), saved: String(m.saved ?? ''), bytes: Number(m.bytes ?? 0) || 0, locked: !!m.locked };
}

/** An item's contents: {meta, data (Uint8Array)}. password (or part) is needed, and checked, only for a locked item. */
export function unseal(key, text, { password = null, part = null } = {}) {
  const r = parseItem(text);
  const m = r.raw;
  if (m.locked && part === null) {
    if (password === null || password === '') throw new Error('That item has a password of its own.');
    if (!isHex(m.salt, sodium.crypto_pwhash_SALTBYTES)) throw new Error('The item is damaged.');
    part = itemPart(password, hex.to(m.salt), Number(m.ops ?? 0), Number(m.mem ?? 0));
  }
  const k = itemKey(key, m.locked ? part : null);
  let data = null;
  try { data = sodium.crypto_aead_xchacha20poly1305_ietf_decrypt(null, r.box, utf8.encode(`${ITEM_HEADER}\n${r.line}`), r.nonce, k); } catch { /* not this key */ }
  if (k !== key) sodium.memzero(k);
  if (!data) throw new Error(m.locked ? 'That item password doesn\'t open it.' : 'That item doesn\'t open with this vault (it\'s damaged, or from another vault).');
  return { meta: r.meta, data };
}

// endregion
