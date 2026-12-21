<?php

/*
 * xe-vault on the web: php tests/web.php (tests/run.php runs it too). Accounts (the signup rules: invite, open, off),
 * sessions and limits on a temp data folder, then the routes on php -S: an invite, joining with a head the page would
 * make, signing in (and failing, and being slowed), the items behind the session, stale writes, the quota, a password
 * change that ends other sessions, signing out, the headers.
 */

use XeAgent\Clock;
use XeAgent\Vault;
use XeVault\Items;
use XeVault\Web\Accounts;
use XeVault\Web\Config;
use XeVault\Web\Limits;
use XeVault\Web\Wait;

require __DIR__ . '/../web/autoload.php';
if (!function_exists('test'))
    require __DIR__ . '/lib.php';

$tmp = sys_get_temp_dir() . '/xe-vault-web-test-' . getmypid();
@mkdir("$tmp/data", 0700, true);
register_shutdown_function(fn() => exec('rm -rf ' . escapeshellarg($tmp)));
Clock::$now = strtotime('2026-12-20 10:00:00 UTC');
Vault::$ops = 1;
Vault::$mem = 8192 * 1024;
$pepper = bin2hex(random_bytes(32));
/** This test's config, with $over on top of it, in place (Config forgets what it read). */
function web_config(array $over = []): void
{
    global $tmp, $pepper;
    $c = $over + ['data' => "$tmp/data", 'pepper' => $pepper, 'quota' => 200000, 'max_items' => 4, 'session_idle' => 30, 'session_max' => 12, 'https' => false];
    file_put_contents("$tmp/config.php", '<?php return ' . var_export($c, true) . ';');
    Config::Reset();
}
web_config();
putenv("XEVAULT_WEB_CONFIG=$tmp/config.php");
defined('PW') || define('PW', 'correct horse battery staple');

/** A vault's head and key, as the page makes them (here: xe-agent's PHP on a scratch folder), and the sign-in secret for the password. */
function vault_for(string $password): array
{
    global $tmp;
    $scratch = "$tmp/scratch-" . bin2hex(random_bytes(3));
    mkdir($scratch);
    $key = Vault::Create($scratch, $password);
    $head = Vault::Head($scratch);
    $pw = sodium_crypto_pwhash(32, $password, hex2bin($head['kdf']['salt']), (int)$head['kdf']['ops'], (int)$head['kdf']['mem'], SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    $secret = bin2hex(sodium_crypto_generichash('xe-vault web sign-in v1', $pw, 32));
    return [$head, $key, $secret, $scratch];
}
/** An item's text as xe-agent's Vault writes it. */
function web_item_text(string $scratch, string $key, string $name, string $data): string
{
    Vault::Seal($scratch, $key, Items::APP, $name, $name === 'passwords' ? 'Passwords' : 'File', $data);
    return file_get_contents("$scratch/xe-vault/" . Items::APP . "/$name.xev");
}

test('the config: read from the folder it is in (the CLI in the project, the data folder under it), refused under a web root', function () use ($tmp) {
    $was = getcwd();
    chdir($tmp);
    Config::Reset();
    same("$tmp/data", Config::Get()['data'], 'the CLI, run where the data folder is: no web root to be inside of');
    $_SERVER['DOCUMENT_ROOT'] = $tmp;
    Config::Reset();
    rejected(fn() => Config::Get(), 'inside the web root');
    unset($_SERVER['DOCUMENT_ROOT']);
    chdir($was);
    Config::Reset();
});

test('accounts: the signup rules (invite: a code, used once; open; off), signed in with the right secret only; the kdf answer gives nothing away', function () {
    // The default rule, invite: a code for one account, whatever name the person chooses.
    same('invite', Config::Get()['signup']);
    $code = Accounts::Invite();
    ok(preg_match('~^[A-Za-z0-9_-]{16}$~', $code) === 1, $code);
    same(['expires'], array_keys(Accounts::InviteOf($code)));
    same(['expires'], array_keys(Accounts::InviteOf(" $code ")), 'spaces around it are fine');
    rejected(fn() => Accounts::InviteOf('made-up-code-made-up'), 'isn\'t one of this server\'s');
    rejected(fn() => Accounts::InviteOf('short'), 'isn\'t an invite code');
    [$head, $key, $secret] = vault_for(PW);
    rejected(fn() => Accounts::Join('x', $code, $head, $secret), 'A name is');
    rejected(fn() => Accounts::Join('Bad Name!', $code, $head, $secret), 'A name is');
    rejected(fn() => Accounts::Join('Ann', null, $head, $secret), 'invite code is needed');
    rejected(fn() => Accounts::Join('Ann', '', $head, $secret), 'invite code is needed');
    rejected(fn() => Accounts::Join('Ann', 'made-up-code-made-up', $head, $secret), 'isn\'t one of this server\'s');
    rejected(fn() => Accounts::Join('Ann', $code, ['junk' => 1], $secret), 'isn\'t a vault\'s head');
    rejected(fn() => Accounts::Join('Ann', $code, $head, 'nothex'), 'isn\'t one');
    same(['expires'], array_keys(Accounts::InviteOf($code)), 'a join that failed gave the code back');
    $a = Accounts::Join('Ann', $code, $head, $secret);
    same(['id', 'name', 'created', 'verifier'], array_keys($a));
    same('ann', $a['name'], 'lower-cased');
    ok($a['verifier'] !== $secret, 'the verifier isn\'t the secret itself');
    same($head, Vault::Head(Accounts::Root($a['id'])), 'the vault\'s head, as given');
    ok(is_file(Accounts::Root($a['id']) . '/xe-vault/README.txt'));
    rejected(fn() => Accounts::Join('bob', $code, $head, $secret), 'used already');
    rejected(fn() => Accounts::InviteOf($code), 'used already');
    $code2 = Accounts::Invite();
    rejected(fn() => Accounts::Join('ann', $code2, $head, $secret), 'taken');
    same(['expires'], array_keys(Accounts::InviteOf($code2)), 'the code is still good after a taken name');
    same([], glob(Config::Dir('invites') . '/*.taken-*'), 'nothing half-taken left behind');
    same($a['id'], Accounts::ByName('Ann')['id']);
    same(null, Accounts::ByName('bob'));
    // Open: no code needed; one given must still be real, and is used up.
    web_config(['signup' => 'open']);
    same('carol', Accounts::Join('Carol', null, $head, $secret)['name']);
    rejected(fn() => Accounts::Join('dave', 'made-up-code-made-up', $head, $secret), 'isn\'t one of this server\'s');
    same('dave', Accounts::Join('dave', $code2, $head, $secret)['name']);
    rejected(fn() => Accounts::InviteOf($code2), 'used already');
    // Off: nobody, code or not. And the room for accounts.
    web_config(['signup' => 'off']);
    $code3 = Accounts::Invite();
    rejected(fn() => Accounts::Join('erin', $code3, $head, $secret), 'isn\'t taking new accounts');
    rejected(fn() => Accounts::Join('erin', null, $head, $secret), 'isn\'t taking new accounts');
    web_config(['signup' => 'open', 'max_accounts' => 3]);
    rejected(fn() => Accounts::Join('erin', null, $head, $secret), 'as many accounts as it takes');
    web_config(['signup' => 'bogus']);
    rejected(fn() => Config::Get(), 'open, invite or off');
    web_config();
    Accounts::Remove('carol');
    Accounts::Remove('dave');
    // Signing in.
    same('ann', Accounts::Login('ann', $secret)['name']);
    same('2026-12-20T10:00:00Z', Accounts::ByName('ann')['seen']);
    rejected(fn() => Accounts::Login('ann', bin2hex(random_bytes(32))), 'isn\'t right');
    rejected(fn() => Accounts::Login('ann', 'junk'), 'isn\'t right');
    rejected(fn() => Accounts::Login('bob', $secret), 'isn\'t right');
    rejected(fn() => Accounts::Login('Bad Name!', $secret), 'isn\'t right');
    // The kdf answer: an account's own salt, a steady made-up one for anyone else, the same shape.
    same(['salt' => $head['kdf']['salt'], 'ops' => 1, 'mem' => 8388608], Accounts::Kdf('ann'));
    $fake = Accounts::Kdf('bob');
    same(['salt', 'ops', 'mem'], array_keys($fake));
    same($fake, Accounts::Kdf('BOB'));
    ok($fake['salt'] !== Accounts::Kdf('carol')['salt']);
    // An expired invite.
    $old = Accounts::Invite(1);
    Clock::$now += 2 * 86400;
    rejected(fn() => Accounts::InviteOf($old), 'expired');
    rejected(fn() => Accounts::Join('late', $old, $head, $secret), 'expired');
    Clock::$now -= 2 * 86400;
    // The list, and removal.
    same(['ann'], array_column(Accounts::All(), 'name'));
    Accounts::Remove('ann');
    same([], Accounts::All());
    same(null, Accounts::ByName('ann'));
    rejected(fn() => Accounts::Remove('ann'), 'no account');
});

test('limits: after five misses a key waits, longer each time; a success clears it', function () {
    Limits::Check('name:x');
    for ($i = 0; $i < 5; $i++)
        Limits::Fail('name:x');
    Limits::Check('name:x');
    Limits::Fail('name:x');
    rejected(fn() => Limits::Check('name:x'), 'wait 1 minute', Wait::class);
    Clock::$now += 61;
    Limits::Check('name:x');
    Limits::Fail('name:x');
    rejected(fn() => Limits::Check('name:x'), 'wait 2 minute', Wait::class);
    Limits::Clear('name:x');
    Limits::Check('name:x');
    Clock::$now = strtotime('2026-12-20 10:00:00 UTC');
});

test('the web routes on php -S: join, sign in, the vault behind the session, the quota, a new password, out', function () use ($tmp) {
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(stream_socket_get_name($sock, false), strrpos(stream_socket_get_name($sock, false), ':') + 1);
    fclose($sock);
    $proc = proc_open(['php', '-S', "127.0.0.1:$port", 'web/public/index.php'], [1 => ['file', "$tmp/server.log", 'a'], 2 => ['file', "$tmp/server.log", 'a']], $pipes,
        dirname(__DIR__), ['XEVAULT_WEB_CONFIG' => "$tmp/config.php", 'PATH' => getenv('PATH')]);
    ok(is_resource($proc), 'php -S started');
    $jars = ['a' => [], 'b' => []];
    try
    {
        for ($i = 0; $i < 100; $i++)
        {
            usleep(50_000);
            if (@fsockopen('127.0.0.1', $port, $c, $m, 0.2))
                break;
        }
        $call = function (string $method, string $path, array|string|null $body = null, array $headers = ['X-Xe-Vault: 1'], string $type = 'application/json', string $jar = 'a') use ($port, &$jars): array {
            $cookies = &$jars[$jar];
            $h = array_merge($headers, ["Content-Type: $type"]);
            if ($cookies)
                $h[] = 'Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($cookies), $cookies));
            $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $h), 'content' => is_array($body) ? json_encode($body) : (string)$body, 'ignore_errors' => true, 'timeout' => 30]]);
            $text = file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
            preg_match('~ (\d{3}) ~', $http_response_header[0] ?? '', $m);
            foreach ($http_response_header as $line)
                if (preg_match('~^Set-Cookie: ([^=]+)=([^;]*)~', $line, $cm))
                {
                    if ($cm[2] === '' || str_contains($line, 'expires=Thu, 01 Jan 1970')) unset($cookies[$cm[1]]);
                    else $cookies[$cm[1]] = $cm[2];
                }
            $json = json_decode((string)$text, true);
            return [(int)($m[1] ?? 0), is_array($json) ? $json : ['raw' => (string)$text, 'headers' => $http_response_header]];
        };
        $line = fn(array $line, string $bytes) => json_encode($line) . "\n" . $bytes;
        // The page and its files, the headers.
        [$status, $d] = $call('GET', '/', null, []);
        same(200, $status);
        ok(str_contains($d['raw'], 'data-signin'), 'the sign-in page');
        $hdr = fn(array $d, string $name) => array_values(array_filter($d['headers'], fn($l) => stripos($l, "$name:") === 0))[0] ?? '';
        ok(str_contains($hdr($d, 'Content-Security-Policy'), "default-src 'none'") && str_contains($hdr($d, 'Content-Security-Policy'), "'wasm-unsafe-eval'"), $hdr($d, 'Content-Security-Policy'));
        same('X-Frame-Options: DENY', $hdr($d, 'X-Frame-Options'));
        same('Cache-Control: no-store', $hdr($d, 'Cache-Control'));
        same('', $hdr($d, 'Strict-Transport-Security'), 'no HSTS without https in the config');
        [$status, $d] = $call('GET', '/join/abcdefghijklmnopqrstuvwx', null, []);
        same(200, $status, 'the join page is the same page');
        [$status, $d] = $call('GET', '/js/app.js', null, []);
        same(200, $status);
        ok(str_contains($hdr($d, 'Content-Type'), 'application/javascript') && str_contains($hdr($d, 'Cache-Control'), 'max-age=3600') && $hdr($d, 'ETag') !== '', json_encode($d['headers']));
        $etag = trim(substr($hdr($d, 'ETag'), 5));
        [$status] = $call('GET', '/js/app.js', null, ["If-None-Match: $etag"]);
        same(304, $status);
        [$status] = $call('GET', '/vendor/sodium.js', null, []);
        same(200, $status);
        [$status] = $call('GET', '/js/../src/Items.php', null, []);
        same(404, $status);
        [$status] = $call('GET', '/index.php', null, []);
        same(404, $status);
        [$status, $d] = $call('GET', '/api/me', null, []);
        same([200, null, 'invite'], [$status, $d['name'], $d['signup']]);
        // Not from the page: no header, another origin, another site.
        [$status] = $call('POST', '/api/kdf', ['name' => 'x'], []);
        same(403, $status, 'no header');
        [$status] = $call('POST', '/api/kdf', ['name' => 'x'], ['X-Xe-Vault: 1', 'Origin: https://evil.example']);
        same(403, $status, 'another origin');
        [$status] = $call('POST', '/api/kdf', ['name' => 'x'], ['X-Xe-Vault: 1', 'Sec-Fetch-Site: cross-site']);
        same(403, $status, 'another site');
        [$status] = $call('POST', '/api/kdf', ['name' => 'x'], ['X-Xe-Vault: 1', "Origin: http://127.0.0.1:$port", 'Sec-Fetch-Site: same-origin']);
        same(200, $status, 'this origin');
        // Signed out: the vault's routes say so.
        [$status, $d] = $call('POST', '/api/head');
        same([401, 'Sign in again.'], [$status, $d['error']]);
        [$status] = $call('POST', '/api/items/put', $line(['name' => 'passwords', 'was' => ''], 'x'), ['X-Xe-Vault: 1'], 'application/octet-stream');
        same(401, $status);
        // An invite, and joining with the head the page made.
        $code = Accounts::Invite();
        [$status, $d] = $call('POST', '/api/invite', ['code' => $code]);
        same([200, true], [$status, $d['ok']]);
        [$status, $d] = $call('POST', '/api/invite', ['code' => 'nothing-like-an-invite-x']);
        same(422, $status);
        [$head, $key, $secret, $scratch] = vault_for(PW);
        [$status, $d] = $call('POST', '/api/join', ['name' => 'jeff', 'head' => $head, 'secret' => $secret]);
        same([422, 'An invite code is needed to make an account on this server.'], [$status, $d['error']]);
        [$status, $d] = $call('POST', '/api/join', ['name' => 'jeff', 'code' => $code, 'head' => $head, 'secret' => $secret]);
        same([200, 'jeff'], [$status, $d['name']], json_encode($d));
        ok(isset($jars['a']['xv']) && strlen($jars['a']['xv']) === 64, 'a session cookie: ' . json_encode($jars['a']));
        [$status, $d] = $call('GET', '/api/me');
        same('jeff', $d['name']);
        [$status, $d] = $call('POST', '/api/head');
        same($head, $d['head']);
        [$status, $d] = $call('POST', '/api/items');
        same([], $d['items']);
        // Items behind the session; the quota (200000 bytes, 4 items in this test's config).
        $text = web_item_text($scratch, $key, 'passwords', '{"format":"xe-vault v2"}');
        [$status, $d] = $call('POST', '/api/items/put', $line(['name' => 'passwords', 'was' => ''], $text), ['X-Xe-Vault: 1'], 'application/octet-stream');
        same(200, $status, json_encode($d));
        same('passwords', $d['meta']['name']);
        [$status, $d] = $call('POST', '/api/items/put', $line(['name' => 'passwords', 'was' => ''], $text), ['X-Xe-Vault: 1'], 'application/octet-stream');
        same(409, $status, 'stale');
        [$status, $d] = $call('POST', '/api/items/get', ['name' => 'passwords']);
        same($text, $d['raw']);
        $big = web_item_text($scratch, $key, 'file-aaaaaaaaaaaa', str_repeat('x', 120000));
        [$status, $d] = $call('POST', '/api/items/put', $line(['name' => 'file-aaaaaaaaaaaa', 'was' => ''], $big), ['X-Xe-Vault: 1'], 'application/octet-stream');
        same(200, $status, json_encode($d));
        [$status, $d] = $call('POST', '/api/items/put', $line(['name' => 'file-bbbbbbbbbbbb', 'was' => ''], web_item_text($scratch, $key, 'file-bbbbbbbbbbbb', str_repeat('y', 60000))), ['X-Xe-Vault: 1'], 'application/octet-stream');
        same(422, $status);
        ok(str_contains($d['error'], 'full'), $d['error']);
        [$status, $d] = $call('POST', '/api/items/put', $line(['name' => 'file-aaaaaaaaaaaa', 'was' => null], $big), ['X-Xe-Vault: 1'], 'application/octet-stream');
        same(200, $status, 'the same item again fits (its own size is not counted twice)');
        $small = fn(string $n) => web_item_text($scratch, $key, $n, 'z');
        [$status] = $call('POST', '/api/items/put', $line(['name' => 'file-cccccccccccc', 'was' => ''], $small('file-cccccccccccc')), ['X-Xe-Vault: 1'], 'application/octet-stream');
        same(200, $status);
        [$status] = $call('POST', '/api/items/put', $line(['name' => 'file-dddddddddddd', 'was' => ''], $small('file-dddddddddddd')), ['X-Xe-Vault: 1'], 'application/octet-stream');
        same(200, $status);
        [$status, $d] = $call('POST', '/api/items/put', $line(['name' => 'file-eeeeeeeeeeee', 'was' => ''], $small('file-eeeeeeeeeeee')), ['X-Xe-Vault: 1'], 'application/octet-stream');
        same(422, $status);
        ok(str_contains($d['error'], '4 items at most'), $d['error']);
        [$status, $d] = $call('POST', '/api/items/delete', ['name' => 'file-dddddddddddd']);
        same(200, $status);
        [$status, $d] = $call('POST', '/api/items');
        same(['file-aaaaaaaaaaaa', 'file-cccccccccccc', 'passwords'], array_column($d['items'], 'name'));
        // Sign out, sign in: the wrong secret, then the right one; the misses are counted.
        [$status, $d] = $call('POST', '/api/logout');
        same(200, $status);
        same([], $jars['a'], 'the cookie is cleared');
        [$status, $d] = $call('POST', '/api/head');
        same(401, $status);
        [$status, $d] = $call('POST', '/api/kdf', ['name' => 'JEFF']);
        same($head['kdf']['salt'], $d['salt']);
        for ($i = 0; $i < 6; $i++)
        {
            [$status, $d] = $call('POST', '/api/login', ['name' => 'jeff', 'secret' => bin2hex(random_bytes(32))]);
            same(422, $status);
        }
        [$status, $d] = $call('POST', '/api/login', ['name' => 'jeff', 'secret' => $secret]);
        same(429, $status, 'slowed down after six misses, even with the right secret');
        ok(str_contains($d['error'], 'wait'), $d['error']);
        Limits::Clear('name:jeff');
        Limits::Clear('ip:127.0.0.1');
        [$status, $d] = $call('POST', '/api/login', ['name' => 'Jeff', 'secret' => $secret]);
        same([200, 'jeff'], [$status, $d['name']], json_encode($d));
        // A second session (another device); a password change from it ends the first.
        [$status, $d] = $call('POST', '/api/login', ['name' => 'jeff', 'secret' => $secret], ['X-Xe-Vault: 1'], 'application/json', 'b');
        same(200, $status);
        [$head2, , $secret2] = vault_for('a brand new password');
        $head2 = ['id' => $head['id'], 'created' => $head['created'], 'changed' => '2026-12-21T10:00:00Z'] + $head2;
        [$status, $d] = $call('POST', '/api/head/put', ['head' => $head2, 'old' => bin2hex(random_bytes(32)), 'new' => $secret2], ['X-Xe-Vault: 1'], 'application/json', 'b');
        same(422, $status, 'the old secret is checked');
        [$status, $d] = $call('POST', '/api/head/put', ['head' => ['id' => bin2hex(random_bytes(8))] + $head2, 'old' => $secret, 'new' => $secret2], ['X-Xe-Vault: 1'], 'application/json', 'b');
        same(422, $status, 'another vault\'s head is refused');
        [$status, $d] = $call('POST', '/api/head/put', ['head' => $head2, 'old' => $secret, 'new' => $secret2], ['X-Xe-Vault: 1'], 'application/json', 'b');
        same(200, $status, json_encode($d));
        same('2026-12-21T10:00:00Z', $d['head']['changed']);
        [$status, $d] = $call('POST', '/api/head', null, ['X-Xe-Vault: 1'], 'application/json', 'b');
        same(200, $status, 'the session that changed it goes on');
        [$status, $d] = $call('POST', '/api/head');
        same(401, $status, 'the other session is over');
        [$status] = $call('POST', '/api/login', ['name' => 'jeff', 'secret' => $secret]);
        same(422, $status, 'the old password no longer signs in');
        [$status] = $call('POST', '/api/login', ['name' => 'jeff', 'secret' => $secret2]);
        same(200, $status);
        same(['jeff'], array_column(Accounts::All(), 'name'));
        [$status] = $call('POST', '/api/nothing');
        same(404, $status);
    }
    finally
    {
        proc_terminate($proc);
        proc_close($proc);
    }
});

if (!defined('XEVAULT_TESTS_CONTINUE'))
{
    echo "\n$passed passed, $failed failed\n";
    exit($failed ? 1 : 0);
}
