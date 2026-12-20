# xe-vault: notes for Claude

A password manager (and a safe for files) as a phpxe-desktop app (README.md has what it does and the map): the
passwords and files live in the encrypted drive vault that xe-agent defined, on the person's removable drive, never on
this computer. PHP 8.2+, phpxe templates (pages/, components/ → build/ by `composer build`), one plain JS module
(public/js/vault.js), no database, no Composer packages beyond phpxe + phpxe-desktop.

- **The vault format and crypto are xe-agent's.** `lib/Vault.php` is a verbatim copy of xe-agent's `src/Vault.php`
  (`cp ../xe-agent/src/Vault.php lib/Vault.php` to update; `lib/Clock.php` is the one piece of xe-agent it needs).
  Never change the copy here: a fix belongs in xe-agent, then copied. xe-agent's own window lists this app's item on
  the drive under its folder `com.acidtumbleweed.xevault` (`Store::APP`) and can delete it there.
- **One item for the passwords, one per file** (`Store`): `xe-vault/com.acidtumbleweed.xevault/passwords.xev` holds
  the whole JSON document {format, categories, entries, files}, because an item's clear facts (label, date, size) are
  readable without the password: one item named "Passwords" says nothing about the accounts. Each file is an item
  `file-<id>.xev` with the plain label "File" (a JSON line {format, name, type, size}, a newline, the bytes), and its
  line in the document's `files` (name, size, type, notes, category, dates). Every change is Load → change → Save (a
  temp file, then renamed) and answers with the whole document, which the page then shows. `Load()` puts the file
  index and the file items in step (`Found()`: a line without an item goes, an item without a line is read back in
  under the name inside it), so a change cut short heals. `Clean()` checks every field on the way in and out; a new
  field = `CleanEntry`/`CleanFile` + `LIMITS` + the page's dialog + a test. The document's format is `xe-vault v2`;
  `READS` keeps 0.1's `xe-vault passwords v1` readable (no files); 0.1 refuses v2 as "a newer xe-vault wrote them".
- **Files never touch this disk on the way in or out**, except where the person asks: in, they come as the request
  body (one JSON line + the bytes, `application/octet-stream`, read from php://input: never PHP's upload temp files)
  or as a path on this computer the desktop's file dialog gave, which PHP reads; out, only to the path the save
  dialog gave (`/api/files/export`) or as a download (`/api/files/get`). `Vault::MAX_ITEM` (20 MB) bounds a file;
  sealing one takes a few times its size in memory (the manifest's memory_limit).
- **Copy to another drive** (`Store::CopyTo`) is the backup: the document and every file item are unsealed from the
  one drive and sealed again with the other vault's key (opened with its password, or made with a new one), then
  file items only on the other drive are removed, so the other drive ends up the same; other apps' items there
  stay. The other drive's key is never handed to the page.
- **The key lives in the page.** `/api/unlock` opens the vault (Argon2id, a moment) and hands the page the vault key
  in hex; the page keeps it in module memory and sends it with every request; locking (the button, Ctrl+L, idling,
  the drive gone, the page unloading) drops it. PHP keeps nothing between requests (php -S's workers share no memory,
  and nothing secret may touch this computer's disk: no session files, no runtime files, no logs of bodies).
- **Nothing secret in markup**: the page builds elements with `h()` (text only) and puts a password on the page only
  when the person asks (👁); the copy button reads the text when clicked. CSP is `self` only (the page, no inline
  styles or scripts; a downloaded file is a blob: URL on an `<a download>`, which CSP doesn't govern). POSTs need
  `X-Xe-Vault: 1` and a local Host.
- **Copying**: `phpxe.clipboard.write` in the desktop app, `navigator.clipboard` in a browser; a copied password is
  taken back out after the setting's seconds if the clipboard still holds it. Page settings (auto-lock, clipboard
  time) are the window's localStorage: nothing secret goes there.
- **Drives** = `Vault::Drives()` (mounts under /run/media and /media); the page polls `/api/drives` every 3 s, on
  the lock screen to list them and, unlocked, to lock when its drive is gone. Outside phpxe-desktop
  `XEVAULT_DRIVES=<folder>` makes each folder in `<folder>/run/media/you/` a drive (tests, Playwright).
- Tests (must stay green): `composer test` (tests/run.php: fake drives, Argon2id at its cheapest, then the routes on
  php -S, files and a copy to a second fake drive included). Browser checks: README "Working on it" + Playwright
  (two fake drives; a drop is a dispatched `drop` event with a DataTransfer; a download is Playwright's download
  event). Releases as xe-agent's: tag `v<version>` = phpxe-desktop.json's version; signed with PHPXE_SIGNING_KEY,
  packed.
- Later (not built): reaching the vault from another computer (a server on a Pi). The store is transport-free and
  stateless (a drive path, a key, a document, items), so such a server would wrap `Store` the way `public/index.php`
  does; keep it that way.
