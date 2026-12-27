// Signing in to an xe-vault web server with a name and password, from any page (the web's sign-in card and the link
// step of its ☁ Account; the desktop's "Sync with the web" link step): one order of steps, with the two checks that
// keep a server, or whatever sits between, from weakening the password on the way.
//   1. /api/kdf: what to stretch the password with. Checked against a floor (format.js checkKdf) before the password
//      is stretched: a server that answered cheap costs would get a sign-in secret that's cheap to guess the password
//      from offline, and with the password it would open the vault it keeps.
//   2. The stretch (Argon2id, a moment), the one-way sign-in secret, /api/login.
//   3. /api/head: the vault's head the server hands over must be the one it said to stretch for. If not, the server
//      answered one thing and keeps another: the session is ended and nothing is opened.
// Answers {who, head, pw}: pw, the stretched password, opens the head (format.js openVaultWith); the caller zeroes it.
// onlineVault() is the other half: the password an account made for a drive gets online, which isn't the drive's.

import * as fmt from './format.js';

export const TAMPERED = 'The server said to stretch your password one way and keeps your vault another, which only a tampered server (or connection) would: nothing was opened. Change your password from a device you trust before signing in here again.';

export async function signIn(b, name, password) {
  const k = fmt.checkKdf(await b.kdf(name));
  const pw = fmt.stretch(password, fmt.hex.to(k.salt), k.ops, k.mem);
  try {
    const who = await b.login(name, fmt.loginSecret(pw));
    const head = await b.head();
    if (!head) throw new Error('That account has no vault yet.');
    if (!fmt.sameKdf(k, head)) {
      b.logout();
      throw new Error(TAMPERED);
    }
    return { who, head, pw };
  } catch (e) {
    fmt.sodium.memzero(pw);
    throw e;
  }
}

export const NOT_THE_DRIVES = 'That\'s the drive\'s own password: choose another for the account online, so that if someone learns one, the other still stands.';

/**
 * An account made for a drive gets a password of its own online, not the drive's: the drive's password is typed at
 * every unlock, the online one rarely, and if someone learns one the other still stands. The account's vault is the
 * drive's head rewrapped with it (the same key, format.js rewrap); the drive's own password (the one that opens the
 * drive's head) is refused. {head, pw}: pw makes the sign-in secret (format.js loginSecret); the caller zeroes it.
 */
export function onlineVault(head, key, password) {
  fmt.checkPassword(password);
  if (fmt.opensVault(head, password)) throw new Error(NOT_THE_DRIVES);
  return fmt.rewrap(head, key, password);
}
