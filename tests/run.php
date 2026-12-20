<?php

/*
 * xe-vault's tests: php tests/run.php. Drives are folders in a temp directory (Vault::$root / $mounts, as xe-agent's
 * own tests do), Argon2id at its cheapest. The last test starts php -S on a free port and goes through the routes.
 */

use XeAgent\Clock;
use XeAgent\Vault;
use XeVault\Store;

require __DIR__ . '/../vendor/autoload.php';

$tmp = sys_get_temp_dir() . '/xe-vault-test-' . getmypid();
@mkdir($tmp, 0700, true);
register_shutdown_function(fn() => exec('rm -rf ' . escapeshellarg($tmp)));
Clock::$now = strtotime('2026-12-20 10:00:00 UTC');
Vault::$ops = 1;
Vault::$mem = 8192 * 1024;

$passed = 0;
$failed = 0;
function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try
    {
        $fn();
        $passed++;
        echo "ok   $name\n";
    }
    catch (\Throwable $e)
    {
        $failed++;
        echo "FAIL $name\n     " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
}
function ok(bool $v, string $what = ''): void
{
    if (!$v)
        throw new \RuntimeException("not true: $what");
}
function same(mixed $want, mixed $got, string $what = ''): void
{
    if ($want !== $got)
        throw new \RuntimeException("$what\n     want " . json_encode($want) . "\n     got  " . json_encode($got));
}
function rejected(callable $fn, string $words): void
{
    try
    {
        $fn();
    }
    catch (\Throwable $e)
    {
        if (stripos($e->getMessage(), $words) !== false)
            return;
        throw new \RuntimeException('wrong error: ' . $e->getMessage());
    }
    throw new \RuntimeException("expected an error about \"$words\"");
}

/** Two drives plugged in, red and blue, in a fresh root. */
function drives(): array
{
    global $tmp;
    static $n = 0;
    $root = "$tmp/d" . ++$n;
    foreach (['red', 'blue'] as $d)
        mkdir("$root/run/media/me/$d", 0700, true);
    Vault::$root = $root;
    Vault::$mounts = "/dev/sdb1 $root/run/media/me/red vfat rw 0 0\n/dev/sdc1 $root/run/media/me/blue ext4 rw 0 0\n/dev/sda1 / ext4 rw 0 0\n";
    return ["$root/run/media/me/red", "$root/run/media/me/blue"];
}

const PW = 'correct horse battery staple';

test('drives: removable ones only, with whether they hold a vault and passwords', function () {
    [$red] = drives();
    $d = Store::Drives();
    same(2, count($d));
    same(['red', 'blue'], array_column($d, 'name'));
    same(false, $d[0]['vault']);
    same(false, $d[0]['passwords']);
    rejected(fn() => Store::Load('/somewhere/else', str_repeat('0', 64)), 'plugged in');
    Store::Unlock($red, PW, true);
    $d = Store::Drives();
    same(true, $d[0]['vault'], 'a vault now');
    same(false, $d[0]['passwords'], 'but no passwords yet');
    same(false, $d[1]['vault']);
});

test('unlock: a new vault, the right and the wrong password, the key the page holds', function () {
    [$red] = drives();
    rejected(fn() => Store::Unlock($red, 'short', true), 'at least');
    rejected(fn() => Store::Unlock($red, PW), 'no vault');
    $r = Store::Unlock($red, PW, true);
    ok(preg_match('~^[0-9a-f]{64}$~', $r['key']) === 1, 'the key is 32 bytes in hex');
    same(['categories' => [], 'entries' => []], $r['data'], 'an empty document');
    same('', $r['saved']);
    rejected(fn() => Store::Unlock($red, PW, true), 'already');
    rejected(fn() => Store::Unlock($red, 'wrong horse battery staple'), "doesn't open");
    same($r['key'], Store::Unlock($red, PW)['key'], 'the same key every time');
    rejected(fn() => Store::Load($red, 'not a key'), 'unlock it again');
    same(['data' => ['categories' => [], 'entries' => []], 'saved' => ''], Store::Load($red, str_repeat('0', 64)), 'no passwords item yet: nothing to open, whatever the key');
    Store::PutEntry($red, $r['key'], ['title' => 'One']);
    rejected(fn() => Store::Load($red, str_repeat('0', 64)), 'damaged, or from another vault');
});

test('entries: added, cleaned, replaced, deleted; the drive shows passwords', function () {
    [$red] = drives();
    $key = Store::Unlock($red, PW, true)['key'];
    rejected(fn() => Store::PutEntry($red, $key, ['title' => '  ']), 'title');
    $r = Store::PutEntry($red, $key, ['title' => " GitHub\t", 'username' => 'me@example.com', 'password' => ' p4ss word ', 'url' => 'https://github.com', 'notes' => "line one\r\nline two", 'category' => 'nope']);
    same(1, count($r['data']['entries']));
    $e = $r['data']['entries'][0];
    same($r['id'], $e['id']);
    ok(preg_match('~^[0-9a-f]{12}$~', $e['id']) === 1);
    same('GitHub', $e['title'], 'trimmed, control characters gone');
    same(' p4ss word ', $e['password'], 'a password is kept as typed');
    same("line one\nline two", $e['notes']);
    same(null, $e['category'], 'an unknown category is none');
    same('2026-12-20T10:00:00Z', $e['created']);
    same('2026-12-20T10:00:00Z', $e['updated']);
    same('2026-12-20T10:00:00Z', $r['saved']);
    ok(is_file("$red/xe-vault/" . Store::APP . '/passwords.xev'), 'one item on the drive');
    same(true, Store::Drives()[0]['passwords']);
    same('Passwords', Vault::Items($red)[0]['label'], 'the clear label says nothing about the accounts');
    ok(!str_contains((string)file_get_contents("$red/xe-vault/" . Store::APP . '/passwords.xev'), 'GitHub'), 'nothing readable on the drive');

    Clock::$now += 60;
    $r = Store::PutEntry($red, $key, ['id' => $e['id'], 'title' => 'GitHub', 'username' => 'me@example.com', 'password' => 'new one', 'created' => '1999-01-01T00:00:00Z']);
    same(1, count($r['data']['entries']), 'replaced, not added');
    same('new one', $r['data']['entries'][0]['password']);
    same('2026-12-20T10:00:00Z', $r['data']['entries'][0]['created'], 'created is kept from the old one');
    same('2026-12-20T10:01:00Z', $r['data']['entries'][0]['updated']);
    $r = Store::PutEntry($red, $key, ['id' => 'abcdefabcdef', 'title' => 'Mail']);
    same(2, count($r['data']['entries']), 'an unknown id adds');
    same('', $r['data']['entries'][1]['username']);
    same($r['data'], Store::Load($red, $key)['data'], 'what was saved is what is read');
    $long = Store::PutEntry($red, $key, ['title' => str_repeat('t', 200), 'password' => str_repeat('p', 2000)])['data']['entries'][2];
    same(120, mb_strlen($long['title']));
    same(1000, mb_strlen($long['password']));
    $r = Store::DeleteEntry($red, $key, $e['id']);
    same(['Mail', str_repeat('t', 120)], array_column($r['data']['entries'], 'title'));
    rejected(fn() => Store::DeleteEntry($red, $key, $e['id']), 'no such password');
});

test('categories: made, unique by name, renamed, deleted (their passwords stay)', function () {
    [$red] = drives();
    $key = Store::Unlock($red, PW, true)['key'];
    rejected(fn() => Store::PutCategory($red, $key, ['name' => '']), 'name');
    $work = Store::PutCategory($red, $key, ['name' => ' Work '])['id'];
    $home = Store::PutCategory($red, $key, ['name' => 'Home'])['id'];
    rejected(fn() => Store::PutCategory($red, $key, ['name' => 'work']), 'already');
    $r = Store::PutCategory($red, $key, ['id' => $work, 'name' => 'Office']);
    same(['Office', 'Home'], array_column($r['data']['categories'], 'name'));
    same($work, $r['id']);
    rejected(fn() => Store::PutCategory($red, $key, ['id' => $home, 'name' => 'office']), 'already');
    Store::PutCategory($red, $key, ['id' => $home, 'name' => 'Home']);
    $a = Store::PutEntry($red, $key, ['title' => 'Jira', 'category' => $work])['id'];
    $b = Store::PutEntry($red, $key, ['title' => 'Router', 'category' => $home])['id'];
    $r = Store::DeleteCategory($red, $key, $work);
    same(['Home'], array_column($r['data']['categories'], 'name'));
    $by = array_column($r['data']['entries'], 'category', 'title');
    same(null, $by['Jira'], 'its password stays, with no category');
    same($home, $by['Router']);
    rejected(fn() => Store::DeleteCategory($red, $key, $work), 'no such category');
    same(['Home'], array_column(Store::Load($red, $key)['data']['categories'], 'name'));
    same(2, count(Store::Load($red, $key)['data']['entries']));
});

test('the document: odd parts from the drive are dropped, another format is refused, tampering is caught', function () {
    [$red] = drives();
    $key = Store::Unlock($red, PW, true)['key'];
    $r = Store::Save($red, $key, ['categories' => [['id' => 'abcdefabcdef', 'name' => 'Good'], ['id' => '../x', 'name' => 'Bad id'], ['id' => 'abcdefabcdef', 'name' => 'Twice'], 'junk', ['id' => '0123456789ab', 'name' => '']],
        'entries' => [['id' => '0123456789ab', 'title' => 'Fine', 'category' => 'abcdefabcdef', 'extra' => 'dropped'], ['id' => '0123456789ab', 'title' => 'Same id'], ['id' => 'aaaaaaaaaaaa', 'title' => ''], 'junk', ['id' => 'bbbbbbbbbbbb', 'title' => 'Lost category', 'category' => '0123456789ab']]]);
    same(['Good'], array_column($r['data']['categories'], 'name'));
    same(['Fine', 'Lost category'], array_column($r['data']['entries'], 'title'));
    same('abcdefabcdef', $r['data']['entries'][0]['category']);
    same(null, $r['data']['entries'][1]['category']);
    same(['id', 'title', 'username', 'password', 'url', 'notes', 'category', 'created', 'updated'], array_keys($r['data']['entries'][0]));
    // Something else saved under this name: not ours.
    Vault::Seal($red, hex2bin($key), Store::APP, Store::NAME, 'Passwords', '{"format":"something else"}');
    rejected(fn() => Store::Load($red, $key), "in a form this xe-vault reads");
    // A changed byte in the item on the drive.
    Store::Save($red, $key, ['categories' => [], 'entries' => [['id' => '0123456789ab', 'title' => 'Fine']]]);
    $file = "$red/xe-vault/" . Store::APP . '/passwords.xev';
    $lines = explode("\n", (string)file_get_contents($file));
    $box = base64_decode($lines[3]);
    $box[5] = chr(ord($box[5]) ^ 1);
    $lines[3] = base64_encode($box);
    file_put_contents($file, implode("\n", $lines));
    rejected(fn() => Store::Load($red, $key), 'damaged');
});

test('the password changes, the key does not; two drives are two vaults', function () {
    [$red, $blue] = drives();
    $key = Store::Unlock($red, PW, true)['key'];
    Store::PutEntry($red, $key, ['title' => 'On red']);
    rejected(fn() => Store::ChangePassword($red, 'wrong horse battery staple', 'a new long password'), "doesn't open");
    rejected(fn() => Store::ChangePassword($red, PW, 'short'), 'at least');
    Store::ChangePassword($red, PW, 'a new long password');
    rejected(fn() => Store::Unlock($red, PW), "doesn't open");
    same($key, Store::Unlock($red, 'a new long password')['key'], 'the same key: the page can keep it');
    same(['On red'], array_column(Store::Load($red, $key)['data']['entries'], 'title'));
    $blueKey = Store::Unlock($blue, PW, true)['key'];
    ok($blueKey !== $key);
    same([], Store::Load($blue, $blueKey)['data']['entries']);
    Store::PutEntry($blue, $blueKey, ['title' => 'On blue']);
    rejected(fn() => Store::Load($blue, $key), 'damaged, or from another vault');
    same(['On blue'], array_column(Store::Load($blue, $blueKey)['data']['entries'], 'title'));
});

test('the routes on php -S: the header, unlocking, saving, the drive list', function () use ($tmp) {
    $fake = "$tmp/http";
    mkdir("$fake/run/media/you/stick", 0700, true);
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(stream_socket_get_name($sock, false), strrpos(stream_socket_get_name($sock, false), ':') + 1);
    fclose($sock);
    $proc = proc_open(['php', '-S', "127.0.0.1:$port", '-t', 'public'], [1 => ['file', "$tmp/server.log", 'a'], 2 => ['file', "$tmp/server.log", 'a']], $pipes,
        dirname(__DIR__), ['XEVAULT_DRIVES' => $fake, 'PATH' => getenv('PATH')]);
    ok(is_resource($proc), 'php -S started');
    try
    {
        for ($i = 0; $i < 100; $i++)
        {
            usleep(50_000);
            if (@fsockopen('127.0.0.1', $port, $c, $m, 0.2))
                break;
        }
        $call = function (string $method, string $path, ?array $body = null, array $headers = ["X-Xe-Vault: 1"]) use ($port): array {
            $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", array_merge($headers, ['Content-Type: application/json'])), 'content' => $body === null ? '' : json_encode($body), 'ignore_errors' => true, 'timeout' => 30]]);
            $text = file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
            preg_match('~ (\d{3}) ~', $http_response_header[0] ?? '', $m);
            return [(int)($m[1] ?? 0), json_decode((string)$text, true)];
        };
        [$status, $d] = $call('GET', '/api/drives');
        same(200, $status);
        same(['stick'], array_column($d['drives'], 'name'));
        same(10, $d['min_password']);
        same(false, $d['desktop']);
        $stick = $d['drives'][0]['path'];
        [$status, $d] = $call('POST', '/api/unlock', ['drive' => $stick, 'password' => PW], []);
        same(403, $status, 'a POST without the header');
        [$status, $d] = $call('POST', '/api/unlock', ['drive' => $stick, 'password' => PW, 'create' => true, 'password2' => 'other']);
        same(422, $status);
        same("The two passwords aren't the same.", $d['error']);
        [$status, $d] = $call('POST', '/api/unlock', ['drive' => $stick, 'password' => PW, 'create' => true, 'password2' => PW]);
        same(200, $status, json_encode($d));
        $key = $d['key'];
        same([], $d['data']['entries']);
        [$status, $d] = $call('POST', '/api/unlock', ['drive' => $stick, 'password' => 'wrong wrong wrong']);
        same(422, $status);
        ok(str_contains($d['error'], "doesn't open"));
        [$status, $d] = $call('POST', '/api/categories/save', ['drive' => $stick, 'key' => $key, 'category' => ['name' => 'Work']]);
        same(200, $status, json_encode($d));
        $work = $d['id'];
        [$status, $d] = $call('POST', '/api/entries/save', ['drive' => $stick, 'key' => $key, 'entry' => ['title' => 'Jira', 'username' => 'me', 'password' => 'secret', 'category' => $work]]);
        same(200, $status, json_encode($d));
        same('Jira', $d['data']['entries'][0]['title']);
        same($work, $d['data']['entries'][0]['category']);
        [$status, $d] = $call('POST', '/api/entries/save', ['drive' => $stick, 'key' => $key, 'entry' => ['title' => '']]);
        same(422, $status);
        [$status, $d] = $call('POST', '/api/load', ['drive' => $stick, 'key' => $key]);
        same(200, $status);
        same(1, count($d['data']['entries']));
        [$status, $d] = $call('POST', '/api/load', ['drive' => $stick, 'key' => 'bad']);
        same(422, $status);
        [$status, $d] = $call('POST', '/api/load', ['drive' => '/nowhere', 'key' => $key]);
        same(404, $status, 'a drive that is not plugged in');
        [$status, $d] = $call('GET', '/api/drives');
        same(true, $d['drives'][0]['passwords']);
        [$status, $d] = $call('POST', '/api/password', ['drive' => $stick, 'old' => PW, 'new' => 'another long password', 'new2' => 'another long password']);
        same(200, $status, json_encode($d));
        [$status, $d] = $call('POST', '/api/unlock', ['drive' => $stick, 'password' => 'another long password']);
        same($key, $d['key']);
        [$status, $d] = $call('POST', '/api/entries/delete', ['drive' => $stick, 'key' => $key, 'id' => $d['data']['entries'][0]['id']]);
        same([], $d['data']['entries']);
        [$status, $d] = $call('POST', '/api/categories/delete', ['drive' => $stick, 'key' => $key, 'id' => $work]);
        same([], $d['data']['categories']);
        [$status] = $call('POST', '/api/nothing', []);
        same(404, $status);
        [$status] = $call('GET', '/api/nothing');
        same(404, $status);
        if (is_file(dirname(__DIR__) . '/build/index.php'))
        {
            $ctx = stream_context_create(['http' => ['ignore_errors' => true]]);
            $page = file_get_contents("http://127.0.0.1:$port/", false, $ctx);
            ok(str_contains($page, 'data-unlock'), 'the page');
            ok((bool)array_filter($http_response_header, fn($l) => str_starts_with($l, 'Content-Security-Policy:')), 'with a CSP');
            ok(str_contains((string)file_get_contents("http://127.0.0.1:$port/js/vault.js", false, $ctx), 'xe-vault'), 'the files in public/');
        }
    }
    finally
    {
        proc_terminate($proc);
        proc_close($proc);
    }
});

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
