// A drive as a way into a web account. The drive's identity for a server is a signing key pair made from its vault
// key, so the same drive (or a copy of it) is the same device everywhere, nothing is added to the drive, and nothing
// of it is stored on this computer or the phone: whoever can unlock the drive can sign in with it, nobody else. The
// server keeps the public key, and the account's vault key sealed under the drive's key, which it can't open. Signing
// in is a one-time challenge the server sends and the page signs, bound to the server's host, so nothing reusable
// ever crosses the wire (web/src/Devices.php checks it with sodium_crypto_sign_verify_detached).

import { sodium, hex, utf8 } from './format.js';

/** The device identity of a vault key: {pub (hex), sign(text) → hex, forget()}. Call forget() when done: it zeroes the secret key. */
export function deviceOf(key) {
  const seed = sodium.crypto_generichash(sodium.crypto_sign_SEEDBYTES, utf8.encode('xe-vault device v1'), key);
  const kp = sodium.crypto_sign_seed_keypair(seed);
  sodium.memzero(seed);
  let gone = false;
  return {
    pub: hex.of(kp.publicKey),
    sign: (text) => {
      if (gone) throw new Error('The drive\'s key is forgotten: unlock the drive again.');
      return hex.of(sodium.crypto_sign_detached(utf8.encode(text), kp.privateKey));
    },
    forget: () => { sodium.memzero(kp.privateKey); gone = true; },
  };
}

/** What a device signs to prove it's at the keyboard: the server's one-time challenge, under its host, for one action (login, join or link): a signature answers one question on one server once. */
export const challengeText = (host, challenge, action = 'login') => `xe-vault device v2\n${action}\n${host}\n${challenge}`;

/** The account's vault key sealed so that only this drive's key opens it: {nonce, box} (hex), for the server to keep. */
export function sealKey(accountKey, driveKey) {
  const k = boxKey(driveKey);
  const nonce = sodium.randombytes_buf(sodium.crypto_secretbox_NONCEBYTES);
  const box = sodium.crypto_secretbox_easy(accountKey, nonce, k);
  sodium.memzero(k);
  return { nonce: hex.of(nonce), box: hex.of(box) };
}

/** The account's vault key back out of what the server kept, with the drive's key; throws when it isn't this drive's. */
export function openKey({ nonce, box }, driveKey) {
  const k = boxKey(driveKey);
  let key = null;
  try { key = sodium.crypto_secretbox_open_easy(hex.to(box), hex.to(nonce), k); } catch { /* not this drive */ }
  sodium.memzero(k);
  if (!key || key.length !== sodium.crypto_secretbox_KEYBYTES) throw new Error('What the server kept for this drive doesn\'t open with it: link the drive again.');
  return key;
}

/** The generic name an account made for a drive gets, when the person chooses none. */
export const driveName = (pub) => `drive-${pub.slice(0, 10)}`;

/** A key for the box, apart from the key the items use. */
function boxKey(driveKey) {
  return sodium.crypto_generichash(sodium.crypto_secretbox_KEYBYTES, utf8.encode('xe-vault device box v1'), driveKey);
}
