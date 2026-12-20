# xe-vault

Your passwords, in an encrypted vault on your own removable drive. Plug the drive in, type the vault's password, and
your passwords are there: by category if you like, each with a **Copy** button. Pull the drive out and they're gone
from the computer. Nothing is kept on the computer, nothing goes to the network, there's no account.

![All passwords: categories on the left, a copy button on every row](docs/screenshots/all.png)

| | |
|---|---|
| ![The lock screen: the drives plugged in, the vault's password](docs/screenshots/lock.png) | ![One category](docs/screenshots/category.png) |
| ![Editing a password, with the generator](docs/screenshots/edit-light.png) | ![In the light](docs/screenshots/all-light.png) |

It's a [phpxe-desktop](https://github.com/acidtumbleweed/phpxe-desktop) app (PHP 8.2, libsodium, a plain-JS page),
and it keeps its passwords in the **drive vault** that [xe-agent](https://github.com/acidtumbleweed/xe-agent) defined:
the same `xe-vault/` folder on the drive, the same one password, so every xe app's things and your passwords travel
together on one stick.

## How it works

- **The drive**: any removable drive (anything mounted under `/run/media` or `/media`). The lock screen lists the ones
  plugged in and says which have a vault and which hold passwords. A drive without a vault gets one when you choose
  it and type a new password (at least 10 characters: a few words is good). Nothing can open the vault without that
  password, so keep it somewhere safe too.
- **Unlocking** derives the vault's key from your password (Argon2id, it takes a moment) and reads the passwords. The
  key stays in the window's memory while the vault is open, and only there: it's dropped when you lock (the button
  or `Ctrl+L`), when the app has been left alone for a while (10 minutes to start; Settings), when the drive is
  unplugged, or when the window closes. Nothing is written to this computer, not even temporarily.
- **Passwords** have a title, a username, the password, a web address, notes and a category or none. Add, edit and
  delete them; search across all of them (`/`); show a password with 👁 or just **Copy** it. A copied password is
  taken back out of the clipboard after 30 seconds (Settings) if it's still there. The generator makes a random
  password of the length you want, with or without digits and symbols, without look-alike characters, and the
  dialog shows how strong a password is.
- **Categories** are yours to make, rename and delete (deleting one keeps its passwords, uncategorised). Make one
  from the side or straight from a password's Category list.
- **On the drive** everything is one encrypted item, `xe-vault/com.acidtumbleweed.xevault/passwords.xev`:
  XChaCha20-Poly1305 with the vault's key, written whole to a temporary name and renamed, so a drive pulled out at
  the wrong moment leaves the old copy, never half a new one. Its name, label ("Passwords"), date and size can be
  read without the password, as with every item in the drive vault; which accounts you have, and their passwords,
  can't. xe-agent's own Drive vault page lists the item like any app's and can delete it with the vault's password.
- **Changing the vault's password** (Settings) locks the same key with the new password: the passwords stay as they
  are, and so does every other xe app's item in the vault.

What it doesn't do yet: import and export, several vaults at once, filling passwords into a browser.

## Working on it

```bash
composer install
composer build                      # pages/ + components/ → build/
composer test                       # tests/run.php: the store on fake drives, then the routes on php -S
mkdir -p /tmp/drives/run/media/you/stick
XEVAULT_DRIVES=/tmp/drives PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8195 -t public
phpxe-desktop run .                 # as the desktop app
```

`XEVAULT_DRIVES=<folder>` (outside phpxe-desktop only) makes each folder in `<folder>/run/media/you/` a plugged-in
drive, so the page can be tried without one. In a browser the clipboard is the browser's; in the desktop app it's the
system's, through phpxe-desktop. Check new screens in dark and light.

`lib/Vault.php` is a verbatim copy of xe-agent's `src/Vault.php` (the vault's format and crypto); update it by copying
it again, never by editing it here.

Releases: push a tag `v<version>` (the same as `phpxe-desktop.json`'s version); GitHub Actions builds and signs the
file (`.github/workflows/release.yml`, `bin/release.sh`).

## Where things are

| Path | |
|---|---|
| `public/index.php` | The front controller: `/api` for the page, the page itself. |
| `src/Store.php` | The passwords as one item of the drive vault: unlock, load, save, entries, categories, checking every field. |
| `lib/Vault.php`, `lib/Clock.php` | xe-agent's drive vault (a copy) and the one bit of its clock it needs. |
| `pages/index.html`, `components/layout.html` | The page's shell (phpxe templates → `build/`). |
| `public/js/vault.js`, `public/app.css` | The window: lock screen, categories, passwords, dialogs, copying, locking by itself. |
| `tests/run.php` | The tests. |
| `bin/release.sh`, `.github/workflows/` | Releases, and the pull request that follows a new phpxe. |
