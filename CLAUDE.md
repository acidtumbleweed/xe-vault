# xe-vault: notes for Claude

A password manager (and a safe for files) as a phpxe-desktop app (README.md has what it does and the map): the
passwords and files live in the encrypted drive vault that xe-agent defined, on the person's removable drive, never on
this computer. PHP 8.2+, phpxe templates (pages/, components/ → build/ by `composer build`), plain JS modules in
public/js with libsodium.js vendored in public/vendor, no database, no Composer packages beyond phpxe + phpxe-desktop,
no npm (Node is needed only to run the JS tests).

- **The page does the crypto; PHP moves files.** The same window runs against a drive (the desktop app) and against
  a web server (web/), so keep the shape: `format.js` (the vault format), `document.js` (the passwords document and
  its rules), `store.js` (the vault as the page uses it: the key in memory, unlock/enter/load/save, files, a copy to
  another drive; `store.backend` is set by the entry module) and the backends (`backend.js`: PHP on this computer;
  `backend-web.js`: the web server; the same functions, the `drive` argument ignored on the web) know nothing of the
  window; `app.js` is the window once the vault is open (it exports `ui` {opened, lock, setDrives, …, onlock} and
  `state`), `vault.js` the desktop's lock screen (drives) and `web.js` the web's (sign in, join). Sentences in app.js
  say `where()` ("the drive" / "the server"); elements that are one side's only carry `data-drive-only` /
  `data-web-only`. PHP (`src/Items.php`) gets vault.json and sealed items as text, checks they have the shape
  xe-agent's Vault reads (`CheckHead`, `CheckItem`: anything else is refused) and writes them whole; it never sees a
  password, a key, or anything inside an item. The desktop's routes (public/index.php) are files only (drives, head,
  items, the desktop's file-dialog paths); `src/Http.php` has what both front controllers share. A new kind of
  operation is a document function + a store method + a test in tests/js, not a PHP route.
- **The web (web/)**: `pages/web.html` + `web.js` + `backend-web.js` + `web/public/index.php` (the page, its files
  from public/, `/api`), `web/src/Accounts.php` (accounts are made on the page, "Create an account", as the config's
  `signup` allows: `invite` (default: a code from `web/bin/xevault invite`, name-less, one account each, taken with
  an atomic rename so two joins can't share it and given back when the join fails after it), `open`, `off`;
  `max_accounts` bounds them; the page learns the rule from `GET /api/me`; each account a folder that is a drive
  vault, `Items` with the account's folder as root; the sign-in verifier = keyed hash (pepper) of the page's
  `loginSecret`, itself a one-way hash of the stretched password: the server never sees the password or the key,
  and `Kdf()` answers a steady made-up salt for a name that isn't an account), `Admin.php` (the admin: one account,
  its id in `<data>/admin`; made at `xevault setup`, which asks the name and password at the terminal and makes the
  vault in PHP with `Accounts::VaultFor` (xe-agent's Vault, the page's sign-in formula: the one place a password
  touches the server, typed on its own terminal), or named by `xevault admin <name>`, or, when the config says
  `first_admin` (the local server xe-developer sets up: `setup --first-admin`), the first account made on the page
  (`Admin::Claim`, an exclusive create); signed in, the admin's `/api/me` says `admin: true`, web.js shows the
  🛠 Server button and `admin.js` the Server panel: the sign-up rule (`Config::Write` rewrites the config file),
  invites, the accounts, a removal that isn't the admin's own; the `/api/admin/*` routes answer the admin alone),
  `Devices.php` (a drive as the way in, below), `Sessions.php`
  (HttpOnly Secure SameSite=Strict `__Host-` cookie, idle 30 min / 12 h, ended on lock and, for other devices, on a
  password change; **token mode** for the desktop app's window, another origin: a request with the header
  `X-Xe-Vault-Token`, or whose Origin is `http://127.0.0.1|localhost[:port]`, ignores the cookie (`Sessions::$tokenOnly`),
  gets `{token}` from a sign-in instead of a cookie, CORS for that origin (and an OPTIONS preflight), and 403 for
  `/api/head/put`, `/api/account/*`, `/api/sessions/end-others` and `/api/admin*`; any other origin is refused as
  before; a session records the drive (`device`) that opened it, and `Sessions::EndDevice` ends those when the drive
  is removed; `EndAll($id, true)` is "Sign out everywhere else"), `Limits.php` (free misses, then 1, 2, 4… 60
  minutes: `/api/login` counts `name:<n>@<ip>` (5), `name:<n>` (30: a crowd on one account, without letting a
  stranger lock a name from elsewhere) and `ip:<ip>` (20); `Limits::Sweep` drops the files of stale counts every
  ten minutes, on a failure; `Wait` → 429), `Config.php` (web/config.php, never committed; `XEVAULT_WEB_CONFIG` for
  tests; the data folder must be outside the web root; the message for a missing data folder names no path (the path
  is logged): it's echoed in a 503 to whoever asks). Account settings on the web page (Settings, web.js):
  `/api/account/drive-only` (`Accounts::SetDriveOnly`: `driveOnly` in account.json; needs a linked drive; the last
  drive can't be removed while it's on; `/api/login` with the right secret then answers 403 `Accounts::DRIVE_ONLY`,
  a wrong one what it always says; `xevault drive-only <name> off` is the way back), `/api/account/delete` (the
  sign-in secret once more, counted like a sign-in; not the admin's), `/api/sessions/end-others` → {ended}.
  **The second step** (`Second.php`, optional per account, Settings `[data-second-form]`): a code mailed after the
  password. `account.json` gets `second: {kind: 'email', to: <sealed>, since}` (the address in a secretbox under
  `generichash('xe-vault mail v1', pepper)`: a copied data folder shows no addresses); a pending sign-in or
  enrolment is `<data>/pending/<hash of id + kind>.json` `{account, kind: login|enrol, id, salt, hash, created,
  tries, to?}` (the code a keyed hash; six digits, `TTL` 600 s, `TRIES` 5, one of each kind per account, so a
  sign-in while one stands reuses it and mails nothing, `sent: false`); the mails per account count as misses on
  `mail:<id>` (`MAILS` free). `/api/login` with the right secret then answers `{second: 'email', pending, hint,
  sent}` and starts no session; `/api/login/second {pending, code}` does (a token in token mode: the desktop's link
  goes through it); a pending step over (five misses, ten minutes) is `Gone`, a 422 `{error, gone: true}`, and the
  page starts the sign-in again. `/api/account/second/ask {to}` → `{pending, hint}`, `/confirm {pending, code}`,
  `/off {secret}` (the password once more, `$passwordAgain` in index.php, shared with delete); page-only. Only name +
  password sign-ins take it: a drive is the possession already. `xevault second <name> off` is the way back.
  `signin.js`: `signIn` answers `{second: {kind, pending, hint, sent, kdf, pw}}` instead (the stretched password
  waits for the code), `secondStep(b, second, code)` finishes it (the head check too), `forgetSecond` zeroes the
  waiting password (Back, the dialog closed: `ui.onclose`, lock), `gone(e)`. The sign-in card swaps
  `[data-first-step]` for `[data-second-step]` (`code2`, Back); ☁ Account's link `[data-cloud-second]` and the
  desktop's `[data-sync-web-second]` the same. **Mail** (`Mail.php`): the config's `mail` (none = the step can't be
  turned on; `/api/me` says `mail`), transports `smtp` (its own client over `stream_socket_client`: TLS from the start
  on 465, STARTTLS elsewhere, a plain connection only to this machine; AUTH LOGIN; dot-stuffing), `php` (`mail()`
  with `-f`), `folder` (`.eml` files: tests and the e2e read the code from the newest); `xevault mail [smtp|php|folder|off]`
  (smtp's password typed at the terminal, or stdin without one) and `mail-test <address>`; `tests/smtp-fake.php` is
  the fake SMTP server the tests dial.
  `X-Powered-By` is removed. The item body of `/api/items/put` (up to 28 MB) is read only after the session check. The page's files are served with `Cache-Control: private, no-cache` + an ETag (a 304 when
  unchanged), never a max-age: the HTML is never cached, so a cached script from before a pull ran against a new page
  once and died on the first element it missed. The front controller, the CLI and tests/web.php load `web/autoload.php`: Composer's
  autoloader, and a fallback for `XeVault\Web\` when vendor/ was dumped before web/src existed (a pull without
  `composer install`: that broke a release's `composer test` once). Security headers and the stricter CSP (`default-src 'none'`) are set in the front
  controller; POSTs need the page's header and `Sec-Fetch-Site`/`Origin` from this site. A password change goes
  through `store.changePassword` → `putHead` with `{old, new}` secrets (`Accounts::ChangePassword` checks the old,
  writes the head, then the verifier, and puts the head back if that fails). Quota per account (`quota`,
  `max_items`) is checked before a write. web/README.md has the Hostinger steps; keep it true. **`web/bin/deploy`**
  is the deploy script, the other sites' `bin/deploy.php` pattern without their database half: it runs on your
  computer, settings in git-ignored `web/deploy.php` (`--setup` asks, after one SSH look at the server (`DeployProbe`:
  `HOME`, the plain php's version, every `/opt/alt/php8*` and for each `SODIUM=<php>=yes|flag|no` (`flag` = sodium
  loads only with `-d extension=sodium`, and the saved `php` command then carries it: Hostinger's command-line PHPs
  don't load it by themselves), the domains, what each public_html's index.php points at, copies of the app by
  `web/bin/xevault` and each one's data folder from its config)), sends its own text over SSH (`php -- --here …` on
  stdin, `DeployRemote`, which streams the lines and reads one `XEVAULT-RESULT {json}` line back). `--install` = the
  clone step, a deploy with `--installing` (strays in the web root moved to `public_html.old-<date>`, never deleted),
  `xevault setup` over `ssh -t` (the password typed on the server), the checks; a deploy = tracked changes on the
  server refused, ff-only merge, Composer under the chosen PHP, the pages built into build.next then swapped, the
  pointer (`DeployPointer`: index.php requiring this app's web/public/index.php, plus .htaccess), config 0600 / data
  0700, the server checks (`DeployServerChecks`), then from outside (`DeployHttpChecks`: the page, CSP, HSTS, the
  http→https redirect, /api/me (open sign-ups and no admin are warnings), no-cache on /js/app.js, private paths not
  served; `DeployHeaderLine` keeps a repeated response header's every value, joined by ", ": Hostinger adds its own
  `content-security-policy: upgrade-insecure-requests` beside the app's, and the check once read only that one and
  warned that the app's was missing; its CDN (`server: hcdn`) sits in front, doesn't keep the page's files
  (`private, no-cache` → always MISS) but answers no 304 either, so every load downloads them again); `.deploy-last.json`
  in the app folder is what `--rollback` reads. No PHP 8-only syntax in it (an old server
  PHP must be able to say which PHP to use). `phpxe-web.json` (the
  root) declares this web side for the tools, the way phpxe-desktop.json declares the desktop app: docroot
  web/public, entry, `env` XEVAULT_WEB_CONFIG under `{local}` = .phpxe-web/ (gitignored), `setup` = `xevault setup
  --http --signup=open --first-admin` once (`makes` the config: a local server anyone at the keyboard may make
  accounts on, and the first account made is the admin), `commands` = the admin's (`admin`, `invite`, `accounts`,
  `signup …`) as buttons in xe-developer, run with that env. xe-developer's 🌐 Serve reads it; phpxe-desktop never does (its manifest refuses
  unknown keys, which is why it's a file of its own), and the desktop build excludes it.

- **On a phone** (app.css, `max-width: 640px`) the sidebar is a top bar, so the list gets the screen: the brand
  row (`.side-top`: brand, the drive line, ☁ Account, ☰ `[data-side-menu]`), the search, and the categories as a
  strip of chips (`.cats` in a row, scrolling sideways); the foot's buttons and the saved line drop down from ☰
  (`setMenu()` in app.js: `.side.menu-open`; closed by a tap on one of them, on the list, Escape, or lock). One
  markup: on a desktop `.side-top` is `display: contents` and ☁ Account sits just above the foot by `order`. Entry
  rows under 860px keep ✎ on the title row (the username and password rows under it). The e2e taps a foot button
  through `tap()`, which opens the menu first.
- **The vault format and crypto are xe-agent's.** `public/js/format.js` is that format in libsodium.js (Argon2id →
  XSalsa20-Poly1305 for the key in vault.json, XChaCha20-Poly1305 with the facts line as AD for items, byte for
  byte what xe-agent's PHP writes), and `lib/Vault.php` is a verbatim copy of xe-agent's `src/Vault.php`
  (`cp ../xe-agent/src/Vault.php lib/Vault.php` to update; `lib/Clock.php` is the one piece of xe-agent it needs),
  kept as the PHP side: tests/js/compat.test.mjs has each open what the other made. Never change the copy here: a
  fix belongs in xe-agent, then copied, then mirrored in format.js. libsodium.js must be the **sumo** build (the
  standard one has no `crypto_pwhash`); public/vendor/README.md and bin/vendor-sodium.sh say how to update it, and
  the page's CSP needs `'wasm-unsafe-eval'` for it. xe-agent's own window lists this app's items on the drive under
  its folder `com.acidtumbleweed.xevault` (`document.js` APP, `Items::APP`) and can delete them there.
- **One item for the passwords, one per file** (`document.js`, `store.js`): `xe-vault/com.acidtumbleweed.xevault/passwords.xev` holds
  the whole JSON document {format, categories, entries, files, removed, sync?}, because an item's clear facts (label, date, size) are
  readable without the password: one item named "Passwords" says nothing about the accounts. Every record carries
  `updated` (categories too); `removed` is the tombstones ({entries: {id: when}, files, categories}, kept a year,
  MAX_REMOVED), written by every delete (a record put again is a new id, never the old one back); `sync.url` is the
  web server the drive syncs with. `merge(a, b)` is the sync's heart: per id the newer `updated` wins, a tombstone
  wins over an older change and loses to a newer one, same-named categories become one (the smaller id), the same
  answer whichever side is `a`, plus the file plan each side needs ({add, remove} ids); `diff(before, after)` counts
  the changes for the person. A document from before tombstones reads as having none. Each file is an item
  `file-<id>.xev` with the plain label "File" (a JSON line {format, name, type, size}, a newline, the bytes), and its
  line in the document's `files` (name, size, type, notes, category, dates). Every change is a pure document
  function (`putEntry`, `deleteCategory`, …: a new document back, the old untouched) and then `store.save()`, which
  seals the whole document and hands it to PHP with `was`, the `saved` stamp it read; PHP writes it whole (a temp
  file, then renamed) or answers 409 when the drive has another, and the store reads the vault again (`onreload`)
  and throws the message for the person. `store.load()` puts the file index and the file items in step
  (`reconcile`: a line without an item goes, an item without a line is read back in under the name inside it), so a
  change cut short heals. `clean()` checks every field on the way in and out; a new field = `cleanEntry`/`cleanFile`
  + `LIMITS` + the page's dialog + a test. The document's format is `xe-vault v2`; `READS` keeps 0.1's
  `xe-vault passwords v1` readable (no files); 0.1 refuses v2 as "a newer xe-vault wrote them".
- **Files never touch this disk on the way in or out**, except where the person asks: in, the page reads them
  (the browser's File, or `/api/read` of the path the desktop's file dialog gave: PHP reads the file and answers its
  bytes, never PHP's upload temp files) and seals them before anything is written; out, the page unseals and hands
  the bytes to a download or to `/api/write` with the path the save dialog gave. `Vault::MAX_ITEM` (20 MB) bounds a
  file; sealing one takes a few times its size in memory in the page, and PHP decodes the base64 to check the box's
  length (the manifest's memory_limit).
- **Copy to another drive** (`store.copyTo`) is the backup: the document and every file item are unsealed from the
  one drive and sealed again with the other vault's key (opened with its password, or made with a new one; held in
  the page only for the copy, then zeroed), written with `was` null (over whatever is there), then file items only
  on the other drive are removed, so the other drive ends up the same; other apps' items there stay.
- **A drive as the way in, and sync** (`device.js`, `sync.js`, `web/src/Devices.php`): `deviceOf(key)` is the drive's
  identity for a server, a signing key pair from `generichash('xe-vault device v1', vaultKey)` (so a copy of the
  drive is the same device, and nothing is written to the drive or stored on the phone); it signs
  `challengeText(host, challenge, action)` = "xe-vault device v2\n<action>\n<host>\n<challenge>", the action login,
  join or link, so a signature answers one question on one server once (the challenge is one-time, per public key,
  two minutes, consumed on the first try; waiting challenges are capped per address, `Devices::$maxWaitingEach`, and
  in all, `$maxWaiting`, statics so tests can lower them), and PHP verifies with `sodium_crypto_sign_verify_detached`
  (`Devices::Verify($pub, $sig, $host, $action)`; the v1 text "xe-vault device login v1\n<host>\n<challenge>" is still
  accepted for the 0.3.2 desktop app and goes once that's behind us; tests/js/device.test.mjs has PHP verify a JS
  signature). The server keeps per drive `{pub, account, box, nonce,
  name, added, seen}`: the account's vault key sealed by `sealKey(accountKey, driveKey)` (a secretbox under
  `generichash('xe-vault device box v1', driveKey)`), opened on the page by `openKey`. Routes: `/api/device/challenge`,
  `/api/device/login` ({name, admin, box, nonce}, or `{unknown: true}`, a 200, when the drive opens nothing yet),
  `/api/device/join` (an account for the drive: `Accounts::Join` with the drive's head rewrapped under an **online
  password** the person chooses then (`signin.js onlineVault`: `format.js opensVault` refuses the drive's own
  password, `rewrap` keeps the key and the id), so name + online password sign in without the drive and neither
  password gives away the other; named `drive-<10 hex>` unless named; the sign-up rule and invites hold;
  `Admin::Claim` too), and, signed in, `/api/devices` (list), `/api/devices/add` (link: signature + sealed key; one
  drive opens one account), `/api/devices/remove`, `/api/account/rename` (`Accounts::Rename`: the names index moves,
  the id stays). On the web page (web.js) **the drive comes first and the account is optional**: "💾 Open the vault on
  your drive" is the sign-in card's first and biggest button (`.way`, `button.big`; the account's form follows under
  an "or" line, `[data-or]`, which says "make an account" on an invite link) and takes the drive's files (`backend-files.js`: `filesBackend(files)` is a read-only backend over them, every
  write refused with `CANT_WRITE`; `ours(files)` keeps this app's files by their `webkitRelativePath`, so picking the
  drive itself, or any folder above `xe-vault/`, finds the vault and leaves other apps' items alone; where the File
  System Access API exists (`canHandle`: Chromium, Android included since Chrome 132; never Safari/Firefox) the
  folder is a handle: `vaultsUnder(handle)` finds every vault under it (the handle a drive, its xe-vault folder, or
  the folder drives appear in), `filesOfVault` reads one, and `rememberDrive`/`rememberedDrives`/`forgetRemembered`
  keep handles in IndexedDB (nothing of the vault); the card is then a scan, not a picker: `drawKnown` calls
  `lookAt(handle)` on each remembered place with no prompt (`queryPermission`: 'ready' → the vaults found as
  "💾 <drive> · n items" buttons, 'ask' → one tap and `requestPermission` first, 'gone' → not plugged in) and
  nothing pops up until "Find the drive…" is pressed (`showDirectoryPicker`, else the hidden `webkitdirectory` input;
  never clicked by the page itself, not even on the toggle or an empty submit); the empty state names the folder
  drives appear in for this OS (`whereDrivesAppear()`: /media/<name> on Linux, /Volumes on a Mac, the drive itself
  on Windows and Android), since a browser can't list drives but can look under a remembered folder for ever after.
  The Settings dialog, on an account: the drives, the drive-only box `[data-only-drives]` (not `data-drive-only`, which is the desktop-side marker), "Sign out everywhere
  else" `[data-end-others]`, the delete form `[data-delete-form]` (the password, stretched with the account's head,
  makes the secret), and the password form's `[data-password-drives]` line saying the linked drives keep opening the
  account whatever the password is. The sync dialog shares `drawKnown`
  and `pickedFolder`) and the drive's password (`openDrive`), and opens the
  window read-only: `ui.opened` with `place.readonly`, which app.js honours everywhere a write starts (`canWrite()`:
  no add buttons, dialogs show without Save/Delete, drops and picks refused with `READ_ONLY`, `[data-writable]`
  elements hidden, `data-web-only` ones too, the saved line says so); no request is made to the server at all (the
  Settings click doesn't list devices then: a 401 would lock the page). "☁ Account" (`[data-cloud]`, the dialog in
  web.html) is the step up: `device.login` → known → `openKey`, or unknown → make (`device.join`) or link
  (`devices.add`), then `openAccount`: `sync()` the drive's files into the account (read-only side), `store.backend
  = backend`, `store.enter('web', key)`, `open(who, …)`; the drive's key, head, files and name stay in `drive`
  (its own copy: `store.enter` zeroes the last key) until lock, for "Sync from the drive" (the items at hand, the
  drive's own vault.json dropped so no password is asked; another drive's needs vault.json + password) and for
  Settings' "the one you opened here". A name + password sign-in, wherever it happens (the sign-in card, ☁ Account's
  link, the desktop's link), is `signin.js signIn(backend, name, password)`: the server's kdf answer checked with
  `format.js checkKdf` (the shape, and a floor of `KDF_FLOOR` = libsodium's interactive ops 2 / mem 64 MiB: a server
  that answered less would get a sign-in secret cheap to guess the password from, offline) before the stretch, then
  login, then the head compared with the answer (`sameKdf`; a mismatch = the server lied: logout and `TAMPERED`);
  `signedIn` says whether lock must log out. In the desktop app (vault.js): "Sync with the web" (`webBackend(url)`
  from backend-web.js, a `client(base)` from http.js whose 401 doesn't lock this page; `serverOf` allows https, or
  http on 127.0.0.1 only; the first time make (an online password, twice, `onlineVault`) or link (`signIn`); `sync()` with
  both sides writable; `sync.url` saved in the document first; the desktop CSP's connect-src allows `https:` and
  local http). `sync(a, b, progress)`: reads both documents (a file line whose item is missing stays out), `merge`,
  carries files across (as they are when the keys are one, else unsealed and sealed again), deletes the planned
  ones, writes each writable side's document with the `saved` it read (a 409 = run it again), and answers
  {data, a: {saved, diff, files}, b}; `said(r.a, where)` is the sentence.
- **The key lives in the page, as bytes.** `store.unlock()` stretches the password (Argon2id, a moment, on the main
  thread after a tick so the "a moment" draws) and opens the key from vault.json; `store.lock()` zeroes it (the
  button, Ctrl+L, idling, the drive gone, the page unloading). PHP keeps nothing between requests and sees no key
  (php -S's workers share no memory, and nothing secret may touch this computer's disk: no session files, no runtime
  files, no logs of bodies). A password change opens the key again with the old password, checks it's the one that's
  open, and writes a rewrapped head (`/api/head/put` without `create`: PHP insists on the same id and `created`).
- **Nothing secret in markup**: the page builds elements with `h()` (text only) and puts a password on the page only
  when the person asks (👁); the copy button reads the text when clicked. CSP is `self` only (the page, no inline
  styles or scripts, plus `'wasm-unsafe-eval'` for libsodium; a downloaded file is a blob: URL on an `<a download>`,
  which CSP doesn't govern). POSTs need `X-Xe-Vault: 1` and a local Host.
- **Copying**: `phpxe.clipboard.write` in the desktop app, `navigator.clipboard` in a browser; a copied password is
  taken back out after the setting's seconds if the clipboard still holds it. Page settings (auto-lock, clipboard
  time) are the window's localStorage: nothing secret goes there.
- **Drives** = `Vault::Drives()` (mounts under /run/media and /media); the page polls `/api/drives` every 3 s, on
  the lock screen to list them and, unlocked, to lock when its drive is gone. Outside phpxe-desktop
  `XEVAULT_DRIVES=<folder>` makes each folder in `<folder>/run/media/you/` a drive (tests, Playwright).
- Tests (must stay green): `composer test` = tests/run.php (the file store on fake drives, the routes on php -S,
  then tests/web.php and tests/deploy.php: the deploy script's pieces against a fake server and a fake site, and its
  server side for real in a temp clone from a bare origin (clone, the first deploy with the pointer and a stray moved
  aside, the setup, --check, a commit seen by --dry-run, a changed file refused, the deploy, --rollback) with ssh
  replaced by `sh -c` (`$GLOBALS['deployLocalShell']`) and Composer offline on a copied vendor/; the tests freeze
  `Clock::$now` at 2026-12-20, but a test that talks to a php -S server runs on the real clock (the server does:
  an invite made on the frozen day ran out there a week later and the routes test failed by the calendar))
  then `node --test tests/js/*.test.mjs` (format, signin (a fake server: the kdf floor, the head check, the online
  password, the second step), document and its merge, device, sync (in-memory backends with
  409s, both ways with different keys and one way from picked Files: it caught a reseal that zeroed a file's bytes
  before sealing), and compat: PHP's Vault and the JS open each other's
  vaults and items, Argon2id at its cheapest; compat and device's PHP half skip with a note when php is missing). Browser checks: README
  "Working on it" + Playwright (two fake drives; seed through `import('/js/store.js')`, the page's own instance,
  never through PHP; a drop is a dispatched `drop` event with a DataTransfer; a download is Playwright's download
  event; a stale save is a second page on the same drive; the web: php -S web/public/index.php with a config made
  by `xevault setup --http --signup=open --first-admin`, the first account the admin, its Server panel, an invite
  from it, joining through /join/<token>, a phone viewport too; `setup`'s terminal prompt on a pty; the sync: the
  desktop page on `php -S -t public public/index.php` with fake drives and the web page together, "Sync with the
  web" making an account for the drive, the phone opening the drive read-only with `setInputFiles` of the
  `webkitdirectory` input (a folder path), the read-only window, ☁ Account opening the account, both sides edited,
  the merge, "Sync from the drive", an account made for a second drive from the phone (with an online password; the
  drive's own refused), drive-only on and off, "Sign out everywhere else", the account deleted, removed, linked
  again, the second step (the web with `xevault mail folder`: on from Settings with the code read from the outbox,
  the sign-in card's code step with Back, a wrong code, the code that stands, five misses, the desktop's link and
  ☁ Account's link with the code step, a drive sign-in with no code, off with the password), and
  the scan through handles (OPFS folders stand in for the picker's: the root as "the folder drives appear in" with
  two sticks under it, and a stick itself, both remembered with `rememberDrive` from the page; the rows, a tap, the
  sync dialog's copy of the scan, forgetting).
  Chromium has `showDirectoryPicker`, so the e2e never clicks the folder button (a native dialog): it sets the
  hidden input's files instead.
  Releases
  as xe-agent's: tag `v<version>` = phpxe-desktop.json's version; signed with PHPXE_SIGNING_KEY, packed (bin/,
  tests/ and web/ are excluded: the web is deployed from the repository, web/README.md).
- Next (not built): more of the phone pass (the sidebar is a top bar; dialogs and the entry rows could be tighter
  still), a PWA
  manifest, a sync that runs by itself (every sync is a click), writing the drive from a browser (a `readwrite`
  handle where the File System Access API exists would let the web page be a full client of the drive, and sync
  it both ways without the desktop app), key rotation (a new vault key, every item and every drive's box resealed:
  the real revocation of a lost drive; today a lost drive is removed in Settings and the password changed), and
  dropping the v1 signature text once no 0.3.2 desktop app syncs, and more second steps (TOTP: `Second.php` keeps
  `kind` for it; "remember this browser"; backup codes; an admin-wide requirement). Keep the core
  (format, document, store, sync) free of anything that is a drive's or a server's.
