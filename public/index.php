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
use XeVault\Http;
use XeVault\Items;
use XeVault\Stale;

require __DIR__ . '/../vendor/autoload.php';

$desktop = Desktop::IsDesktop();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

// php -S with this file as its router (phpxe-desktop's own router serves public/ before it gets here): the files are PHP's to serve.
if (PHP_SAPI === 'cli-server' && $path !== '/' && !str_ends_with($path, '.php') && is_file(__DIR__ . $path))
    return false;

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
        Http::JsonOut(['drives' => Items::Drives(), 'desktop' => $desktop]);
    if ($path !== '/')
        Http::JsonOut(['error' => 'No such thing.'], 404);
    if (!is_file(dirname(__DIR__) . '/build/index.php'))
    {
        http_response_code(500);
        echo 'Run composer build first.';
        exit;
    }
    header('Cache-Control: no-store');
    // 'wasm-unsafe-eval' lets libsodium's WebAssembly (public/vendor) compile; nothing inline, nothing from elsewhere.
    // connect-src: this PHP, and the web server the person syncs the drive with (https; http on this computer, for one being worked on).
    header('Content-Security-Policy: default-src \'self\'; img-src \'self\' data:; style-src \'self\'; script-src \'self\' \'wasm-unsafe-eval\'; connect-src \'self\' https: http://127.0.0.1:* http://localhost:*; form-action \'none\'; frame-ancestors \'none\'');
    header('Referrer-Policy: no-referrer');
    (new AssemblyLoader(dirname(__DIR__) . '/build', new PhpImporter()))->Context('index')->Execute();
    exit;
}

if ($method === 'POST' && str_starts_with($path, '/api/'))
{
    $host = preg_replace('~:\d+$~', '', strtolower($_SERVER['HTTP_HOST'] ?? ''));
    if (!Http::FromPage() || !in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true))
        Http::JsonOut(['error' => 'Not from xe-vault.'], 403);
    $bytes = '';
    if ($path === '/api/items/put')
        [$b, $bytes] = Http::LineBody(Items::MAX_TEXT + 4096);
    elseif ($path === '/api/write')
        [$b, $bytes] = Http::LineBody(Vault::MAX_ITEM + 4096);
    else
        $b = Http::Body();
    try
    {
        switch ($path)
        {
            case '/api/head':
                Http::JsonOut(['head' => Items::Head(Vault::Drive((string)($b['drive'] ?? '')))]);
            case '/api/head/put':
                Http::JsonOut(['head' => Items::PutHead(Vault::Drive((string)($b['drive'] ?? '')), $b['head'] ?? null, !empty($b['create']), substr((string)($b['readme'] ?? ''), 0, 10_000))]);
            case '/api/items':
                Http::JsonOut(['items' => Items::All(Vault::Drive((string)($b['drive'] ?? '')))]);
            case '/api/items/get':
                Http::RawOut(Items::Get(Vault::Drive((string)($b['drive'] ?? '')), (string)($b['name'] ?? '')), 'text/plain; charset=utf-8');
            case '/api/items/put':
                $was = $b['was'] ?? null;
                Http::JsonOut(['meta' => Items::Put(Vault::Drive((string)($b['drive'] ?? '')), (string)($b['name'] ?? ''), $bytes, is_string($was) ? $was : null)]);
            case '/api/items/delete':
                Items::Delete(Vault::Drive((string)($b['drive'] ?? '')), (string)($b['name'] ?? ''));
                Http::JsonOut(['ok' => true]);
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
                Http::RawOut($data);
            case '/api/write':
                $to = (string)($b['path'] ?? '');
                if ($to === '' || is_dir($to) || !is_dir(dirname($to)))
                    throw new \InvalidArgumentException('Choose where to save the copy.');
                if (@file_put_contents($to, $bytes) !== strlen($bytes))
                {
                    @unlink($to);
                    throw new \RuntimeException("It couldn't be written to $to (is the folder writable, or the disk full?).");
                }
                Http::JsonOut(['path' => $to, 'bytes' => strlen($bytes)]);
        }
        Http::JsonOut(['error' => 'No such thing.'], 404);
    }
    catch (Stale $e)
    {
        Http::JsonOut(['error' => $e->getMessage()], 409);
    }
    catch (\InvalidArgumentException $e)
    {
        // A drive that isn't plugged in, a bad name, something that isn't an item.
        Http::JsonOut(['error' => $e->getMessage()], str_contains($e->getMessage(), 'plugged in') ? 404 : 422);
    }
    catch (\RuntimeException $e)
    {
        // A vault there already or not there, a full or read-only drive, a damaged file.
        Http::JsonOut(['error' => $e->getMessage()], 422);
    }
}

Http::JsonOut(['error' => 'No such thing.'], 404);
