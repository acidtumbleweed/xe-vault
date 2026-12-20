<?php

namespace XeVault;

use XeAgent\Clock;
use XeAgent\Vault;

/**
 * What xe-vault keeps in the drive vault (xe-agent's `Vault`: lib/Vault.php), under its folder `xe-vault/<APP>/`:
 *
 *   passwords.xev   ONE item, label "Passwords", holding the whole JSON document encrypted: {format, categories: [{id,
 *                   name}], entries: [{id, title, username, password, url, notes, category, created, updated}], files:
 *                   [{id, name, size, type, notes, category, added, updated}]}
 *   file-<id>.xev   one item per file put in, label "File": a JSON line {format, name, type, size}, a newline, the bytes
 *
 * One item for all the passwords rather than one per password, and a plain label on every item, because an item's
 * clear facts (its label, date and size) can be read without the password: this way nothing on the drive says what
 * accounts there are or what the files are called, only that there are passwords, and files of some sizes.
 *
 * Every change is a read-modify-write of the document with the vault key the page holds in memory after unlocking (it
 * never touches this computer's disk): Load, change, Save (a temp file, then renamed: never a half-written vault). The
 * methods return the whole document after the change, so the page shows what the drive holds. A file's bytes go on the
 * drive first and into the document after; Load() puts the two in step again if a change was cut short between them.
 */
final class Store
{
    /** The app's folder in the vault (xe-agent names an app's folder by its id). */
    public const APP = 'com.acidtumbleweed.xevault';
    public const NAME = 'passwords';
    public const LABEL = 'Passwords';
    /** The document's format as written now; READS has every one this xe-vault opens (v1 had no files). */
    public const FORMAT = 'xe-vault v2';
    public const READS = ['xe-vault passwords v1', 'xe-vault v2'];
    public const FILE_LABEL = 'File';
    public const FILE_FORMAT = 'xe-vault file v1';
    public const LIMITS = ['title' => 120, 'username' => 200, 'password' => 1000, 'url' => 1000, 'notes' => 5000, 'name' => 60,
        'filename' => 255, 'type' => 100, 'filenotes' => 2000];
    public const MAX_ENTRIES = 20000;
    public const MAX_CATEGORIES = 500;
    public const MAX_FILES = 2000;
    /** A file's bytes at most: the vault's item limit, less the header line. */
    public const MAX_FILE = Vault::MAX_ITEM - 1024;
    /** Types by extension, for a file whose type nothing says (fileinfo isn't among the extensions the app asks for). */
    private const TYPES = ['txt' => 'text/plain', 'md' => 'text/markdown', 'csv' => 'text/csv', 'json' => 'application/json', 'xml' => 'application/xml',
        'html' => 'text/html', 'pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'heic' => 'image/heic', 'zip' => 'application/zip', 'gz' => 'application/gzip',
        '7z' => 'application/x-7z-compressed', 'tar' => 'application/x-tar', 'mp3' => 'audio/mpeg', 'ogg' => 'audio/ogg', 'wav' => 'audio/wav',
        'mp4' => 'video/mp4', 'mkv' => 'video/x-matroska', 'webm' => 'video/webm', 'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'odt' => 'application/vnd.oasis.opendocument.text',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet', 'kdbx' => 'application/x-keepass2', 'pem' => 'application/x-pem-file',
        'asc' => 'application/pgp-keys', 'gpg' => 'application/pgp-encrypted'];

    // region drives

    /**
     * The drives plugged in, and on each vault whether xe-vault has saved there:
     * [{path, name, writable, vault, passwords (the document is there), saved, files (file items on it)}].
     */
    public static function Drives(): array
    {
        return array_map(function (array $d) {
            $item = null;
            if ($d['vault'])
                try { $item = Vault::Meta($d['path'], self::APP, self::NAME); } catch (\Throwable) { }
            return ['path' => $d['path'], 'name' => $d['name'], 'writable' => $d['writable'], 'vault' => $d['vault'],
                'passwords' => $item !== null, 'saved' => $item['saved'] ?? '', 'files' => $d['vault'] ? count(self::FileItems($d['path'])) : 0];
        }, Vault::Drives());
    }

    // endregion

    // region the vault

    /**
     * Opens the vault on $drive with the password (or makes a new one there with $create) and reads the document.
     * @return array {key (hex, for the page to hold), data, saved}
     */
    public static function Unlock(string $drive, string $password, bool $create = false): array
    {
        $drive = Vault::Drive($drive);
        $key = $create ? Vault::Create($drive, $password) : Vault::Open($drive, $password);
        try
        {
            return ['key' => bin2hex($key)] + self::Load($drive, bin2hex($key));
        }
        finally
        {
            sodium_memzero($key);
        }
    }

    /**
     * The document on $drive: {data, saved} (an empty one, saved '', when the vault has none yet). The file index is
     * put in step with the file items on the drive: a line whose item is gone is dropped, an item the index doesn't
     * have (a change cut short, or an older xe-vault that dropped the index) is read back in under the name inside it.
     */
    public static function Load(string $drive, string $hexKey): array
    {
        $drive = Vault::Drive($drive);
        $key = self::Key($hexKey);
        try
        {
            if (Vault::Meta($drive, self::APP, self::NAME) === null)
                return ['data' => self::Found($drive, $key, self::Blank()), 'saved' => ''];
            $r = Vault::Unseal($drive, $key, self::APP, self::NAME);
            $data = json_decode($r['data'], true);
            sodium_memzero($r['data']);
            if (!is_array($data) || !in_array($data['format'] ?? '', self::READS, true))
                throw new \RuntimeException('The passwords on that drive aren\'t in a form this xe-vault reads (a newer xe-vault wrote them?).');
            return ['data' => self::Found($drive, $key, self::Clean($data)), 'saved' => $r['meta']['saved']];
        }
        finally
        {
            sodium_memzero($key);
        }
    }

    /** Writes the whole document to the drive. @return array {data, saved} */
    public static function Save(string $drive, string $hexKey, array $data): array
    {
        $drive = Vault::Drive($drive);
        $data = self::Clean($data);
        $key = self::Key($hexKey);
        $json = json_encode(['format' => self::FORMAT] + $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        try
        {
            $meta = Vault::Seal($drive, $key, self::APP, self::NAME, self::LABEL, $json);
        }
        finally
        {
            sodium_memzero($key);
            sodium_memzero($json);
        }
        return ['data' => $data, 'saved' => $meta['saved']];
    }

    /** The vault's password is changed; the key, and so the page's copy of it, stays the same. */
    public static function ChangePassword(string $drive, string $old, string $new): void
    {
        Vault::ChangePassword(Vault::Drive($drive), $old, $new);
    }

    /**
     * A backup: what xe-vault keeps on $from is copied into the vault on $to (opened with $toPassword, or made there
     * with it when $create) and sealed again with that vault's key. Afterwards $to holds the same as $from: a file
     * only on $to is removed. Other apps' items on $to stay as they are. The other way round is a restore.
     * @return array {to, passwords, files, bytes, removed}
     */
    public static function CopyTo(string $from, string $hexKey, string $to, string $toPassword, bool $create = false): array
    {
        $from = Vault::Drive($from);
        $to = Vault::Drive($to);
        if ($from === $to || (realpath($from) !== false && realpath($from) === realpath($to)))
            throw new \InvalidArgumentException('That\'s the same drive: pick another one to copy to.');
        $data = self::Load($from, $hexKey)['data'];
        $key = self::Key($hexKey);
        try
        {
            $toKey = $create ? Vault::Create($to, $toPassword) : Vault::Open($to, $toPassword);
        }
        catch (\Throwable $e)
        {
            sodium_memzero($key);
            throw $e;
        }
        try
        {
            $bytes = 0;
            foreach ($data['files'] as $f)
            {
                $u = self::UnsealFile($from, $key, $f['id']);
                self::SealFile($to, $toKey, $f['id'], $u['head']['name'], (string)($u['head']['type'] ?? ''), $u['data']);
                $bytes += strlen($u['data']);
                sodium_memzero($u['data']);
            }
            $ids = array_column($data['files'], 'id');
            $removed = 0;
            foreach (self::FileItems($to) as $id)
                if (!in_array($id, $ids, true))
                {
                    Vault::Delete($to, self::APP, self::ItemName($id));
                    $removed++;
                }
            self::Save($to, bin2hex($toKey), $data);
        }
        finally
        {
            sodium_memzero($key);
            sodium_memzero($toKey);
        }
        return ['to' => $to, 'passwords' => count($data['entries']), 'files' => count($data['files']), 'bytes' => $bytes, 'removed' => $removed];
    }

    // endregion

    // region entries and categories

    /** Adds an entry (no id, or an unknown one) or replaces one. @return array {data, saved, id} */
    public static function PutEntry(string $drive, string $hexKey, array $in): array
    {
        $r = self::Load($drive, $hexKey);
        $data = $r['data'];
        $id = (string)($in['id'] ?? '');
        $old = null;
        foreach ($data['entries'] as $e)
            if ($e['id'] === $id)
                $old = $e;
        $entry = self::CleanEntry($in, $old, $data['categories']);
        if ($old === null)
        {
            if (count($data['entries']) >= self::MAX_ENTRIES)
                throw new \InvalidArgumentException('The vault holds ' . self::MAX_ENTRIES . ' passwords at most.');
            $data['entries'][] = $entry;
        }
        else
            $data['entries'] = array_map(fn($e) => $e['id'] === $entry['id'] ? $entry : $e, $data['entries']);
        return self::Save($drive, $hexKey, $data) + ['id' => $entry['id']];
    }

    public static function DeleteEntry(string $drive, string $hexKey, string $id): array
    {
        $r = self::Load($drive, $hexKey);
        $data = $r['data'];
        $left = array_values(array_filter($data['entries'], fn($e) => $e['id'] !== $id));
        if (count($left) === count($data['entries']))
            throw new \InvalidArgumentException('There\'s no such password in the vault (was it deleted already?).');
        $data['entries'] = $left;
        return self::Save($drive, $hexKey, $data);
    }

    /** Adds a category (no id) or renames one. @return array {data, saved, id} */
    public static function PutCategory(string $drive, string $hexKey, array $in): array
    {
        $r = self::Load($drive, $hexKey);
        $data = $r['data'];
        $id = (string)($in['id'] ?? '');
        $name = self::Text($in['name'] ?? '', self::LIMITS['name']);
        if ($name === '')
            throw new \InvalidArgumentException('Give the category a name.');
        foreach ($data['categories'] as $c)
            if ($c['id'] !== $id && mb_strtolower($c['name']) === mb_strtolower($name))
                throw new \InvalidArgumentException("There's a category called “{$c['name']}” already.");
        $found = false;
        foreach ($data['categories'] as &$c)
            if ($c['id'] === $id)
            {
                $c['name'] = $name;
                $found = true;
            }
        unset($c);
        if (!$found)
        {
            if (count($data['categories']) >= self::MAX_CATEGORIES)
                throw new \InvalidArgumentException('That\'s enough categories (' . self::MAX_CATEGORIES . ').');
            $id = self::Id();
            $data['categories'][] = ['id' => $id, 'name' => $name];
        }
        return self::Save($drive, $hexKey, $data) + ['id' => $id];
    }

    /** Removes a category; its passwords and files stay, with no category. */
    public static function DeleteCategory(string $drive, string $hexKey, string $id): array
    {
        $r = self::Load($drive, $hexKey);
        $data = $r['data'];
        $left = array_values(array_filter($data['categories'], fn($c) => $c['id'] !== $id));
        if (count($left) === count($data['categories']))
            throw new \InvalidArgumentException('There\'s no such category.');
        $data['categories'] = $left;
        $data['entries'] = array_map(fn($e) => $e['category'] === $id ? ['category' => null] + $e : $e, $data['entries']);
        $data['files'] = array_map(fn($f) => $f['category'] === $id ? ['category' => null] + $f : $f, $data['files']);
        return self::Save($drive, $hexKey, $data);
    }

    // endregion

    // region files

    /**
     * Puts a file in: an item of its own on the drive (its name and type inside, under a plain label), then a line
     * in the document. $type may be '' (then the name's extension says). @return array {data, saved, id}
     */
    public static function AddFile(string $drive, string $hexKey, string $name, string $type, string $bytes, mixed $category = null): array
    {
        if (strlen($bytes) > self::MAX_FILE)
            throw new \InvalidArgumentException('A file can be ' . (Vault::MAX_ITEM >> 20) . ' MB at most; this one is ' . self::Size(strlen($bytes)) . '.');
        $r = self::Load($drive, $hexKey);
        $data = $r['data'];
        if (count($data['files']) >= self::MAX_FILES)
            throw new \InvalidArgumentException('The vault holds ' . self::MAX_FILES . ' files at most.');
        $id = self::Id();
        $file = self::CleanFile(['id' => $id, 'name' => $name, 'type' => $type !== '' ? $type : self::TypeOf($name), 'size' => strlen($bytes), 'category' => $category],
            null, $data['categories']);
        $key = self::Key($hexKey);
        try
        {
            self::SealFile($drive, $key, $id, $file['name'], $file['type'], $bytes);
        }
        finally
        {
            sodium_memzero($key);
        }
        $data['files'][] = $file;
        try
        {
            return self::Save($drive, $hexKey, $data) + ['id' => $id];
        }
        catch (\Throwable $e)
        {
            try { Vault::Delete($drive, self::APP, self::ItemName($id)); } catch (\Throwable) { }
            throw $e;
        }
    }

    /** Changes what the document says of a file (name, notes, category); the bytes stay. @return array {data, saved, id} */
    public static function PutFile(string $drive, string $hexKey, array $in): array
    {
        $r = self::Load($drive, $hexKey);
        $data = $r['data'];
        $id = (string)($in['id'] ?? '');
        $old = self::FileLine($data, $id);
        $file = self::CleanFile($in, $old, $data['categories']);
        $data['files'] = array_map(fn($f) => $f['id'] === $id ? $file : $f, $data['files']);
        return self::Save($drive, $hexKey, $data) + ['id' => $id];
    }

    /** Takes a file out of the vault for good: its item first, then its line (the other way round, Load() would read it back in). */
    public static function DeleteFile(string $drive, string $hexKey, string $id): array
    {
        $r = self::Load($drive, $hexKey);
        $data = $r['data'];
        self::FileLine($data, $id);
        Vault::Delete(Vault::Drive($drive), self::APP, self::ItemName($id));
        $data['files'] = array_values(array_filter($data['files'], fn($f) => $f['id'] !== $id));
        return self::Save($drive, $hexKey, $data);
    }

    /** A file's bytes, with its line of the document. @return array {file, data} */
    public static function GetFile(string $drive, string $hexKey, string $id): array
    {
        $r = self::Load($drive, $hexKey);
        $file = self::FileLine($r['data'], $id);
        $key = self::Key($hexKey);
        try
        {
            $u = self::UnsealFile(Vault::Drive($drive), $key, $id);
        }
        finally
        {
            sodium_memzero($key);
        }
        return ['file' => $file, 'data' => $u['data']];
    }

    /**
     * Writes a file's bytes to $path, a place on this computer the person chose: the one way something leaves the
     * vault in the clear, and only when asked. @return array {path, bytes}
     */
    public static function ExportFile(string $drive, string $hexKey, string $id, string $path): array
    {
        if ($path === '' || is_dir($path) || !is_dir(dirname($path)))
            throw new \InvalidArgumentException('Choose where to save the copy.');
        $r = self::GetFile($drive, $hexKey, $id);
        try
        {
            if (@file_put_contents($path, $r['data']) !== strlen($r['data']))
            {
                @unlink($path);
                throw new \RuntimeException("It couldn't be written to $path (is the folder writable, or the disk full?).");
            }
        }
        finally
        {
            sodium_memzero($r['data']);
        }
        return ['path' => $path, 'bytes' => $r['file']['size']];
    }

    /** A type from a file's name, or octet-stream. */
    public static function TypeOf(string $name): string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        return self::TYPES[$ext] ?? 'application/octet-stream';
    }

    /** A size for people: 12 bytes, 3.4 KB, 1.2 MB. */
    public static function Size(int $n): string
    {
        if ($n < 1024)
            return $n . ($n === 1 ? ' byte' : ' bytes');
        if ($n < 1024 * 1024)
            return round($n / 1024, $n < 10 * 1024 ? 1 : 0) . ' KB';
        return round($n / 1048576, $n < 10 * 1048576 ? 1 : 0) . ' MB';
    }

    private static function ItemName(string $id): string
    {
        return "file-$id";
    }

    /** The ids of the file items on a drive, from their names alone (nothing is read). */
    private static function FileItems(string $drive): array
    {
        $ids = [];
        foreach (glob("$drive/" . Vault::FOLDER . '/' . self::APP . '/file-*.xev') ?: [] as $f)
            if (preg_match('~/file-([0-9a-f]{12})\.xev$~', $f, $m))
                $ids[] = $m[1];
        return $ids;
    }

    private static function SealFile(string $drive, string $key, string $id, string $name, string $type, string $bytes): array
    {
        $head = json_encode(['format' => self::FILE_FORMAT, 'name' => $name, 'type' => $type, 'size' => strlen($bytes)],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $data = "$head\n$bytes";
        try
        {
            return Vault::Seal($drive, $key, self::APP, self::ItemName($id), self::FILE_LABEL, $data);
        }
        finally
        {
            sodium_memzero($data);
        }
    }

    /** A file item opened: {meta (its clear facts), head {name, type, size}, data (the bytes)}. */
    private static function UnsealFile(string $drive, string $key, string $id): array
    {
        $r = Vault::Unseal($drive, $key, self::APP, self::ItemName($id));
        $nl = strpos($r['data'], "\n");
        $head = $nl === false ? null : json_decode(substr($r['data'], 0, $nl), true);
        if (!is_array($head) || ($head['format'] ?? '') !== self::FILE_FORMAT || !is_string($head['name'] ?? null))
        {
            sodium_memzero($r['data']);
            throw new \RuntimeException('That item isn\'t a file xe-vault put there.');
        }
        $data = substr($r['data'], $nl + 1);
        sodium_memzero($r['data']);
        return ['meta' => $r['meta'], 'head' => $head, 'data' => $data];
    }

    private static function FileLine(array $data, string $id): array
    {
        foreach ($data['files'] as $f)
            if ($f['id'] === $id)
                return $f;
        throw new \InvalidArgumentException('There\'s no such file in the vault (was it deleted already?).');
    }

    /** The file index against the file items on the drive (see Load()). */
    private static function Found(string $drive, string $key, array $data): array
    {
        $on = self::FileItems($drive);
        $data['files'] = array_values(array_filter($data['files'], fn($f) => in_array($f['id'], $on, true)));
        $known = array_column($data['files'], 'id');
        foreach ($on as $id)
            if (!in_array($id, $known, true))
                try
                {
                    $u = self::UnsealFile($drive, $key, $id);
                    sodium_memzero($u['data']);
                    $name = self::Text($u['head']['name'], self::LIMITS['filename']);
                    $data['files'][] = self::CleanFile(['id' => $id, 'name' => $name !== '' ? $name : "file-$id", 'type' => $u['head']['type'] ?? '',
                        'size' => $u['head']['size'] ?? 0, 'added' => $u['meta']['saved'], 'updated' => $u['meta']['saved']], null, $data['categories']);
                }
                catch (\Exception)
                {
                    // Not a file of ours (damaged, or sealed by another vault): left alone, as xe-agent's window can show it.
                }
        return $data;
    }

    // endregion

    // region the document

    public static function Blank(): array
    {
        return ['categories' => [], 'entries' => [], 'files' => []];
    }

    /** A document as read from the drive or sent by the page, checked field by field (anything odd is dropped or cut). */
    public static function Clean(array $data): array
    {
        $categories = [];
        foreach (is_array($data['categories'] ?? null) ? $data['categories'] : [] as $c)
        {
            if (!is_array($c) || !self::IdOk($c['id'] ?? null) || isset($categories[$c['id']]))
                continue;
            $name = self::Text($c['name'] ?? '', self::LIMITS['name']);
            if ($name !== '')
                $categories[$c['id']] = ['id' => $c['id'], 'name' => $name];
        }
        $entries = [];
        foreach (is_array($data['entries'] ?? null) ? $data['entries'] : [] as $e)
        {
            if (!is_array($e) || !self::IdOk($e['id'] ?? null) || isset($entries[$e['id']]))
                continue;
            try
            {
                $entries[$e['id']] = self::CleanEntry($e, $e, array_values($categories));
            }
            catch (\InvalidArgumentException)
            {
                // An entry without a title: nothing to show, so it's dropped.
            }
        }
        $files = [];
        foreach (is_array($data['files'] ?? null) ? $data['files'] : [] as $f)
        {
            if (!is_array($f) || !self::IdOk($f['id'] ?? null) || isset($files[$f['id']]))
                continue;
            try
            {
                $files[$f['id']] = self::CleanFile($f, $f, array_values($categories));
            }
            catch (\InvalidArgumentException)
            {
                // A line without a name: dropped here, and Load() reads the item's own name back in.
            }
        }
        return ['categories' => array_values($categories), 'entries' => array_values($entries), 'files' => array_values($files)];
    }

    /**
     * One entry from the page (or the drive): the fields cut to their lengths, its category one that exists (else
     * none), its id and `created` kept from $old when it replaces one.
     */
    public static function CleanEntry(array $in, ?array $old, array $categories): array
    {
        $title = self::Text($in['title'] ?? '', self::LIMITS['title']);
        if ($title === '')
            throw new \InvalidArgumentException('Give it a title (the site or account it\'s for).');
        $now = gmdate('Y-m-d\TH:i:s\Z', Clock::Now());
        return [
            'id' => $old['id'] ?? self::Id(),
            'title' => $title,
            'username' => self::Text($in['username'] ?? '', self::LIMITS['username']),
            'password' => self::Secret($in['password'] ?? '', self::LIMITS['password']),
            'url' => self::Text($in['url'] ?? '', self::LIMITS['url']),
            'notes' => self::Text($in['notes'] ?? '', self::LIMITS['notes'], true),
            'category' => self::Category($in['category'] ?? null, $categories),
            'created' => self::When($old['created'] ?? null) ?? $now,
            'updated' => $old === $in ? (self::When($in['updated'] ?? null) ?? $now) : $now,
        ];
    }

    /**
     * One file's line from the page (or the drive): its id the item's, the name one line without slashes, its size and
     * type kept from $old when it changes one (the bytes don't change), its category one that exists (else none).
     */
    public static function CleanFile(array $in, ?array $old, array $categories): array
    {
        $id = $old['id'] ?? $in['id'] ?? null;
        if (!self::IdOk($id))
            throw new \InvalidArgumentException('That file has no id.');
        $name = self::Text(str_replace(['/', '\\'], '_', (string)($in['name'] ?? '')), self::LIMITS['filename']);
        if ($name === '' || $name === '.' || $name === '..')
            throw new \InvalidArgumentException('Give the file a name.');
        $now = gmdate('Y-m-d\TH:i:s\Z', Clock::Now());
        return [
            'id' => $id,
            'name' => $name,
            'size' => max(0, (int)($old['size'] ?? $in['size'] ?? 0)),
            'type' => self::Text($old['type'] ?? $in['type'] ?? '', self::LIMITS['type']),
            'notes' => self::Text($in['notes'] ?? '', self::LIMITS['filenotes'], true),
            'category' => self::Category($in['category'] ?? null, $categories),
            'added' => self::When($old['added'] ?? null) ?? self::When($in['added'] ?? null) ?? $now,
            'updated' => $old === $in ? (self::When($in['updated'] ?? null) ?? $now) : $now,
        ];
    }

    // endregion

    private static function Key(string $hex): string
    {
        if (!preg_match('~^[0-9a-f]{' . (2 * SODIUM_CRYPTO_SECRETBOX_KEYBYTES) . '}$~', $hex))
            throw new \InvalidArgumentException('The vault isn\'t open: unlock it again.');
        return hex2bin($hex);
    }

    private static function Id(): string
    {
        return bin2hex(random_bytes(6));
    }

    private static function IdOk(mixed $id): bool
    {
        return is_string($id) && preg_match('~^[0-9a-f]{12}$~', $id) === 1;
    }

    /** A category's id when it's one of $categories, else null (none). */
    private static function Category(mixed $v, array $categories): ?string
    {
        $v = is_string($v) ? $v : '';
        return $v !== '' && in_array($v, array_column($categories, 'id'), true) ? $v : null;
    }

    /** One line of text (control characters become spaces; with $lines, line breaks stay), trimmed and cut. */
    private static function Text(mixed $v, int $max, bool $lines = false): string
    {
        if (!is_string($v) && !is_int($v) && !is_float($v))
            return '';
        $s = str_replace("\r\n", "\n", (string)$v);
        if (!mb_check_encoding($s, 'UTF-8'))
            $s = mb_scrub($s, 'UTF-8');
        $s = preg_replace($lines ? '~[^\P{C}\n\t]+~u' : '~\p{C}+~u', ' ', $s) ?? '';
        return mb_substr(trim($s), 0, $max);
    }

    /** A password is kept as typed (spaces and all), only cut. */
    private static function Secret(mixed $v, int $max): string
    {
        return is_string($v) ? mb_substr(str_replace(["\r", "\n"], '', $v), 0, $max) : '';
    }

    private static function When(mixed $v): ?string
    {
        return is_string($v) && preg_match('~^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$~', $v) ? $v : null;
    }
}
