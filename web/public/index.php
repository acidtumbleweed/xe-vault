<?php

/*
 * xe-vault on the web: the front controller on the server. The same page as the desktop app's (build/web.php: the
 * sign-in card, then the window), the same JavaScript (public/js, which does all the crypto in the browser), and
 * behind it an account's vault in the drive vault's format, kept by the same file store (src/Items.php) in the
 * account's folder outside the web root. The server never sees a password or a key.
 *
 *   GET  /, /join/<token>      the page (sign in, or join with an invite)
 *   GET  /js/*, /vendor/*, /app.css, /icon.png   the page's files, from public/
 *   GET  /api/me               {name, admin, signup, firstAdmin, mail, second}: who's signed in (null when nobody) and whether they're the admin,
 *                              the server's rule for new accounts (open | invite | off), whether the first account made becomes the admin,
 *                              whether this server can send mail, and the signed-in account's second step ({kind, hint} or null)
 *   POST /api/invite           {code}                 → {ok}: the code is good (a /join/<code> link, checked before the form)
 *   POST /api/kdf              {name}                 → {salt, ops, mem}: to stretch the password with (made up for a name that isn't an account)
 *   POST /api/join             {name, code?, head, secret} → {name, admin}, signed in: a new account, its vault's head, its sign-in verifier
 *   POST /api/login            {name, secret}         → {name, admin}, signed in; or, for an account with a second step (web/src/Second.php),
 *                              {second: 'email', pending, hint, sent}: a code was mailed (or still stands), and nobody is signed in yet
 *   POST /api/login/second     {pending, code}        → {name, admin}, signed in: the code from the mail; 422 {error, gone: true} once the
 *                              pending sign-in ran out or was missed five times (sign in again)
 *   POST /api/logout           → {ok}
 *   a drive as the way in (public/js/device.js: a signing key made from the drive's vault key; web/src/Devices.php):
 *   POST /api/device/challenge {pub}                  → {challenge}: one-time, two minutes, for this device to sign under this host
 *   POST /api/device/login     {pub, sig}             → {name, admin, box, nonce}, signed in: the account's key sealed for the drive;
 *                              {unknown: true} when the drive opens no account here (not an error: the page offers to make or link one)
 *   POST /api/device/join      {pub, sig, name?, code?, head, secret, box, nonce, device?} → {name, admin}, signed in: an account for the
 *                              drive (named drive-<10 hex> unless named), as /api/join, with the drive linked
 *   signed in:
 *   POST /api/head             → {head}
 *   POST /api/head/put         {head, old, new}       → {head}: the same vault's head with a new password; the sign-in secrets, old (checked) and new (kept)
 *   POST /api/items            → {items: [{name, label, saved, bytes, locked}]}
 *   POST /api/items/get        {name}                 → the item's text
 *   POST /api/items/put        application/octet-stream: one JSON line {name, was} + "\n" + the text → {meta}; 409 when stale
 *   POST /api/items/delete     {name}                 → {ok}
 *   POST /api/devices          → {devices: [{pub, added, seen, name}]}: the drives that open this account
 *   POST /api/devices/add      {pub, sig, box, nonce, device?} → {pub, added}: a drive linked to this account (its signature over a challenge, the key sealed for it)
 *   POST /api/devices/remove   {pub}                  → {ok} (not the last one while the account is drive-only)
 *   POST /api/account/rename   {name}                 → {name}
 *   POST /api/account/drive-only {on}                 → {driveOnly}: the account opens with one of its drives alone; a name and password get a 403 (Accounts::DRIVE_ONLY)
 *   POST /api/account/delete   {secret}               → {ok}: the account and everything of it, gone (the sign-in secret asked again; not the admin's)
 *   POST /api/account/second/ask     {to}            → {pending, hint}: a second sign-in step: a code is mailed to the address
 *   POST /api/account/second/confirm {pending, code} → {second}: the code came back; the step is on (name + password sign-ins take a code from then on)
 *   POST /api/account/second/off     {secret}        → {second: null}: the step off (the sign-in secret asked again)
 *   POST /api/sessions/end-others                     → {ended}: every other session of the account ends
 *   the admin, signed in (403 for anyone else):
 *   POST /api/admin            → {admin, signup, accounts: [{name, created, seen, bytes, items, admin, drives}], invites, maxAccounts, quota}
 *   POST /api/admin/signup     {rule}                 → {signup}: who may make an account (written to the config)
 *   POST /api/admin/invite     {days?}                → {code, days}: an invite for one account
 *   POST /api/admin/remove     {name}                 → {ok}: an account and its vault, gone (not the admin's own)
 *   POSTs need the header X-Xe-Vault: 1 and come from this origin. Errors: {error}; 401 = sign in again (the page locks);
 *   429 = too many tries. Nothing of a request's body is ever logged.
 *
 *   From another origin (the desktop app syncing a drive with an account here; it has no cookie): a request that
 *   carries the header X-Xe-Vault-Token, or whose Origin is an app on the person's own computer (http://127.0.0.1,
 *   localhost), runs in token mode: the session cookie counts for nothing (so another site can never act on it), the
 *   sign-ins answer {token} instead of setting one, CORS lets that origin read the answers, and the admin's and the
 *   account's own settings (a new password, a new name, drive-only, the second step, deleting it, ending its other
 *   sessions) are refused: those are for the page on this site. Any other origin is refused as before.
 *
 * Apache/LiteSpeed: web/public/.htaccess sends every path here. php -S: php -S 127.0.0.1:8200 web/public/index.php
 * (XEVAULT_WEB_CONFIG=<file> for a config elsewhere than web/config.php).
 */

use Acidtumbleweed\Phpxe\Assembly\AssemblyLoader;
use Acidtumbleweed\Phpxe\Assembly\Pipeline\Import\PhpImporter;
use XeVault\Http;
use XeVault\Items;
use XeVault\Stale;
use XeVault\Web\Accounts;
use XeVault\Web\Admin;
use XeVault\Web\Config;
use XeVault\Web\Devices;
use XeVault\Web\Gone;
use XeVault\Web\Limits;
use XeVault\Web\Mail;
use XeVault\Web\Second;
use XeVault\Web\Sessions;
use XeVault\Web\Wait;

ini_set('display_errors', '0');
// A PHP error is never a blank page (the hardest thing to debug): one plain sentence for the browser, the details in
// the server's error log (the job's log under xe-developer, the host's log on a server).
register_shutdown_function(function (): void {
    $e = error_get_last();
    if ($e === null || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true))
        return;
    if (!headers_sent())
    {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo "\nxe-vault couldn't answer: a PHP error on the server. The server's error log has the details.\n";
});
if (!is_file(dirname(__DIR__, 2) . '/vendor/autoload.php'))
{
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "The server isn't set up: run composer install.\n";
    exit;
}
require dirname(__DIR__) . '/autoload.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$base = dirname(__DIR__, 2);

header_remove('X-Powered-By');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('Cross-Origin-Opener-Policy: same-origin');
header('Cross-Origin-Resource-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');

try
{
    $config = Config::Get();
}
catch (\Throwable $e)
{
    // The sentence names no path (Config logs the one it checked): it's shown to whoever asks.
    error_log('xe-vault: ' . $e->getMessage());
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo $e->getMessage(), "\n";
    exit;
}
if ($config['https'])
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');

// Where the request is from. Token mode (see the top): another origin, or the token header.
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
$site = (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
$self = (($config['https'] || !empty($_SERVER['HTTPS'])) ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '');
$crossOrigin = $origin !== '' && $origin !== 'null' && strcasecmp($origin, $self) !== 0 && strcasecmp($origin, str_replace('https://', 'http://', $self)) !== 0;
// The one other origin that may call: an app on the person's own computer (phpxe-desktop's window is http://127.0.0.1:<port>). Any other site is refused as before.
$localApp = $crossOrigin && preg_match('~^http://(127\.0\.0\.1|localhost|\[::1\])(:\d{1,5})?$~i', $origin) === 1;
$remote = $localApp || ($_SERVER[Sessions::HEADER] ?? '') !== '';
Sessions::$tokenOnly = $remote;
if (str_starts_with($path, '/api/') && $localApp)
{
    header("Access-Control-Allow-Origin: $origin");
    header('Vary: Origin');
    if ($method === 'OPTIONS')
    {
        header('Access-Control-Allow-Methods: GET, POST');
        header('Access-Control-Allow-Headers: Content-Type, X-Xe-Vault, X-Xe-Vault-Token');
        header('Access-Control-Max-Age: 600');
        http_response_code(204);
        exit;
    }
}

// The page's files: only these, from public/. Asked about on every load (no-cache + ETag: a 304 when unchanged), never kept
// for a while: the page's HTML isn't cached, and a page from a new release with a script kept from the old one dies on the
// first element the old script expects (it happened, in xe-developer's preview window after a pull).
if ($method === 'GET' && preg_match('~^/(js/[a-z0-9-]+\.js|vendor/[a-z0-9-]+\.js|app\.css|icon\.png)$~', $path, $m))
{
    $file = "$base/public/$m[1]";
    if (!is_file($file))
        Http::JsonOut(['error' => 'No such thing.'], 404);
    $types = ['js' => 'application/javascript; charset=utf-8', 'css' => 'text/css; charset=utf-8', 'png' => 'image/png'];
    $etag = '"' . md5(filemtime($file) . ':' . filesize($file)) . '"';
    header('Cache-Control: private, no-cache');
    header("ETag: $etag");
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag)
    {
        http_response_code(304);
        exit;
    }
    header('Content-Type: ' . $types[pathinfo($file, PATHINFO_EXTENSION)]);
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}

if ($method === 'GET')
{
    if ($path === '/api/me')
    {
        $id = Sessions::Current();
        $a = $id === null ? null : Accounts::ById($id);
        Http::JsonOut(['name' => $a['name'] ?? null, 'admin' => $a !== null && Admin::Is($a['id']), 'signup' => $config['signup'], 'firstAdmin' => Admin::Vacant(),
            'mail' => Mail::Ready(), 'second' => $a === null ? null : Second::Of($a)]);
    }
    if ($path !== '/' && !preg_match('~^/join/[A-Za-z0-9_-]{16,64}/?$~', $path))
        Http::JsonOut(['error' => 'No such thing.'], 404);
    if (!is_file("$base/build/web.php"))
    {
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        echo "The page isn't built: run composer build on the server.\n";
        exit;
    }
    header('Cache-Control: no-store');
    // Nothing inline, nothing from elsewhere; 'wasm-unsafe-eval' lets libsodium's WebAssembly compile.
    header('Content-Security-Policy: default-src \'none\'; script-src \'self\' \'wasm-unsafe-eval\'; style-src \'self\'; img-src \'self\' data:; connect-src \'self\'; font-src \'self\'; base-uri \'none\'; form-action \'none\'; frame-ancestors \'none\'');
    (new AssemblyLoader("$base/build", new PhpImporter()))->Context('web')->Execute();
    exit;
}

if ($method !== 'POST' || !str_starts_with($path, '/api/'))
    Http::JsonOut(['error' => 'No such thing.'], 404);

// From the page, on this origin: the header a cross-site form can't send, and the browser's own word on where it came from.
// In token mode the cookie is ignored, so where the request is from matters no more than for any client with the token.
if (!Http::FromPage() || (!$remote && (($site !== '' && $site !== 'same-origin' && $site !== 'none') || $crossOrigin)))
    Http::JsonOut(['error' => 'Not from xe-vault.'], 403);

$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '?');
$host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
/** Signed in: the token for a client in token mode, nothing for the page (its cookie is set). $device: the drive that signed in, if one did. */
$signedIn = fn(string $id, string $device = ''): array => ($token = Sessions::Start($id, $device)) !== '' && $remote ? ['token' => $token] : [];
try
{
    // An item's body can be 28 MB: it's read only once the session is known to be good (below), never for a stranger.
    $big = $path === '/api/items/put';
    $b = $big ? [] : Http::Body();
    $name = (string)($b['name'] ?? '');
    $pub = (string)($b['pub'] ?? '');
    switch ($path)
    {
        case '/api/invite':
            Limits::Check("ip:$ip", 20);
            try { Accounts::InviteOf((string)($b['code'] ?? '')); }
            catch (\InvalidArgumentException $e) { Limits::Fail("ip:$ip", 20); throw $e; }
            Http::JsonOut(['ok' => true]);
        case '/api/kdf':
            Limits::Check("ip:$ip", 20);
            Http::JsonOut(Accounts::Kdf($name));
        case '/api/join':
            Limits::Check("ip:$ip", 20);
            try { $a = Accounts::Join($name, isset($b['code']) ? (string)$b['code'] : null, $b['head'] ?? null, (string)($b['secret'] ?? '')); }
            catch (\InvalidArgumentException $e) { Limits::Fail("ip:$ip", 20); throw $e; }
            $admin = Admin::Claim($a['id']);
            Http::JsonOut(['name' => $a['name'], 'admin' => $admin] + $signedIn($a['id']));
        case '/api/login':
            // Misses are counted for the name from this address (five free: a stranger who knows a name can't keep its owner
            // out from elsewhere), for the name from anywhere (thirty: a crowd guessing one account), and for the address.
            $who = 'name:' . strtolower(trim($name));
            $pair = "$who@$ip";
            Limits::Check("ip:$ip", 20);
            Limits::Check($who, 30);
            Limits::Check($pair);
            try { $a = Accounts::Login($name, (string)($b['secret'] ?? '')); }
            catch (\RuntimeException $e)
            {
                Limits::Fail("ip:$ip", 20);
                Limits::Fail($who, 30);
                Limits::Fail($pair);
                throw $e;
            }
            Limits::Clear($who);
            Limits::Clear($pair);
            if (!empty($a['driveOnly']))
                Http::JsonOut(['error' => Accounts::DRIVE_ONLY], 403);
            // A second step: the code is mailed and the page asks for it; the session starts at /api/login/second.
            if (!empty($a['second']))
                Http::JsonOut(Second::Begin($a, $host));
            Http::JsonOut(['name' => $a['name'], 'admin' => Admin::Is($a['id'])] + $signedIn($a['id']));
        case '/api/login/second':
            Limits::Check("ip:$ip", 20);
            try { $id = Second::Finish((string)($b['pending'] ?? ''), (string)($b['code'] ?? '')); }
            catch (\InvalidArgumentException $e) { Limits::Fail("ip:$ip", 20); throw $e; }
            $a = Accounts::ById($id) ?? throw new Gone(Second::GONE);
            Accounts::Touch($a);
            Http::JsonOut(['name' => $a['name'], 'admin' => Admin::Is($a['id'])] + $signedIn($a['id']));
        case '/api/logout':
            Sessions::End();
            Http::JsonOut(['ok' => true]);
        // A drive at the keyboard: it signs a one-time challenge under this host with the key its vault key gives it.
        case '/api/device/challenge':
            Limits::Check("ip:$ip", 20);
            Http::JsonOut(['challenge' => Devices::Challenge($pub, $ip)]);
        case '/api/device/login':
            Limits::Check("ip:$ip", 20);
            $pub = Devices::CheckPub($pub);
            Limits::Check("dev:$pub");
            try { Devices::Verify($pub, (string)($b['sig'] ?? ''), $host, 'login'); }
            catch (\InvalidArgumentException $e)
            {
                Limits::Fail("ip:$ip", 20);
                Limits::Fail("dev:$pub");
                throw $e;
            }
            $d = Devices::Of($pub);
            $a = $d === null ? null : Accounts::ById($d['account']);
            if ($a === null)
                Http::JsonOut(['unknown' => true]);
            Limits::Clear("dev:$pub");
            Devices::Seen($d);
            Accounts::Touch($a);
            Http::JsonOut(['name' => $a['name'], 'admin' => Admin::Is($a['id']), 'box' => $d['box'], 'nonce' => $d['nonce']] + $signedIn($a['id'], $pub));
        case '/api/device/join':
            Limits::Check("ip:$ip", 20);
            try
            {
                $pub = Devices::CheckPub($pub);
                Devices::CheckBox($b['box'] ?? null, $b['nonce'] ?? null);
                Devices::Verify($pub, (string)($b['sig'] ?? ''), $host, 'join');
                if (Devices::Of($pub) !== null)
                    throw new \InvalidArgumentException(Devices::TAKEN);
                $a = Accounts::Join(trim($name) === '' ? 'drive-' . substr($pub, 0, 10) : $name, isset($b['code']) ? (string)$b['code'] : null, $b['head'] ?? null, (string)($b['secret'] ?? ''));
            }
            catch (\InvalidArgumentException $e) { Limits::Fail("ip:$ip", 20); throw $e; }
            try { Devices::Link($a['id'], $pub, $b['box'], $b['nonce'], (string)($b['device'] ?? '')); }
            catch (\Throwable $e)
            {
                Accounts::Remove($a['name']);
                throw $e;
            }
            $admin = Admin::Claim($a['id']);
            Http::JsonOut(['name' => $a['name'], 'admin' => $admin] + $signedIn($a['id'], $pub));
    }
    $id = Sessions::Current();
    $a = $id === null ? null : Accounts::ById($id);
    if ($a === null)
    {
        Sessions::End();
        Http::JsonOut(['error' => 'Sign in again.'], 401);
    }
    if ($big)
    {
        [$b, $text] = Http::LineBody(Items::MAX_TEXT + 4096);
        $name = (string)($b['name'] ?? '');
    }
    $root = Accounts::Root($a['id']);
    switch ($path)
    {
        case '/api/head':
            Http::JsonOut(['head' => Items::Head($root)]);
        case '/api/head/put':
            if ($remote)
                Http::JsonOut(['error' => 'That\'s done on the server\'s own page, signed in there.'], 403);
            Limits::Check("name:{$a['name']}@$ip");
            try { $h = Accounts::ChangePassword($a, $b['head'] ?? null, (string)($b['old'] ?? ''), (string)($b['new'] ?? '')); }
            catch (\RuntimeException $e) { Limits::Fail("name:{$a['name']}@$ip"); throw $e; }
            Sessions::EndAll($a['id'], true);
            Http::JsonOut(['head' => $h]);
        case '/api/items':
            Http::JsonOut(['items' => Items::All($root)]);
        case '/api/items/get':
            Http::RawOut(Items::Get($root, $name), 'text/plain; charset=utf-8');
        case '/api/items/put':
            $was = $b['was'] ?? null;
            Accounts::CheckRoom($a['id'], $name, strlen($text));
            Http::JsonOut(['meta' => Items::Put($root, $name, $text, is_string($was) ? $was : null)]);
        case '/api/items/delete':
            Items::Delete($root, $name);
            Http::JsonOut(['ok' => true]);
        // The drives that open this account (Settings on the page; the desktop app's "Sync with the web" links its drive).
        case '/api/devices':
            Http::JsonOut(['devices' => Devices::OfAccount($a['id']), 'driveOnly' => !empty($a['driveOnly'])]);
        case '/api/devices/add':
            Limits::Check("ip:$ip", 20);
            try
            {
                $pub = Devices::CheckPub($pub);
                Devices::Verify($pub, (string)($b['sig'] ?? ''), $host, 'link');
            }
            catch (\InvalidArgumentException $e) { Limits::Fail("ip:$ip", 20); throw $e; }
            $d = Devices::Link($a['id'], $pub, $b['box'] ?? null, $b['nonce'] ?? null, (string)($b['device'] ?? ''));
            Http::JsonOut(['pub' => $pub, 'added' => $d['added']]);
        case '/api/devices/remove':
            if (!empty($a['driveOnly']) && count(Devices::OfAccount($a['id'])) <= 1)
                throw new \InvalidArgumentException('This account opens only with a drive: turn that off before removing its last one.');
            Devices::Remove($a['id'], $pub);
            Http::JsonOut(['ok' => true]);
    }
    // The account's own settings and the admin's: for the page on this site, never a client with a token.
    if ($remote && (str_starts_with($path, '/api/account/') || $path === '/api/sessions/end-others' || str_starts_with($path, '/api/admin')))
        Http::JsonOut(['error' => 'That\'s done on the server\'s own page, signed in there.'], 403);
    /** The password once more (its sign-in secret in the body), counted like a sign-in: before the second step goes off, before the account does. */
    $passwordAgain = function () use ($a, $b, $ip): void {
        Limits::Check("name:{$a['name']}@$ip");
        $secret = (string)($b['secret'] ?? '');
        if (!preg_match('~^[0-9a-f]{64}$~', $secret) || !hash_equals($a['verifier'], Accounts::Verifier($secret)))
        {
            Limits::Fail("name:{$a['name']}@$ip");
            throw new \RuntimeException('The password isn\'t right.');
        }
    };
    switch ($path)
    {
        case '/api/account/rename':
            $a = Accounts::Rename($a, $name);
            Http::JsonOut(['name' => $a['name']]);
        case '/api/account/drive-only':
            $a = Accounts::SetDriveOnly($a, !empty($b['on']));
            Http::JsonOut(['driveOnly' => !empty($a['driveOnly'])]);
        // A second sign-in step, a code mailed to the person: the address and a code to it, the code back (on), off with the password.
        case '/api/account/second/ask':
            Http::JsonOut(Second::Ask($a, (string)($b['to'] ?? ''), $host));
        case '/api/account/second/confirm':
            Http::JsonOut(['second' => Second::Of(Second::Confirm($a, (string)($b['pending'] ?? ''), (string)($b['code'] ?? '')))]);
        case '/api/account/second/off':
            $passwordAgain();
            Second::Off($a);
            Http::JsonOut(['second' => null]);
        case '/api/account/delete':
            // The admin's place is handed over first, on the server.
            if (Admin::Is($a['id']))
                throw new \InvalidArgumentException('The admin\'s account stays: on the server, php web/bin/xevault admin <name> hands the place to someone else first.');
            $passwordAgain();
            Accounts::Remove($a['name']);
            Sessions::End();
            Http::JsonOut(['ok' => true]);
        case '/api/sessions/end-others':
            Http::JsonOut(['ended' => Sessions::EndAll($a['id'], true)]);
    }
    // The admin's: the Server panel. The same things web/bin/xevault does on the server; no vault is open to any of it.
    if (str_starts_with($path, '/api/admin'))
    {
        if (!Admin::Is($a['id']))
            Http::JsonOut(['error' => 'Only the server\'s admin can do that.'], 403);
        switch ($path)
        {
            case '/api/admin':
                Http::JsonOut(['admin' => $a['name'], 'signup' => $config['signup'], 'accounts' => Accounts::All(), 'invites' => Accounts::Invites(),
                    'maxAccounts' => (int)$config['max_accounts'], 'quota' => (int)$config['quota']]);
            case '/api/admin/signup':
                $rule = (string)($b['rule'] ?? '');
                if (!in_array($rule, ['open', 'invite', 'off'], true))
                    throw new \InvalidArgumentException('The rule is open, invite or off.');
                Config::Write(['signup' => $rule] + $config);
                Http::JsonOut(['signup' => $rule]);
            case '/api/admin/invite':
                $days = max(1, min(365, (int)($b['days'] ?? 7)));
                Http::JsonOut(['code' => Accounts::Invite($days), 'days' => $days]);
            case '/api/admin/remove':
                if (strtolower(trim($name)) === $a['name'])
                    throw new \InvalidArgumentException('That\'s your own account, the admin\'s: it stays (on the server, php web/bin/xevault admin <name> hands the place to someone else first).');
                Accounts::Remove($name);
                Http::JsonOut(['ok' => true]);
        }
    }
    Http::JsonOut(['error' => 'No such thing.'], 404);
}
catch (Wait $e)
{
    Http::JsonOut(['error' => $e->getMessage()], 429);
}
catch (Stale $e)
{
    Http::JsonOut(['error' => $e->getMessage()], 409);
}
catch (Gone $e)
{
    Http::JsonOut(['error' => $e->getMessage(), 'gone' => true], 422);
}
catch (\InvalidArgumentException | \RuntimeException $e)
{
    Http::JsonOut(['error' => $e->getMessage()], 422);
}
