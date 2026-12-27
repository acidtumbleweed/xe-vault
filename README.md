# xe-vault

Your passwords, and the files you want kept safe, in an encrypted vault on your own removable drive. Plug the drive
in, type the vault's password, and they're there: by category if you like, every password with a **Copy** button,
every file with **Save a copy**. Pull the drive out and they're gone from the computer. Nothing is kept on the
computer, nothing goes to the network, there's no account. A second drive takes a copy of everything, for a backup.

![Everything: categories on the left, passwords with a copy button, then the files](docs/screenshots/all.png)

| | |
|---|---|
| ![The lock screen: the drives plugged in, the vault's password](docs/screenshots/lock.png) | ![One category, with files in it](docs/screenshots/category.png) |
| ![Editing a password, with the generator](docs/screenshots/edit-light.png) | ![Copying everything to another drive](docs/screenshots/copy.png) |

It's a [phpxe-desktop](https://github.com/acidtumbleweed/phpxe-desktop) app (PHP 8.2, a plain-JS page with
libsodium.js), and it keeps its passwords in the **drive vault** that
[xe-agent](https://github.com/acidtumbleweed/xe-agent) defined: the same `xe-vault/` folder on the drive, the same one
password, so every xe app's things and your passwords travel together on one stick.

## How it works

- **The drive**: any removable drive (anything mounted under `/run/media` or `/media`). The lock screen lists the ones
  plugged in and says which have a vault and which hold passwords. A drive without a vault gets one when you choose
  it and type a new password (at least 10 characters: a few words is good). Nothing can open the vault without that
  password, so keep it somewhere safe too.
- **Unlocking** derives the vault's key from your password (Argon2id, it takes a moment) and reads the passwords. All
  of that happens in the window itself (libsodium.js): the password and the key never leave it, and the PHP behind
  the window only reads and writes the encrypted files on the drive. The key stays in the window's memory while the
  vault is open, and only there: it's dropped when you lock (the button or `Ctrl+L`), when the app has been left
  alone for a while (10 minutes to start; Settings), when the drive is unplugged, or when the window closes. Nothing
  is written to this computer, not even temporarily.
- **Passwords** have a title, a username, the password, a web address, notes and a category or none. Add, edit and
  delete them; search across all of them (`/`); show a password with 👁 or just **Copy** it. A copied password is
  taken back out of the clipboard after 30 seconds (Settings) if it's still there. The generator makes a random
  password of the length you want, with or without digits and symbols, without look-alike characters, and the
  dialog shows how strong a password is.
- **Files** go in with **Add files** (the app's own file dialog) or by dropping them onto the window, up to 20 MB
  each, into the category you're looking at. Each is encrypted on the drive the moment it's added and read from
  where it was, never copied anywhere on this computer on the way. A file has a name, notes and a category you can
  change; **Save a copy** writes it out where you choose (in a browser, as a download). That copy is the one time
  something leaves the vault in the clear, and only because you asked. Search finds files by name and notes too.
- **Categories** are yours to make, rename and delete (deleting one keeps its passwords and files, uncategorised).
  Make one from the side or straight from a password's or a file's Category list.
- **Copy to another drive** (the side) is the backup: with a second drive plugged in, everything xe-vault keeps on
  this one is copied into the vault on the other, encrypted again with that vault's key (a drive without a vault
  gets one, with a password you choose; one with a vault asks for its password). Afterwards the other drive holds
  the same passwords and files, and a file that was only there is removed, so it's a true copy; items of other xe
  apps on that drive stay. Getting things back is the same the other way round: unlock the backup, copy to the
  drive.
- **Sync with the web** (the side) makes this drive and your account on an xe-vault web server (below) the same,
  both ways: record by record the newer version wins (every password, file and category carries the time it was
  last changed), what was deleted on one side goes from the other (deletions are remembered for a year, so a sync
  can't bring one back), and a file that only one side has goes across, encrypted again with the other's key. The
  drive signs in to the server on its own: a signing key made from its vault key proves it's the same drive, and
  the server keeps your account's key sealed so that only the drive opens it. The first time, the dialog makes an
  account for the drive (named `drive-…`, or as you say, with an online password of its own for signing in without the
  drive: not the drive's password, so that if someone learns one the other still stands) or links the drive to an
  account you have there. The server's address is kept in the vault, so the next sync is one click.
- **On the drive** the passwords are one encrypted item, `xe-vault/com.acidtumbleweed.xevault/passwords.xev`, and
  each file is one more beside it, `file-<id>.xev`: XChaCha20-Poly1305 with the vault's key, written whole to a
  temporary name and renamed, so a drive pulled out at the wrong moment leaves the old copy, never half a new one.
  An item's name, label ("Passwords", "File"), date and size can be read without the password, as with every item
  in the drive vault; which accounts you have, their passwords, and what the files are called, can't (a file's name
  is encrypted inside its item and in the passwords document). xe-agent's own Drive vault page lists the items like
  any app's and can delete them with the vault's password. A drive written by this version opens in xe-vault 0.2 or
  newer (0.1 reads it as "a newer xe-vault wrote them"). Two windows on one vault can't overwrite each other: a save
  that read an older copy is refused, the window reads the drive again and asks you to try once more.
- **Changing the vault's password** (Settings) locks the same key with the new password: the passwords and files
  stay as they are, and so does every other xe app's item in the vault.

## On the web

The same vault can live on a web host and be opened from a browser on any device, your phone included: the same
window, and the same rule that nothing leaves the browser in the clear. The password is stretched in the browser,
the key opened there, every item encrypted there; the server keeps encrypted files and a one-way hash to recognise
you at sign-in, and can't open a vault. An account is optional. **Open the vault on your drive** (the sign-in page's first button) needs none: plug the
drive into the phone or computer, find it once (a browser can't look at your drives until you point at them: pick the
drive, or the folder your drives appear in; the page finds `xe-vault/vault.json` and the items under it; in Chrome,
on a computer or on Android, the place is remembered in the browser, and from then on the card lists the vaults it
finds there, with nothing popping up) and type the drive's password, and the vault is opened in the browser alone,
read-only: nothing is sent anywhere, and a browser can read a drive it's handed but not write it. **☁ Account**, in that window's sidebar, is the step up: the drive
signs in to an account on the server (a key made from its vault key: no name, no password, nothing stored on the
phone), or an account is made for the drive (as the server's sign-up rule allows), or the drive is linked to an
account you have; what's on the drive is synced into it, and the window switches to the account, which can be
written. Accounts are also made on the sign-in page, with an invite code from the server's admin unless the server
is set open. **Sync from the drive**, signed in, brings what's newer on a drive into the account (the other
direction is the desktop app's **Sync with the web**). Settings shows the drives that open the account, lets you
name an account made for a drive, and can add a second step to signing in with the password: a code mailed to you
(your drives open the account without it).
On a phone the sidebar is a top bar (the search, the categories as chips, the rest under ☰), so the list gets the
screen. [web/README.md](web/README.md) has what the server knows and doesn't, and how it goes on Hostinger or any PHP
host: `php web/bin/deploy` from your computer (`--setup`, `--install`, an update, `--check`, `--rollback`, all over
SSH, the same shape as the other sites' deploy scripts), or the same steps by hand.

What it doesn't do yet: import and export of the passwords themselves, several vaults at once, filling passwords into
a browser, looking at a file inside the window, syncing by itself (every sync is a click), writing a drive from a
browser (a drive opened on the web is read-only; changes to it are the desktop app's, or an account's).

## Working on it

```bash
composer install
composer build                      # pages/ + components/ → build/
composer test                       # tests/run.php (the file store, the routes, then tests/web.php: the web server) and node --test tests/js (the crypto, the document, PHP ↔ JS)
mkdir -p /tmp/drives/run/media/you/stick /tmp/drives/run/media/you/spare
XEVAULT_DRIVES=/tmp/drives PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8195 -t public -d memory_limit=512M
phpxe-desktop run .                 # as the desktop app
```

In [xe-developer](https://github.com/acidtumbleweed/xe-developer) the app has two buttons: **▶ Run** (the desktop
app) and **🌐 Serve** (the web version in a preview window or your browser, from `phpxe-web.json`: PHP's own server on
`web/public/`, set up the first time into `.phpxe-web/`, which Git ignores), and the web admin's commands (an invite
code, the sign-up rule, the accounts) as buttons.

`XEVAULT_DRIVES=<folder>` (outside phpxe-desktop only) makes each folder in `<folder>/run/media/you/` a plugged-in
drive, so the page can be tried without one (two folders, to try copying). In a browser the clipboard is the
browser's, files come in through the browser's file input and go out as downloads; in the desktop app the clipboard
is the system's and the file dialogs the OS's, through phpxe-desktop. A 20 MB file takes a few times its size in
memory while it's sealed in the page and checked by PHP, hence the memory limit (the manifest sets it for the app).
Check new screens in dark and light. The JavaScript tests need Node 20 or newer (they aren't run to make a release).

The window does the crypto: `public/js/format.js` is the drive vault's format (vault.json, items) in libsodium.js,
`document.js` the passwords document and its rules, `store.js` the vault as the page uses it (unlock, load, save,
files, a copy to another drive), `backend.js` the few calls to PHP on this computer (drives, a vault's head, its
items, the desktop's file dialogs' paths) and `backend-web.js` the same calls to a web server, `app.js` the window
once the vault is open, `vault.js` the desktop's lock screen (drives) and `web.js` the web's (sign in, join). PHP
(`src/Items.php`) checks that what it's handed has the shape of a vault's files and writes them; it never sees a
password or a key. `php -S 127.0.0.1:8200 web/public/index.php` serves the web version (web/README.md). `lib/Vault.php` is a verbatim copy of xe-agent's
`src/Vault.php` (the format's PHP side, which the tests check the JavaScript against); update it by copying it again,
never by editing it here. `public/vendor/` is libsodium.js, vendored (its README says how to update it).

Releases: push a tag `v<version>` (the same as `phpxe-desktop.json`'s version); GitHub Actions builds and signs the
file (`.github/workflows/release.yml`, `bin/release.sh`).

## Where things are

| Path | |
|---|---|
| `public/index.php` | The front controller: `/api` for the page (files only), the page itself. |
| `src/Items.php` | The file store: a vault's head and this app's items on a drive, checked for shape, written whole; stale writes refused. |
| `lib/Vault.php`, `lib/Clock.php` | xe-agent's drive vault (a copy) and the one bit of its clock it needs. |
| `public/js/format.js`, `document.js` | The vault's format in libsodium.js, and the passwords document with its rules (and `merge`: two copies made one, the newer record winning): the shared core. |
| `public/js/store.js`, `backend.js`, `backend-web.js`, `backend-files.js` | The vault as the page uses it (the key in memory, every change sealed here), and where the files are: PHP on this computer, a web server (this page's own, or another one the desktop syncs with), or the drive a browser was handed (read-only; the vault found under the folder picked; a drive remembered where the browser allows). |
| `public/js/device.js`, `sync.js` | A drive's identity for a web server (a signing key from its vault key; the account's key sealed for it), and the sync of two sides (a drive, an account; files across, documents merged). |
| `pages/index.html`, `pages/web.html`, `components/` | The two pages (the drives' lock screen, the web's sign-in) around the one window (`vault-app.html`); phpxe templates → `build/`. |
| `public/js/app.js`, `vault.js`, `web.js`, `admin.js`, `public/app.css` | The window: categories, passwords, files (adding, dropping, saving a copy), the copy-to-another-drive dialog, locking by itself; the desktop's lock screen and its Sync with the web; the web's sign-in (a name, or a drive opened in the browser), the optional account from a drive, Sync from the drive and the account's settings; the web admin's Server panel. |
| `web/` | The web server: front controller, accounts, sessions, limits, the admin's commands (`web/bin/xevault`), the deploy script (`web/bin/deploy`, settings in git-ignored `web/deploy.php`; `web/deploy.example.php`), its README. |
| `phpxe-web.json` | The web side declared for the tools (xe-developer's Serve): its docroot, front controller, environment, one-time setup and the admin's commands. |
| `public/vendor/` | libsodium.js (the sumo build), vendored. |
| `tests/run.php`, `tests/web.php`, `tests/deploy.php`, `tests/js/` | The tests: PHP (the store, the routes, the web server: accounts, the admin, drives, token mode; the deploy script's server side in a temp clone) and JavaScript (format, document and its merge, a drive's identity, PHP ↔ JS). |
| `bin/release.sh`, `bin/vendor-sodium.sh`, `.github/workflows/` | Releases, updating libsodium.js, and the pull request that follows a new phpxe. |
