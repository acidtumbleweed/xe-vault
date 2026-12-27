# xe-vault on the web

The same xe-vault, reached from a browser on any device: the same window, the same encrypted vault, kept on a web host
instead of a removable drive. Everything that matters still happens in the browser: your password is stretched there
(Argon2id), the vault's key is opened there, every password and file is encrypted there before it's sent, and
decrypted there after it comes back. The server keeps encrypted files, and a one-way hash to recognise you when you
sign in. It can't open a vault, and neither can anyone who copies its disk.

## What the server knows, and doesn't

- **It never sees** your password, the vault's key, a password you keep, a file, a file's name, or what your
  categories are called. The vault is in the drive vault's format: one encrypted item for all the passwords, one per
  file, each with a plain label ("Passwords", "File"), a date and a size. Those three things, the number of files and
  when you sign in are what the server can see.
- **Signing in** sends a *sign-in secret*: a hash of the stretched password, made so that it says nothing about the
  password or the key. The server keeps a keyed hash of that (the key is the server's `pepper`, in its config). So a
  copied data folder can't be used to try passwords against the sign-ins, and a copied config can't either: both are
  needed, and even then each guess costs an Argon2id run, the same as guessing against the vault itself.
- **Accounts** are made on the sign-in page ("Create an account": a name and a password; the vault is made in the
  browser), as the server's `signup` setting allows: `invite` (the default: an invite code from the admin, good for
  one account), `open` (anyone who finds the page: your own computer, or a server for people you trust) or `off`
  (nobody, until you say otherwise). No email, no password reset (nothing can open a vault without its password, the
  server included: keep the password somewhere safe).
- **The admin** is an account like any other, with one more thing on its page: **🛠 Server** in the sidebar, where
  the sign-up rule is set, invite codes are made and the accounts are listed (what the server can see of each: when
  it was made, when it last signed in, how much its vault takes) and removed. Setup makes the admin's account, so
  that is the one exception to "the server never sees your password": at setup it's typed on the server's own
  terminal, stretched there, and not kept anywhere; everything after that happens in the browser. The same things
  are commands on the server (`php web/bin/xevault …`), and `xevault admin <name>` hands the place to another
  account.
- **A drive, with or without an account**: "💾 Open the vault on your drive", the sign-in page's first and biggest button, opens a drive (the desktop
  app's) in the browser alone: find the drive (a browser never shows a page the drives plugged in, so the first pick
  is yours: the drive, or the folder your drives appear in; the page finds `xe-vault/vault.json` and the items under
  it; in Chromium, computers and Android alike, the place is remembered in the browser, its name and the permission
  to read it, and from then on the card scans it and lists the vaults found there, one tap each, nothing popping up),
  type its password, and the vault is read here, read-only (a browser can't write a drive it's handed). The
  server sees nothing: no request is made. "☁ Account", in that window, is the optional step: the drive signs in to
  an account without a name or password. The page makes a signing key pair from the drive's vault key (so the same
  drive, or a copy of it, is the same device everywhere, and nothing is added to the drive); the server keeps the
  public key and your account's vault key sealed under the drive's key, which the server can't open. Signing in is a
  one-time challenge the server sends and the drive signs, bound to the server's host: nothing reusable crosses the
  wire, and nothing of the drive is stored on the phone. The first time, an account is made for the drive (as the
  sign-up rule allows: an invite code when it's `invite`; named `drive-<10 hex>` unless you name it; its vault is the
  drive's, under an **online password** you choose then, which must not be the drive's: the drive opens the account
  on its own, the online password signs in without it from any browser, and if someone learns one the other still
  stands), or the drive is linked to an account you have (its name and password, once; the account's key is then
  sealed for the drive); what's on the drive is synced into the account, and the window switches to it. In the
  desktop app the same happens from "Sync with the web", with the server's address. Settings lists an account's
  drives and removes one (the sessions that drive opened end with it); `Accounts` on the server sees nothing of them
  but their count. A new password on the web changes the online one only: the drive keeps its own, and a drive
  linked to the account keeps opening it whatever the password is (the dialog says so), so a lost drive is removed
  in Settings, not out-passworded.
- **Drive-only**: Settings can make an account open with one of its drives alone. A name and password are then
  refused (the right password is told why; a wrong one is told what it's always told), so whoever learns the
  password still needs a drive: the drive is the second factor. The last drive can't be removed while it's on; to
  link another drive, turn it off first. `php web/bin/xevault drive-only <name> off`, on the server, is the way back
  in for someone whose drives are all gone. Settings also signs the account out everywhere else, and deletes the
  account (its password once more; the admin's account is handed over first, on the server).
- **Two steps to sign in**, if you want them: Settings can add a code mailed to you after the password, so the
  password alone opens nothing from a browser. Type your address, a code comes, type it back, and the step is on;
  from then on a name + password sign-in (the sign-in page, ☁ Account's link, the desktop's link) gets a six-digit
  code, good for ten minutes and five tries, the same code until it's used or gone, and the mails for one account are
  counted so a stolen password can't flood your inbox. Your drives open the account without it: a drive is already
  something you have. Turning it off asks the password once more. The address is kept sealed under a key made from
  the server's pepper, so a copied data folder shows no addresses; the code is kept as a keyed hash. Lost the
  mailbox? A drive still opens the account; otherwise the admin, on the server: `php web/bin/xevault second <name>
  off`. The server has to be able to send mail first ("Mail" below); until it is, Settings says so.
- **Sessions**: a cookie the page can't read (`HttpOnly`, `Secure`, `SameSite=Strict`, `__Host-`), ended by locking,
  by 30 minutes without a request, by 12 hours whatever happens, and for every other device when the password changes.
  A session on its own opens nothing: the key is in the page, and only while it's open. The desktop app, syncing a
  drive with an account here from its own window (another origin, `http://127.0.0.1:<port>`), gets the session as a
  token in a header instead; for such a request the cookie counts for nothing, so no other site can act on it, and
  the account's own settings (its password, its name, drive-only, the second step, deleting it, its other sessions)
  and the admin's panel are refused: those are for this page.
- **Guessing is slowed**: after five misses a name from one address waits a minute, then two, four… up to an hour;
  a name from anywhere after thirty (so a stranger who knows your name can't keep you out from elsewhere); an
  address after twenty. A drive's sign-in challenges are capped per address and in all, and last two minutes. The
  question "what should I stretch this name's password with?" is answered the same way for a name that isn't an
  account (a steady made-up salt), so it doesn't say which names are. The page, for its part, refuses to stretch a
  password with less than libsodium's interactive costs whatever the server answers, and checks the vault's head it
  gets after signing in against that answer: a tampered server can't ask for a cheap sign-in secret and guess the
  password from it.
- **Headers**: a Content Security Policy that allows nothing inline and nothing from elsewhere (`default-src 'none'`),
  HSTS, no framing, no referrer, `nosniff`, no `X-Powered-By`. POSTs need a header a form on another site can't send,
  and the browser's own word (`Sec-Fetch-Site`, `Origin`) that they come from this site, or from an app on the
  person's own computer (the desktop app's window), which is answered with CORS for that origin alone. An item's
  body (up to 28 MB) is read only once the session is known to be good.
- **Honest limits**: the server serves the JavaScript. Whoever controls the server (or your connection, without HTTPS)
  could serve a page that sends your password. That's the one thing a web vault can't protect you from, so run it on
  a host you trust, over HTTPS only, and keep the desktop app for a copy on a drive. Two more to know: a copy of the
  data folder can't open a vault, but it can guess at the password offline, at Argon2id's cost per guess (the
  config's pepper protects only the sign-in verifier, not `vault.json`), so the password's length is the defence,
  and a few words beat ten characters; and on a host with a CDN in front (Hostinger's `hcdn`) TLS ends at that
  edge, which sees sign-in secrets and session tokens like it sees every site there. Behind Hostinger's CDN the
  server already puts the visitor's address in `REMOTE_ADDR`, which the counters above key on; put Cloudflare in
  front as well and every visitor would share one address, so twenty wrong tries from anyone would lock sign-in for
  all. Don't.

## Putting it on Hostinger (or any PHP host)

You need PHP 8.2 or newer with the `sodium` and `mbstring` extensions, SSH access, git, Composer and HTTPS on the
(sub)domain: a Hostinger Premium or Business web plan, or Cloud. The app lives in a folder of its own outside every
web root (`~/xe-vault`), the vaults in another (`~/xe-vault-data`), and the domain's `public_html` holds only a
two-line `index.php` and an `.htaccess` that point at the app, so nothing else is on the web.

**`php web/bin/deploy`** on your computer does it all over SSH, the same shape as the other sites' `bin/deploy.php`
(without their database half: there is no database here):

| Command (on your computer, in this repository) | What it does |
|---|---|
| `php web/bin/deploy --setup` | asks where the site is, looking at the server to suggest the answers (its domains, each PHP version and whether it loads sodium, copies of the app, what each `public_html` points at), and writes `web/deploy.php` (git-ignored; `web/deploy.example.php` shows it; nothing secret in it) |
| `php web/bin/deploy --install` | the first install: `git clone` on the server, packages and pages, `public_html` pointed at the app (what was there moves to `public_html.old-<date>`, nothing deleted), then the setup in an SSH terminal (your name and the vault's password, typed on the server, stretched there, never kept), then the checks |
| `php web/bin/deploy` | an update: pull `origin/main`, packages, pages (built beside the old ones, then swapped), the pointer looked at, then checks on the server and from outside |
| `php web/bin/deploy --dry-run` | what an update would bring in (the commits and the files); changes nothing |
| `php web/bin/deploy --check` | the live site checked: on the server (PHP, the code, packages and pages, the config, the data folder, the admin, the web root) and from outside (the page, HTTPS and its redirect, the security headers, the API, the files served fresh, nothing private served) |
| `php web/bin/deploy --rollback` | the code as before the last deploy (the vaults aren't touched: the data folder is outside the app) |

Options: `--branch=NAME`, `--config=FILE` (another server's settings), `--repo=owner/name` (`--install`, when the
server should clone another repository), `--verbose` (SSH says what it's doing). The script sends its own copy to the
server over SSH each time, so the server never runs an older one; a deploy that fails at the packages or the pages
puts the code back where it was. No password passes through it.

1. **In hPanel, once.** Advanced → SSH Access: on, with your computer's public key added (`ssh -p 65002
   u123456789@<ip> echo ok` from a terminal says `ok`). Advanced → PHP Configuration for the domain: PHP 8.3 (or
   8.4) with `sodium` and `mbstring` ticked, `memory_limit` 512M (a 20 MB file is sealed and checked in memory),
   `post_max_size` and `upload_max_filesize` 64M. Security → SSL: the free certificate and **Force HTTPS**. That PHP
   serves the page; the shell's plain `php` is often older, so the deploy script runs Composer, the build and the
   setup with the version's own command (`/opt/alt/php83/usr/bin/php`), adding `-d extension=sodium` when that one
   doesn't load sodium on the command line by itself: `--setup` sees which it needs.
2. `php web/bin/deploy --setup`, then `php web/bin/deploy --install`.
3. **Sign in** at `https://vault.example.com/` with the name and password from the setup, on your phone too. Your
   vault is empty; the sidebar has **🛠 Server**. Someone else gets an account through an invite code made there
   (**New invite code**, then **Copy link**: the link fills the code in on the sign-in page's "Create an account";
   they choose their own name and password, and their vault is made in their browser; one code, one account, good
   for 7 days), or on the server:

   ```bash
   php web/bin/xevault invite
   ```

   The panel's "Who may make an account" is `php web/bin/xevault signup open|invite|off` on the server: `open` lets
   anyone who finds the page make an account, `off` lets nobody, `invite` is the default.
4. **Updating**: push to `main`, then `php web/bin/deploy`. Nothing else: the data folder is untouched, and a
   browser picks up the new files at its next load (it asks about each one every time: a page from a new version
   never runs with a script kept from the old one).
5. **Mail**, so that people can turn on the second sign-in step (optional; without it, Settings says the server
   can't send mail yet). Make a mailbox on the domain in hPanel: Emails → the domain → **Create email account**
   (`vault@vault.example.com`, a password of its own; Hostinger's "Configuration settings" page for it shows the
   SMTP host, `smtp.hostinger.com`, and the port, 465). Then, in an SSH session on the server, with the PHP the
   deploy uses (`php web/bin/deploy --setup` printed it; on Hostinger `/opt/alt/php83/usr/bin/php -d extension=sodium`):

   ```bash
   cd ~/xe-vault
   php web/bin/xevault mail smtp --host=smtp.hostinger.com --port=465 --user=vault@vault.example.com --from=vault@vault.example.com --name="xe-vault"
   php web/bin/xevault mail-test you@example.com
   ```

   The first asks the mailbox's password at the terminal and keeps it in `web/config.php` (readable by you alone);
   the second sends a test mail: look in the inbox, and in spam. `php web/bin/xevault mail` says how mail goes,
   `mail off` turns it off, `mail php --from=<address>` uses the host's own `mail()` instead (nothing to make, but
   more often sorted as spam). Any host's mailbox works the same way: port 465 speaks TLS from the start, any other
   port STARTTLS; the password never goes over a plain connection.

**By hand** instead (the script does these same steps), in an SSH session on the server with the right PHP first on
the path (`export PATH=/opt/alt/php83/usr/bin:$PATH`, and `PHP_INI_SCAN_DIR` or `-d extension=sodium` when that
PHP's command line lacks sodium):

```bash
cd ~ && git clone https://github.com/acidtumbleweed/xe-vault.git && cd xe-vault
composer install --no-dev && composer build
php web/bin/xevault setup --data=$HOME/xe-vault-data
php web/bin/xevault docroot ~/domains/vault.example.com/public_html
```

The setup asks your name and the vault's password (typed twice, not shown; 10 characters or more, and nothing can
open the vault without it); for a script that sets servers up, `--admin=<name>` with the password piped in on stdin.
`docroot` writes the two pointer files (empty the folder of the host's placeholder first). An update is `git pull &&
composer install --no-dev && composer build`.

Other commands: `php web/bin/xevault admin [<name>]` (who the admin is; with a name, that account is the admin
now), `accounts` (every account, with what it holds, and whether it's drive-only or has the second step on),
`remove <name> --yes`, `drive-only <name> off` and `second <name> off` (the ways back in for someone whose drives, or
whose mailbox, are gone). Back up the data folder: it holds every vault, encrypted, the `account.json` files, who the
admin is and the drives that open each account (a public key and a sealed key each); with `web/config.php` (the
pepper, the mail settings) it's everything the server has.

**Syncing a drive with an account** needs nothing on the server: the desktop app's "Sync with the web" takes the
server's address (`https://vault.example.com`), signs in with the drive and makes or links the account the first
time. For a server on your own computer the address is `http://127.0.0.1:8200`; a live one must be HTTPS.

## Trying it on your own computer

```bash
php web/bin/xevault setup --data=/tmp/xe-vault-data --http --signup=open --first-admin   # --http: no HTTPS on php -S (never live)
php web/bin/xevault mail folder --dir=/tmp/xe-vault-mail                                  # optional: the second step's codes as files there
php -S 127.0.0.1:8200 web/public/index.php
```

Open `http://127.0.0.1:8200/` and "Create an account": with `--signup=open` it needs no code, and with
`--first-admin` the first account made is the admin (**🛠 Server** appears in its sidebar), so nothing is typed at a
terminal. Never use `--first-admin` on a server strangers can reach: whoever is first would be the admin.
`XEVAULT_WEB_CONFIG=<file>` points at a config somewhere else than `web/config.php` (the tests use it).
`composer test` runs the web's PHP tests too (tests/web.php).

Or in xe-developer: **🌐 Serve** on the app's page does the same from `phpxe-web.json` (the first time it runs
`xevault setup --http --signup=open --first-admin` into `.phpxe-web/` in this folder, which Git ignores), then shows it
in a preview window or your browser. Make the first account: you're the admin. The admin's commands are buttons on
that page too (**Who's the admin**, **Invite code**, **Accounts**, the three **Sign-ups** rules), run with that
config; what they print shows in xe-developer's console. In a terminal, the same commands take
`XEVAULT_WEB_CONFIG=.phpxe-web/config.php` in front. A `.phpxe-web/` from before the admin existed has no admin:
delete the folder and Serve again (it's test data), or name your account in a terminal:
`XEVAULT_WEB_CONFIG=.phpxe-web/config.php php web/bin/xevault admin <name>`.

## How it's put together

| Path | |
|---|---|
| `web/public/index.php` | The front controller: the page, its files from `public/`, `/api` (sign-in, then the vault's files behind the session). |
| `web/public/.htaccess` | Everything to index.php; nothing else in the web root is served. |
| `web/src/Accounts.php` | Accounts (each a folder with its vault in the drive vault's format) as the signup rule allows, invite codes, the sign-in verifier, the quota; the admin's vault made at setup. |
| `web/src/Admin.php` | Who the admin is (`<data>/admin`): set at setup, by name, or the first account made when the config says so. |
| `web/src/Devices.php` | The drives that open accounts (`<data>/devices`: a public key, the account's key sealed for the drive) and the one-time challenges they sign. |
| `web/src/Sessions.php`, `Limits.php` | The cookie (or the token, for the desktop app) and its files; the counters that slow guessing. |
| `web/src/Second.php`, `Mail.php` | The second sign-in step (the pending codes under `<data>/pending`, the sealed address in account.json) and the mail it goes by (SMTP, PHP's `mail()`, or a folder for tests). |
| `web/src/Config.php`, `web/config.example.php` | The server's settings (`web/config.php` is never committed). |
| `web/bin/xevault` | The admin's commands. |
| `web/autoload.php` | Composer's autoloader plus the web's classes, for a checkout whose vendor/ was dumped before web/src existed. |
| `phpxe-web.json` (at the root) | The web side as the tools see it (xe-developer's Serve): docroot, front controller, environment, the one-time setup, the admin's commands. |
| `src/Items.php` | The same file store as the desktop app's, with the account's folder as its root. |
| `public/js/web.js`, `backend-web.js`, `backend-files.js`, `admin.js` | The sign-in screen (a name, or a drive opened in the browser), the optional account from a drive, Sync from the drive, the account's settings, the page's calls to this server, the drive a browser was handed (read-only), and the admin's Server panel; `device.js` and `sync.js`, like everything else in `public/js`, are shared with the desktop app. |

An account's folder *is* a drive vault: copied onto a removable drive as `xe-vault/`, the desktop app opens it with the
same password (and the other way round, a drive's `xe-vault/` folder dropped into an account's folder is that
account's vault, though the account's sign-in verifier must then be made again). A "copy to the web" button in the
desktop app, and a copy down from it, are the next step.
