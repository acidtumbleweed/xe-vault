# xe-vault: notes for Claude

A password manager as a phpxe-desktop app (README.md has what it does and the map): the passwords live in the encrypted
drive vault that xe-agent defined, on the person's removable drive, never on this computer. PHP 8.2+, phpxe templates
(pages/, components/ → build/ by `composer build`), one plain JS module (public/js/vault.js), no database, no Composer
packages beyond phpxe + phpxe-desktop.

- **The vault format and crypto are xe-agent's.** `lib/Vault.php` is a verbatim copy of xe-agent's `src/Vault.php`
  (`cp ../xe-agent/src/Vault.php lib/Vault.php` to update; `lib/Clock.php` is the one piece of xe-agent it needs).
  Never change the copy here: a fix belongs in xe-agent, then copied. xe-agent's own window lists this app's item on
  the drive under its folder `com.acidtumbleweed.xevault` (`Store::APP`) and can delete it there.
- **One item for everything** (`Store`): `xe-vault/com.acidtumbleweed.xevault/passwords.xev` holds the whole JSON
  document {format, categories, entries}, because an item's clear facts (label, date, size) are readable without the
  password: one item named "Passwords" says nothing about the accounts. Every change is Load → change → Save (a temp
  file, then renamed) and answers with the whole document, which the page then shows. `Clean()` checks every field
  on the way in and out; a new field = `CleanEntry` + `LIMITS` + the page's dialog + a test.
- **The key lives in the page.** `/api/unlock` opens the vault (Argon2id, a moment) and hands the page the vault key
  in hex; the page keeps it in module memory and sends it with every request; locking (the button, Ctrl+L, idling,
  the drive gone, the page unloading) drops it. PHP keeps nothing between requests (php -S's workers share no memory,
  and nothing secret may touch this computer's disk: no session files, no runtime files, no logs of bodies).
- **Nothing secret in markup**: the page builds elements with `h()` (text only) and puts a password on the page only
  when the person asks (👁); the copy button reads the text when clicked. CSP is `self` only (the page, no inline
  styles or scripts). POSTs need `X-Xe-Vault: 1` and a local Host.
- **Copying**: `phpxe.clipboard.write` in the desktop app, `navigator.clipboard` in a browser; a copied password is
  taken back out after the setting's seconds if the clipboard still holds it. Page settings (auto-lock, clipboard
  time) are the window's localStorage: nothing secret goes there.
- **Drives** = `Vault::Drives()` (mounts under /run/media and /media); the page polls `/api/drives` every 3 s, on
  the lock screen to list them and, unlocked, to lock when its drive is gone. Outside phpxe-desktop
  `XEVAULT_DRIVES=<folder>` makes each folder in `<folder>/run/media/you/` a drive (tests, Playwright).
- Tests (must stay green): `composer test` (tests/run.php: fake drives, Argon2id at its cheapest, then the routes on
  php -S). Browser checks: README "Working on it" + Playwright. Releases as xe-agent's: tag `v<version>` =
  phpxe-desktop.json's version; signed with PHPXE_SIGNING_KEY, packed.
