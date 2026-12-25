<?php

/*
 * xe-vault on the web: the front controller on the server. The same page as the desktop app's (build/web.php: the
 * sign-in card, then the window), the same JavaScript (public/js, which does all the crypto in the browser), and
 * behind it an account's vault in the drive vault's format, kept by the same file store (src/Items.php) in the
 * account's folder outside the web root. The server never sees a password or a key.
 *
 *   GET  /, /join/<token>      the page (sign in, or join with an invite)
 *   GET  /js/*, /vendor/*, /app.css, /icon.png   the page's files, from public/
 *   GET  /api/me               {name, admin, signup, firstAdmin}: who's signed in (null when nobody) and whether they're the admin,
 *                              the server's rule for new accounts (open | invite | off), whether the first account made becomes the admin
 *   POST /api/invite           {code}                 → {ok}: the code is good (a /join/<code> link, checked before the form)
 *   POST /api/kdf              {name}                 → {salt, ops, mem}: to stretch the password with (made up for a name that isn't an account)
 *   POST /api/join             {name, code?, head, secret} → {name, admin}, signed in: a new account, its vault's head, its sign-in verifier
 *   POST /api/login            {name, secret}         → {name, admin}, signed in
 *   POST /api/logout           → {ok}
 *   signed in:
 *   POST /api/head             → {head}
 *   POST /api/head/put         {head, old, new}       → {head}: the same vault's head with a new password; the sign-in secrets, old (checked) and new (kept)
 *   POST /api/items            → {items: [{name, label, saved, bytes, locked}]}
 *   POST /api/items/get        {name}                 → the item's text
 *   POST /api/items/put        application/octet-stream: one JSON line {name, was} + "\n" + the text → {meta}; 409 when stale
 *   POST /api/items/delete     {name}                 → {ok}
 *   the admin, signed in (403 for anyone else):
 *   POST /api/admin            → {admin, signup, accounts: [{name, created, seen, bytes, items, admin}], invites, maxAccounts, quota}
 *   POST /api/admin/signup     {rule}                 → {signup}: who may make an account (written to the config)
 *   POST /api/admin/invite     {days?}                → {code, days}: an invite for one account
 *   POST /api/admin/remove     {name}                 → {ok}: an account and its vault, gone (not the admin's own)
 *   POSTs need the header X-Xe-Vault: 1 and come from this origin. Errors: {error}; 401 = sign in again (the page locks);
 *   429 = too many tries. Nothing of a request's body is ever logged.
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
use XeVault\Web\Limits;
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
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo $e->getMessage(), "\n";
    exit;
}
if ($config['https'])
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');

// The page's files: only these, from public/, cached for an hour (they change with a release, and the page's HTML is never cached).
if ($method === 'GET' && preg_match('~^/(js/[a-z0-9-]+\.js|vendor/[a-z0-9-]+\.js|app\.css|icon\.png)$~', $path, $m))
{
    $file = "$base/public/$m[1]";
    if (!is_file($file))
        Http::JsonOut(['error' => 'No such thing.'], 404);
    $types = ['js' => 'application/javascript; charset=utf-8', 'css' => 'text/css; charset=utf-8', 'png' => 'image/png'];
    $etag = '"' . md5(filemtime($file) . ':' . filesize($file)) . '"';
    header('Cache-Control: private, max-age=3600');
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
        Http::JsonOut(['name' => $a['name'] ?? null, 'admin' => $a !== null && Admin::Is($a['id']), 'signup' => $config['signup'], 'firstAdmin' => Admin::Vacant()]);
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
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
$site = (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
$self = (($config['https'] || !empty($_SERVER['HTTPS'])) ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '');
if (!Http::FromPage() || ($site !== '' && $site !== 'same-origin' && $site !== 'none') || ($origin !== '' && $origin !== 'null' && strcasecmp($origin, $self) !== 0 && strcasecmp($origin, str_replace('https://', 'http://', $self)) !== 0))
    Http::JsonOut(['error' => 'Not from xe-vault.'], 403);

$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '?');
try
{
    if ($path === '/api/items/put')
        [$b, $text] = Http::LineBody(Items::MAX_TEXT + 4096);
    else
        $b = Http::Body();
    $name = (string)($b['name'] ?? '');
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
            Sessions::Start($a['id']);
            Http::JsonOut(['name' => $a['name'], 'admin' => $admin]);
        case '/api/login':
            $who = 'name:' . strtolower(trim($name));
            Limits::Check("ip:$ip", 20);
            Limits::Check($who);
            try { $a = Accounts::Login($name, (string)($b['secret'] ?? '')); }
            catch (\RuntimeException $e)
            {
                Limits::Fail("ip:$ip", 20);
                Limits::Fail($who);
                throw $e;
            }
            Limits::Clear($who);
            Sessions::Start($a['id']);
            Http::JsonOut(['name' => $a['name'], 'admin' => Admin::Is($a['id'])]);
        case '/api/logout':
            Sessions::End();
            Http::JsonOut(['ok' => true]);
    }
    $id = Sessions::Current();
    $a = $id === null ? null : Accounts::ById($id);
    if ($a === null)
    {
        Sessions::End();
        Http::JsonOut(['error' => 'Sign in again.'], 401);
    }
    $root = Accounts::Root($a['id']);
    switch ($path)
    {
        case '/api/head':
            Http::JsonOut(['head' => Items::Head($root)]);
        case '/api/head/put':
            Limits::Check("name:{$a['name']}");
            try { $h = Accounts::ChangePassword($a, $b['head'] ?? null, (string)($b['old'] ?? ''), (string)($b['new'] ?? '')); }
            catch (\RuntimeException $e) { Limits::Fail("name:{$a['name']}"); throw $e; }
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
catch (\InvalidArgumentException | \RuntimeException $e)
{
    Http::JsonOut(['error' => $e->getMessage()], 422);
}
