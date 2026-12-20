<?php

/*
 * xe-vault's front controller. The page (drawn by js/vault.js) talks to /api; everything else is a file in public/.
 *
 *   GET  /                      the page
 *   GET  /api/drives            {drives: [{path, name, writable, vault, passwords, saved}], min_password, desktop}
 *   POST /api/unlock            {drive, password, create?}   → {key, data, saved}: the vault key (hex) for the page to
 *                               hold in memory, and the passwords (a new vault with `create`)
 *   POST /api/load              {drive, key}                 → {data, saved}
 *   POST /api/entries/save      {drive, key, entry: {id?, title, username, password, url, notes, category}} → {data, saved, id}
 *   POST /api/entries/delete    {drive, key, id}             → {data, saved}
 *   POST /api/categories/save   {drive, key, category: {id?, name}} → {data, saved, id}
 *   POST /api/categories/delete {drive, key, id}             → {data, saved} (its passwords stay, uncategorised)
 *   POST /api/password          {drive, old, new}            → {ok} (the vault's password; the key stays)
 *   POST /api/files/add         {drive, key, category?, path}: a file on this computer the person chose (the desktop's
 *                               file dialog), or, as application/octet-stream, one JSON line {drive, key, name, type,
 *                               category} + "\n" + the bytes (a browser's file input or a drop) → {data, saved, id}
 *   POST /api/files/save        {drive, key, file: {id, name, notes, category}} → {data, saved, id}
 *   POST /api/files/delete      {drive, key, id}             → {data, saved}
 *   POST /api/files/get         {drive, key, id}             → the file's bytes (an attachment: a browser's download)
 *   POST /api/files/export      {drive, key, id, path}       → {path, bytes}: written where the person chose (the desktop)
 *   POST /api/copy              {drive, key, to, password, create?, password2?} → {to, passwords, files, bytes, removed}:
 *                               a backup onto another drive's vault (made there with `create`)
 *   POSTs need header X-Xe-Vault: 1 and a local Host. Answers are JSON; errors {error: message}.
 *
 * Nothing is kept on this computer: the vault key lives in the page's memory while it's unlocked and comes with each
 * request; the passwords and files live on the drive. A file on its way in is read from the request body or from the
 * path given, never through PHP's upload temp files, so it isn't written here on the way; one leaves only to the path
 * (or download) the person asked for. Outside phpxe-desktop (php -S, for working on the page), XEVAULT_DRIVES=<folder>
 * makes each folder in <folder>/run/media/you/ a plugged-in drive.
 */

use Acidtumbleweed\Phpxe\Assembly\AssemblyLoader;
use Acidtumbleweed\Phpxe\Assembly\Pipeline\Import\PhpImporter;
use Phpxe\Desktop\Desktop;
use XeAgent\Vault;
use XeVault\Store;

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

function body(int $max = 200_000): array
{
    $text = (string)file_get_contents('php://input', false, null, 0, $max + 1);
    if (strlen($text) > $max)
        json_out(['error' => 'The request is too big.'], 413);
    $data = json_decode($text, true);
    return is_array($data) ? $data : [];
}

/** A file coming in as one JSON line + "\n" + its bytes: [the line's fields, the bytes]. */
function file_body(): array
{
    $text = (string)file_get_contents('php://input', false, null, 0, Store::MAX_FILE + 4096);
    $nl = strpos($text, "\n");
    $head = $nl === false ? null : json_decode(substr($text, 0, $nl), true);
    if (!is_array($head))
        json_out(['error' => 'The file didn\'t arrive in a form xe-vault reads.'], 422);
    $bytes = substr($text, $nl + 1);
    sodium_memzero($text);
    return [$head, $bytes];
}

/** The bytes of a file as an attachment (the browser saves it as a download), then nothing more. */
function file_out(string $name, string $type, string $data): never
{
    http_response_code(200);
    header('Content-Type: ' . (preg_match('~^[\w.+-]+/[\w.+-]+$~', $type) ? $type : 'application/octet-stream'));
    header('Content-Length: ' . strlen($data));
    header('Content-Disposition: attachment; filename="' . preg_replace('~[^\w. -]~', '_', $name) . '"; filename*=UTF-8\'\'' . rawurlencode($name));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo $data;
    exit;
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
        json_out(['drives' => Store::Drives(), 'min_password' => Vault::MIN_PASSWORD, 'desktop' => $desktop, 'max_file' => Store::MAX_FILE]);
    if (str_starts_with($path, '/api/'))
        json_out(['error' => 'No such thing.'], 404);
    if ($path !== '/')
        json_out(['error' => 'No such thing.'], 404);
    if (!is_file(dirname(__DIR__) . '/build/index.php'))
    {
        http_response_code(500);
        echo 'Run composer build first.';
        exit;
    }
    header('Cache-Control: no-store');
    header('Content-Security-Policy: default-src \'self\'; img-src \'self\' data:; style-src \'self\'; script-src \'self\'; connect-src \'self\'; form-action \'none\'; frame-ancestors \'none\'');
    header('Referrer-Policy: no-referrer');
    (new AssemblyLoader(dirname(__DIR__) . '/build', new PhpImporter()))->Context('index')->Execute();
    exit;
}

if ($method === 'POST' && str_starts_with($path, '/api/'))
{
    $host = preg_replace('~:\d+$~', '', strtolower($_SERVER['HTTP_HOST'] ?? ''));
    if (($_SERVER['HTTP_X_XE_VAULT'] ?? '') !== '1' || !in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true))
        json_out(['error' => 'Not from xe-vault.'], 403);
    $raw = str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/octet-stream');
    $bytes = '';
    if ($raw && $path === '/api/files/add')
        [$b, $bytes] = file_body();
    else
        $b = body();
    $drive = (string)($b['drive'] ?? '');
    $key = (string)($b['key'] ?? '');
    try
    {
        switch ($path)
        {
            case '/api/unlock':
                $password = (string)($b['password'] ?? '');
                if (!empty($b['create']) && $password !== (string)($b['password2'] ?? ''))
                    throw new \InvalidArgumentException('The two passwords aren\'t the same.');
                json_out(Store::Unlock($drive, $password, !empty($b['create'])));
            case '/api/load':
                json_out(Store::Load($drive, $key));
            case '/api/entries/save':
                json_out(Store::PutEntry($drive, $key, is_array($b['entry'] ?? null) ? $b['entry'] : []));
            case '/api/entries/delete':
                json_out(Store::DeleteEntry($drive, $key, (string)($b['id'] ?? '')));
            case '/api/categories/save':
                json_out(Store::PutCategory($drive, $key, is_array($b['category'] ?? null) ? $b['category'] : []));
            case '/api/categories/delete':
                json_out(Store::DeleteCategory($drive, $key, (string)($b['id'] ?? '')));
            case '/api/password':
                if ((string)($b['new'] ?? '') !== (string)($b['new2'] ?? ''))
                    throw new \InvalidArgumentException('The two new passwords aren\'t the same.');
                Store::ChangePassword($drive, (string)($b['old'] ?? ''), (string)($b['new'] ?? ''));
                json_out(['ok' => true]);
            case '/api/files/add':
                if ($raw)
                    json_out(Store::AddFile($drive, $key, (string)($b['name'] ?? ''), (string)($b['type'] ?? ''), $bytes, $b['category'] ?? null));
                // A file on this computer, chosen in the desktop's file dialog: read here, nothing of it written here.
                $from = (string)($b['path'] ?? '');
                if ($from === '' || !is_file($from))
                    throw new \InvalidArgumentException('There\'s no such file.');
                if ((int)filesize($from) > Store::MAX_FILE)
                    throw new \InvalidArgumentException('A file can be ' . (Vault::MAX_ITEM >> 20) . ' MB at most; ' . basename($from) . ' is ' . Store::Size((int)filesize($from)) . '.');
                $bytes = @file_get_contents($from);
                if ($bytes === false)
                    throw new \InvalidArgumentException(basename($from) . ' can\'t be read.');
                json_out(Store::AddFile($drive, $key, basename($from), '', $bytes, $b['category'] ?? null));
            case '/api/files/save':
                json_out(Store::PutFile($drive, $key, is_array($b['file'] ?? null) ? $b['file'] : []));
            case '/api/files/delete':
                json_out(Store::DeleteFile($drive, $key, (string)($b['id'] ?? '')));
            case '/api/files/get':
                $f = Store::GetFile($drive, $key, (string)($b['id'] ?? ''));
                file_out($f['file']['name'], $f['file']['type'], $f['data']);
            case '/api/files/export':
                json_out(Store::ExportFile($drive, $key, (string)($b['id'] ?? ''), (string)($b['path'] ?? '')));
            case '/api/copy':
                if (!empty($b['create']) && (string)($b['password'] ?? '') !== (string)($b['password2'] ?? ''))
                    throw new \InvalidArgumentException('The two passwords aren\'t the same.');
                json_out(Store::CopyTo($drive, $key, (string)($b['to'] ?? ''), (string)($b['password'] ?? ''), !empty($b['create'])));
        }
        json_out(['error' => 'No such thing.'], 404);
    }
    catch (\InvalidArgumentException $e)
    {
        // A drive that isn't plugged in, a missing title or name, a file too big, a bad key.
        json_out(['error' => $e->getMessage()], str_contains($e->getMessage(), 'plugged in') ? 404 : 422);
    }
    catch (\RuntimeException $e)
    {
        // The vault's answers: a wrong password, a full or read-only drive, a damaged file.
        json_out(['error' => $e->getMessage()], 422);
    }
}

json_out(['error' => 'No such thing.'], 404);
