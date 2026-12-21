<?php

/*
 * xe-vault's PHP tests: php tests/run.php (composer test runs these, then the JavaScript ones: node --test
 * tests/js/*.test.mjs, where the page's crypto and document rules live, and where PHP and JavaScript open each other's
 * vaults). Here: the file store (src/Items.php) on fake drives (Vault::$root / $mounts, as xe-agent's own tests do),
 * then the routes on php -S. Items are made with lib/Vault.php, xe-agent's copy, Argon2id at its cheapest.
 */

use XeAgent\Clock;
use XeAgent\Vault;
use XeVault\Items;
use XeVault\Stale;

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
function rejected(callable $fn, string $words, ?string $class = null): void
{
    try
    {
        $fn();
    }
    catch (\Throwable $e)
    {
        if (stripos($e->getMessage(), $words) === false)
            throw new \RuntimeException('wrong error: ' . $e->getMessage());
        if ($class !== null && !($e instanceof $class))
            throw new \RuntimeException('wrong kind of error: ' . get_class($e));
        return;
    }
    throw new \RuntimeException("expected an error about \"$words\"");
}

/** Two fresh fake drives, red and blue, plugged in. */
function drives(): array
{
    global $tmp;
    static $n = 0;
    $n++;
    $root = "$tmp/d$n";
    foreach (['red', 'blue'] as $name)
        mkdir("$root/run/media/you/$name", 0700, true);
    Vault::$root = $root;
    Vault::$mounts = "/dev/sda1 $root/run/media/you/red vfat rw 0 0\n/dev/sdb1 $root/run/media/you/blue vfat rw 0 0\n/dev/root / ext4 rw 0 0\n";
    return ["$root/run/media/you/red", "$root/run/media/you/blue"];
}
const PW = 'correct horse battery staple';
const APP = Items::APP;
/** An item's text as xe-agent's Vault writes it, made on a scratch drive. */
function item_text(string $key, string $name, string $label, string $data, ?array $lock = null): string
{
    global $tmp;
    $scratch = "$tmp/scratch-" . bin2hex(random_bytes(3));
    mkdir($scratch);
    Vault::Seal($scratch, $key, APP, $name, $label, $data, $lock);
    $text = file_get_contents("$scratch/xe-vault/" . APP . "/$name.xev");
    exec('rm -rf ' . escapeshellarg($scratch));
    return $text;
}

test('drives: removable ones only, with the vault and what xe-vault has there', function () {
    [$red, $blue] = drives();
    $d = Items::Drives();
    same(['red', 'blue'], array_column($d, 'name'));
    same([false, false], array_column($d, 'vault'));
    same(['path', 'name', 'writable', 'vault', 'id', 'passwords', 'saved', 'files'], array_keys($d[0]));
    $key = Vault::Create($red, PW);
    $d = Items::Drives();
    same([true, false], array_column($d, 'vault'));
    same(Vault::Head($red)['id'], $d[0]['id']);
    same([false, '', 0], [$d[0]['passwords'], $d[0]['saved'], $d[0]['files']], 'a vault with nothing of xe-vault\'s yet');
    Items::Put($red, Items::NAME, item_text($key, Items::NAME, 'Passwords', '{}'), '');
    Items::Put($red, 'file-abcdefabcdef', item_text($key, 'file-abcdefabcdef', 'File', 'x'), '');
    $d = Items::Drives();
    same([true, '2026-12-20T10:00:00Z', 1], [$d[0]['passwords'], $d[0]['saved'], $d[0]['files']]);
    rejected(fn() => Vault::Drive("$red/../nothing"), 'plugged in');
});

test('the head: a new vault is made from the page\'s head, with the README; a changed one must be the same vault\'s', function () {
    [$red] = drives();
    $head = ['format' => 'xe-vault v1', 'id' => bin2hex(random_bytes(8)), 'created' => '2026-12-20T10:00:00Z',
        'kdf' => ['alg' => 'argon2id13', 'ops' => 3, 'mem' => 134217728, 'salt' => bin2hex(random_bytes(16))],
        'key' => ['nonce' => bin2hex(random_bytes(24)), 'box' => bin2hex(random_bytes(48))]];
    same(null, Items::Head($red));
    rejected(fn() => Items::PutHead($red, $head, false), 'no vault');
    rejected(fn() => Items::PutHead($red, ['format' => 'xe-vault v1'], true), 'isn\'t a vault\'s head');
    rejected(fn() => Items::PutHead($red, ['kdf' => ['mem' => 2 ** 31]] + $head, true), 'isn\'t a vault\'s head');
    rejected(fn() => Items::PutHead($red, ['key' => ['nonce' => 'zz', 'box' => 'zz']] + $head, true), 'isn\'t a vault\'s head');
    rejected(fn() => Items::PutHead($red, ['id' => 'abc'] + $head, true), 'isn\'t a vault\'s head');
    rejected(fn() => Items::PutHead($red, 'junk', true), 'isn\'t a vault\'s head');
    $written = Items::PutHead($red, ['extra' => 1, 'key' => ['box' => $head['key']['box'], 'nonce' => $head['key']['nonce']]] + $head, true, "README\n");
    same($head, $written, 'checked, in xe-agent\'s order, nothing extra');
    same($head, json_decode(file_get_contents("$red/xe-vault/vault.json"), true));
    same("README\n", file_get_contents("$red/xe-vault/README.txt"));
    same($head, Items::Head($red));
    ok(str_contains(file_get_contents("$red/xe-vault/vault.json"), "\n    \"id\""), 'pretty-printed, as xe-agent writes it');
    same($head, Vault::Head($red), 'xe-agent reads it');
    rejected(fn() => Items::PutHead($red, $head, true), 'already');
    // A new password: the same id and created, `changed` set.
    $changed = ['kdf' => ['salt' => bin2hex(random_bytes(16))] + $head['kdf'], 'key' => ['nonce' => bin2hex(random_bytes(24)), 'box' => bin2hex(random_bytes(48))], 'changed' => '2026-12-21T10:00:00Z'] + $head;
    rejected(fn() => Items::PutHead($red, ['id' => bin2hex(random_bytes(8))] + $changed, false), 'isn\'t the vault on this drive');
    rejected(fn() => Items::PutHead($red, ['created' => '2020-01-01T00:00:00Z'] + $changed, false), 'isn\'t the vault on this drive');
    rejected(fn() => Items::PutHead($red, ['changed' => 'yesterday'] + $changed, false), 'isn\'t a vault\'s head');
    $w = Items::PutHead($red, $changed, false);
    same(['format', 'id', 'created', 'kdf', 'key', 'changed'], array_keys($w));
    same($w, Items::Head($red));
    same("README\n", file_get_contents("$red/xe-vault/README.txt"), 'the README stays');
});

test('items: written as given when they have an item\'s shape, listed from their first lines, read, deleted', function () {
    [$red] = drives();
    $key = Vault::Create($red, PW);
    same([], Items::All($red));
    rejected(fn() => Items::Get($red, Items::NAME), 'no such item');
    $text = item_text($key, Items::NAME, 'Passwords', '{"format":"xe-vault v2"}');
    $meta = Items::Put($red, Items::NAME, $text, '');
    same(['name' => 'passwords', 'label' => 'Passwords', 'saved' => '2026-12-20T10:00:00Z', 'bytes' => 24, 'locked' => false], $meta);
    same($text, Items::Get($red, Items::NAME), 'byte for byte');
    same($text, file_get_contents("$red/xe-vault/" . APP . '/passwords.xev'));
    same([$meta], Items::All($red));
    same('{"format":"xe-vault v2"}', Vault::Unseal($red, $key, APP, Items::NAME)['data'], 'xe-agent opens it');
    $lock = Vault::NewItemLock('an item password');
    Items::Put($red, 'locked', item_text($key, 'locked', 'Locked', 'secret', $lock), '');
    Items::Put($red, 'file-abcdefabcdef', item_text($key, 'file-abcdefabcdef', 'File', str_repeat('x', 1000)), null);
    same(['file-abcdefabcdef', 'locked', 'passwords'], array_column(Items::All($red), 'name'), 'by name');
    same([true, 1000], [Items::All($red)[1]['locked'], Items::All($red)[0]['bytes']]);
    same(['file-abcdefabcdef'], Items::FileItems($red));
    // Not an item: refused, nothing written.
    $bad = fn(string $t) => rejected(fn() => Items::Put($red, 'bad', $t, null), 'isn\'t an item');
    $bad('hello');
    $bad(str_replace('xe-vault item v1', 'xe-vault item v2', $text));
    $bad(str_replace('"name":"passwords"', '"name":"bad"', $text) . 'x');
    $bad(rtrim($text));
    $bad(str_replace('"app":"' . APP . '"', '"app":"com.example.other"', $text));
    $bad(str_replace('"locked":false', '"locked":false,"extra":1', $text));
    $bad(str_replace('"bytes":24', '"bytes":25', $text));
    $bad(str_replace('"saved":"2026-12-20T10:00:00Z"', '"saved":"today"', $text));
    $lines = explode("\n", $text);
    $lines[2] = base64_encode(random_bytes(12));
    $bad(implode("\n", $lines));
    rejected(fn() => Items::Put($red, 'passwords', str_replace('"name":"passwords"', '"name":"bad"', $text), null), 'isn\'t an item');
    rejected(fn() => Items::Put($red, '../x', $text, null), 'name is letters');
    rejected(fn() => Items::Put($red, 'big', $text . str_repeat('x', Items::MAX_TEXT), null), 'at most');
    ok(!is_file("$red/xe-vault/" . APP . '/bad.xev'));
    // Deleted.
    Items::Delete($red, 'locked');
    same(['file-abcdefabcdef', 'passwords'], array_column(Items::All($red), 'name'));
    rejected(fn() => Items::Delete($red, 'locked'), 'no such item');
    // A damaged file on the drive isn't listed and can't be read.
    file_put_contents("$red/xe-vault/" . APP . '/passwords.xev', "junk\n");
    same(['file-abcdefabcdef'], array_column(Items::All($red), 'name'));
    rejected(fn() => Items::Get($red, Items::NAME), 'damaged');
});

test('two pages on one vault: a write that read an older document is refused as stale', function () {
    [$red] = drives();
    $key = Vault::Create($red, PW);
    $first = item_text($key, Items::NAME, 'Passwords', '{"v":1}');
    rejected(fn() => Items::Put($red, Items::NAME, $first, '2026-12-20T10:00:00Z'), 'changed since', Stale::class);
    same('2026-12-20T10:00:00Z', Items::Put($red, Items::NAME, $first, '')['saved'], 'none there, as the page read');
    Clock::$now += 60;
    $second = item_text($key, Items::NAME, 'Passwords', '{"v":2}');
    rejected(fn() => Items::Put($red, Items::NAME, $second, ''), 'changed since', Stale::class);
    same('2026-12-20T10:01:00Z', Items::Put($red, Items::NAME, $second, '2026-12-20T10:00:00Z')['saved']);
    rejected(fn() => Items::Put($red, Items::NAME, $first, '2026-12-20T10:00:00Z'), 'changed since', Stale::class);
    same($second, Items::Get($red, Items::NAME), 'the older write didn\'t go through');
    Items::Put($red, Items::NAME, $first, null);
    same($first, Items::Get($red, Items::NAME), 'null: written over whatever is there (a copy)');
    Clock::$now = strtotime('2026-12-20 10:00:00 UTC');
});

test('the routes on php -S: the header, the head, the items, stale, reading and writing files', function () use ($tmp) {
    $fake = "$tmp/http";
    mkdir("$fake/run/media/you/stick", 0700, true);
    mkdir("$fake/run/media/you/spare", 0700, true);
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
        $call = function (string $method, string $path, array|string|null $body = null, array $headers = ["X-Xe-Vault: 1"], string $type = 'application/json') use ($port): array {
            $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", array_merge($headers, ["Content-Type: $type"])), 'content' => is_array($body) ? json_encode($body) : (string)$body, 'ignore_errors' => true, 'timeout' => 30]]);
            $text = file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
            preg_match('~ (\d{3}) ~', $http_response_header[0] ?? '', $m);
            $json = json_decode((string)$text, true);
            return [(int)($m[1] ?? 0), is_array($json) ? $json : ['raw' => (string)$text, 'headers' => $http_response_header]];
        };
        $line = fn(array $line, string $bytes) => json_encode($line) . "\n" . $bytes;
        [$status, $d] = $call('GET', '/api/drives');
        same(200, $status);
        same(['spare', 'stick'], array_column($d['drives'], 'name'));
        same(false, $d['desktop']);
        $spare = $d['drives'][0]['path'];
        $stick = $d['drives'][1]['path'];
        [$status] = $call('POST', '/api/head', ['drive' => $stick], []);
        same(403, $status, 'a POST without the header');
        [$status, $d] = $call('POST', '/api/head', ['drive' => $stick]);
        same([200, null], [$status, $d['head']], 'no vault yet');
        [$status, $d] = $call('POST', '/api/head', ['drive' => '/nowhere']);
        same(404, $status, 'a drive that is not plugged in');
        // The page makes the vault: its head and the README go to the drive.
        $scratch = "$tmp/http-scratch";
        mkdir($scratch);
        $key = Vault::Create($scratch, PW);
        $head = Vault::Head($scratch);
        [$status, $d] = $call('POST', '/api/head/put', ['drive' => $stick, 'head' => $head, 'create' => true, 'readme' => "hello\n"]);
        same(200, $status, json_encode($d));
        same($head, $d['head']);
        same("hello\n", file_get_contents("$stick/xe-vault/README.txt"));
        same($key, Vault::Open($stick, PW), 'xe-agent opens the vault the page made');
        [$status, $d] = $call('POST', '/api/head/put', ['drive' => $stick, 'head' => $head, 'create' => true]);
        same(422, $status);
        ok(str_contains($d['error'], 'already'));
        [$status, $d] = $call('POST', '/api/head/put', ['drive' => $stick, 'head' => ['junk' => 1], 'create' => false]);
        same(422, $status);
        // Items: in as one JSON line + the text, out as text.
        [$status, $d] = $call('POST', '/api/items', ['drive' => $stick]);
        same([200, []], [$status, $d['items']]);
        $text = item_text($key, Items::NAME, 'Passwords', '{"format":"xe-vault v2","entries":[]}');
        [$status, $d] = $call('POST', '/api/items/put', $line(['drive' => $stick, 'name' => Items::NAME, 'was' => ''], $text), ["X-Xe-Vault: 1"], 'application/octet-stream');
        same(200, $status, json_encode($d));
        same(['passwords', '2026-12-20T10:00:00Z', 37], [$d['meta']['name'], $d['meta']['saved'], $d['meta']['bytes']]);
        [$status, $d] = $call('POST', '/api/items/put', $line(['drive' => $stick, 'name' => Items::NAME, 'was' => ''], $text), ["X-Xe-Vault: 1"], 'application/octet-stream');
        same(409, $status, 'stale: the page read none, there is one now');
        ok(str_contains($d['error'], 'changed since'));
        [$status, $d] = $call('POST', '/api/items/put', $line(['drive' => $stick, 'name' => Items::NAME, 'was' => '2026-12-20T10:00:00Z'], $text), ["X-Xe-Vault: 1"], 'application/octet-stream');
        same(200, $status);
        [$status, $d] = $call('POST', '/api/items/put', $line(['drive' => $stick, 'name' => 'bad'], 'not an item'), ["X-Xe-Vault: 1"], 'application/octet-stream');
        same(422, $status);
        [$status, $d] = $call('POST', '/api/items/put', 'no json line', ["X-Xe-Vault: 1"], 'application/octet-stream');
        same(422, $status);
        [$status, $d] = $call('POST', '/api/items/get', ['drive' => $stick, 'name' => Items::NAME]);
        same(200, $status);
        same($text, $d['raw'], 'the text as written');
        ok((bool)array_filter($d['headers'], fn($l) => str_starts_with($l, 'Content-Type: text/plain')), json_encode($d['headers']));
        [$status, $d] = $call('POST', '/api/items/get', ['drive' => $stick, 'name' => 'nothing']);
        same(422, $status);
        [$status, $d] = $call('POST', '/api/items', ['drive' => $stick]);
        same(['passwords'], array_column($d['items'], 'name'));
        [$status, $d] = $call('GET', '/api/drives');
        same([true, true, '2026-12-20T10:00:00Z'], [$d['drives'][1]['vault'], $d['drives'][1]['passwords'], $d['drives'][1]['saved']]);
        [$status, $d] = $call('POST', '/api/items/delete', ['drive' => $stick, 'name' => Items::NAME]);
        same([200, true], [$status, $d['ok']]);
        [$status, $d] = $call('POST', '/api/items/delete', ['drive' => $stick, 'name' => Items::NAME]);
        same(422, $status);
        // Files on this computer: read from the path the desktop's dialog gave, written to the path its save dialog gave.
        $bytes = "\x00\x01binary\nwith a newline\xff";
        file_put_contents("$tmp/from-disk.bin", $bytes);
        [$status, $d] = $call('POST', '/api/read', ['path' => "$tmp/from-disk.bin"]);
        same(200, $status);
        same($bytes, $d['raw']);
        [$status, $d] = $call('POST', '/api/read', ['path' => "$tmp/nothing-here"]);
        same(422, $status);
        [$status, $d] = $call('POST', '/api/write', $line(['path' => "$tmp/written.bin"], $bytes), ["X-Xe-Vault: 1"], 'application/octet-stream');
        same(200, $status, json_encode($d));
        same(["$tmp/written.bin", strlen($bytes)], [$d['path'], $d['bytes']]);
        same($bytes, file_get_contents("$tmp/written.bin"));
        [$status, $d] = $call('POST', '/api/write', $line(['path' => "$tmp/no/such/folder/x"], $bytes), ["X-Xe-Vault: 1"], 'application/octet-stream');
        same(422, $status);
        [$status] = $call('POST', '/api/nothing', []);
        same(404, $status);
        [$status] = $call('GET', '/api/nothing');
        same(404, $status);
        if (is_file(dirname(__DIR__) . '/build/index.php'))
        {
            $ctx = stream_context_create(['http' => ['ignore_errors' => true]]);
            $page = file_get_contents("http://127.0.0.1:$port/", false, $ctx);
            ok(str_contains($page, 'data-unlock'), 'the page');
            $csp = array_values(array_filter($http_response_header, fn($l) => str_starts_with($l, 'Content-Security-Policy:')));
            ok($csp && str_contains($csp[0], "'wasm-unsafe-eval'") && !str_contains($csp[0], "'unsafe-inline'"), 'a CSP that lets libsodium\'s WebAssembly run and nothing inline: ' . json_encode($csp));
            ok(str_contains((string)file_get_contents("http://127.0.0.1:$port/js/vault.js", false, $ctx), 'xe-vault'), 'the files in public/');
            ok(str_contains((string)file_get_contents("http://127.0.0.1:$port/vendor/sodium.js", false, $ctx), 'libsodium-sumo.js'), 'libsodium, served');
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
