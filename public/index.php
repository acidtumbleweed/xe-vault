<?php

/*
 * xe-vault's front controller: the file store behind the page. The page (public/js/vault.js, with format.js and
 * document.js) does every bit of the crypto itself and talks to /api for files only; everything else is a file in
 * public/. PHP never sees a password, a key or anything that's inside an item.
 *
 *   GET  /                    the page
 *   GET  /api/drives          {drives: [{path, name, writable, vault, id, passwords, saved, files}], desktop}
 *   POST /api/head            {drive}                        → {head}: vault.json (null when the drive has no vault)
 *   POST /api/head/put        {drive, head, create, readme}  → {head}: a new vault (`create`: README.txt goes beside it),
 *                             or the same vault's head locked with a new password
 *   POST /api/items           {drive}                        → {items: [{name, label, saved, bytes, locked}]}: the facts
 *   POST /api/items/get       {drive, name}                  → the item's text (text/plain)
 *   POST /api/items/put       application/octet-stream: one JSON line {drive, name, was} + "\n" + the item's text
 *                             → {meta}; 409 {error} when the item's `saved` isn't `was` (the page reads the vault again)
 *   POST /api/items/delete    {drive, name}                  → {ok}
 *   POST /api/read            {path}                         → the bytes of a file on this computer the person chose in
 *                             the desktop's file dialog (nothing of it is written here)
 *   POST /api/write           application/octet-stream: one JSON line {path} + "\n" + the bytes → {path, bytes}: written
 *                             where the person chose in the desktop's save dialog (the one way bytes leave in the clear)
 *   POSTs need header X-Xe-Vault: 1 and a local Host. Answers are JSON unless said; errors {error: message}.
 *
 * Nothing is kept on this computer: the vault key lives in the page's memory while it's unlocked; the sealed items
 * live on the drive. Outside phpxe-desktop (php -S, for working on the page), XEVAULT_DRIVES=<folder> makes each
 * folder in <folder>/run/media/you/ a plugged-in drive.
 */

use Acidtumbleweed\Phpxe\Assembly\AssemblyLoader;
use Acidtumbleweed\Phpxe\Assembly\Pipeline\Import\PhpImporter;
use Phpxe\Desktop\Desktop;
use XeAgent\Vault;
use XeVault\Items;
use XeVault\Stale;

require __DIR__ . '/../vendor/autoload.php';

$desktop = Desktop::IsDesktop();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

// php -S with this file as its router (phpxe-desktop's own router serves public/ before it gets here): the files are PHP's to serve.
if (PHP_SAPI === 'cli-server' && $path !== '/' && !str_ends_with($path, '.php') && is_file(__DIR__ . $path))
    return false;

function json_out(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Bytes as they are (an item's text, a file's), then nothing more. */
function raw_out(string $data, string $type = 'application/octet-stream'): never
{
    http_response_code(200);
    header("Content-Type: $type");
    header('Content-Length: ' . strlen($data));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo $data;
    exit;
}

function body(int $max = 200_000): array
{
    $text = (string)file_get_contents('php://input', false, null, 0, $max + 1);
    if (strlen($text) > $max)
        json_out(['error' => 'The request is too big.'], 413);
    $data = json_decode($text, true);
    return is_array($data) ? $data : [];
}

/** A body of one JSON line + "\n" + bytes: [the line's fields, the bytes]. */
function line_body(int $max): array
{
    $text = (string)file_get_contents('php://input', false, null, 0, $max + 1);
    if (strlen($text) > $max)
        json_out(['error' => 'The request is too big.'], 413);
    $nl = strpos($text, "\n");
    $head = $nl === false ? null : json_decode(substr($text, 0, $nl), true);
    if (!is_array($head))
        json_out(['error' => 'The request didn\'t arrive in a form xe-vault reads.'], 422);
    $bytes = substr($text, $nl + 1);
    sodium_memzero($text);
    return [$head, $bytes];
}

// Trying it without a drive: XEVAULT_DRIVES=<folder> (outside phpxe-desktop only) = each folder in it is a plugged-in drive.
if (!$desktop && ($fake = getenv('XEVAULT_DRIVES')) && is_dir($fake))
{
    @mkdir("$fake/run/media/you", 0700, true);
    Vault::$root = $fake;
    Vault::$mounts = implode("\n", array_map(fn($d) => "/dev/fake $d vfat rw 0 0", glob("$fake/run/media/you/*", GLOB_ONLYDIR) ?: []));
}

if ($method === 'GET')
{
    if ($path === '/api/drives')
        json_out(['drives' => Items::Drives(), 'desktop' => $desktop]);
    if ($path !== '/')
        json_out(['error' => 'No such thing.'], 404);
    if (!is_file(dirname(__DIR__) . '/build/index.php'))
    {
        http_response_code(500);
        echo 'Run composer build first.';
        exit;
    }
    header('Cache-Control: no-store');
    // 'wasm-unsafe-eval' lets libsodium's WebAssembly (public/vendor) compile; nothing inline, nothing from elsewhere.
    header('Content-Security-Policy: default-src \'self\'; img-src \'self\' data:; style-src \'self\'; script-src \'self\' \'wasm-unsafe-eval\'; connect-src \'self\'; form-action \'none\'; frame-ancestors \'none\'');
    header('Referrer-Policy: no-referrer');
    (new AssemblyLoader(dirname(__DIR__) . '/build', new PhpImporter()))->Context('index')->Execute();
    exit;
}

if ($method === 'POST' && str_starts_with($path, '/api/'))
{
    $host = preg_replace('~:\d+$~', '', strtolower($_SERVER['HTTP_HOST'] ?? ''));
    if (($_SERVER['HTTP_X_XE_VAULT'] ?? '') !== '1' || !in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true))
        json_out(['error' => 'Not from xe-vault.'], 403);
    $bytes = '';
    if ($path === '/api/items/put')
        [$b, $bytes] = line_body(Items::MAX_TEXT + 4096);
    elseif ($path === '/api/write')
        [$b, $bytes] = line_body(Vault::MAX_ITEM + 4096);
    else
        $b = body();
    try
    {
        switch ($path)
        {
            case '/api/head':
                json_out(['head' => Items::Head(Vault::Drive((string)($b['drive'] ?? '')))]);
            case '/api/head/put':
                json_out(['head' => Items::PutHead(Vault::Drive((string)($b['drive'] ?? '')), $b['head'] ?? null, !empty($b['create']), substr((string)($b['readme'] ?? ''), 0, 10_000))]);
            case '/api/items':
                json_out(['items' => Items::All(Vault::Drive((string)($b['drive'] ?? '')))]);
            case '/api/items/get':
                raw_out(Items::Get(Vault::Drive((string)($b['drive'] ?? '')), (string)($b['name'] ?? '')), 'text/plain; charset=utf-8');
            case '/api/items/put':
                $was = $b['was'] ?? null;
                json_out(['meta' => Items::Put(Vault::Drive((string)($b['drive'] ?? '')), (string)($b['name'] ?? ''), $bytes, is_string($was) ? $was : null)]);
            case '/api/items/delete':
                Items::Delete(Vault::Drive((string)($b['drive'] ?? '')), (string)($b['name'] ?? ''));
                json_out(['ok' => true]);
            case '/api/read':
                // A file on this computer, chosen in the desktop's file dialog: read here, nothing of it written here.
                $from = (string)($b['path'] ?? '');
                if ($from === '' || !is_file($from))
                    throw new \InvalidArgumentException('There\'s no such file.');
                if ((int)filesize($from) > Vault::MAX_ITEM)
                    throw new \InvalidArgumentException('A file can be ' . (Vault::MAX_ITEM >> 20) . ' MB at most; ' . basename($from) . ' is ' . round(filesize($from) / 1048576, 1) . ' MB.');
                $data = @file_get_contents($from);
                if ($data === false)
                    throw new \InvalidArgumentException(basename($from) . ' can\'t be read.');
                raw_out($data);
            case '/api/write':
                $to = (string)($b['path'] ?? '');
                if ($to === '' || is_dir($to) || !is_dir(dirname($to)))
                    throw new \InvalidArgumentException('Choose where to save the copy.');
                if (@file_put_contents($to, $bytes) !== strlen($bytes))
                {
                    @unlink($to);
                    throw new \RuntimeException("It couldn't be written to $to (is the folder writable, or the disk full?).");
                }
                json_out(['path' => $to, 'bytes' => strlen($bytes)]);
        }
        json_out(['error' => 'No such thing.'], 404);
    }
    catch (Stale $e)
    {
        json_out(['error' => $e->getMessage()], 409);
    }
    catch (\InvalidArgumentException $e)
    {
        // A drive that isn't plugged in, a bad name, something that isn't an item.
        json_out(['error' => $e->getMessage()], str_contains($e->getMessage(), 'plugged in') ? 404 : 422);
    }
    catch (\RuntimeException $e)
    {
        // A vault there already or not there, a full or read-only drive, a damaged file.
        json_out(['error' => $e->getMessage()], 422);
    }
}

json_out(['error' => 'No such thing.'], 404);
