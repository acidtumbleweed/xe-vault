<?php

namespace XeVault;

use XeAgent\Vault;

/**
 * The file store under xe-vault's folder in a vault: PHP moves files, and only files; it never sees a password, a key
 * or anything that's inside an item. The page (public/js: format.js, document.js, vault.js) does all the crypto,
 * holds the key in memory and brings sealed items here to be written. So the same page can run against this store
 * on a drive (the desktop app), on a web host or on a Pi: the store checks what it's given has the shape of a vault
 * and keeps nothing else.
 *
 *   <root>/xe-vault/vault.json              the vault's head (xe-agent's format: lib/Vault.php, the copy, checks it)
 *   <root>/xe-vault/README.txt              written once, with the head, when a vault is made
 *   <root>/xe-vault/<APP>/<name>.xev        this app's items: "xe-vault item v1", the facts line, the nonce, the box
 *
 * $root is a folder that holds (or will hold) `xe-vault/`: a drive's mount point here (public/index.php checks it's
 * one of Vault::Drives()), an account's folder on a server. Writes go to a temp name, then rename: never a half-written
 * file. Put() takes `was`, the `saved` stamp the page last read of that item ('' for none, null for no check), and
 * throws Stale when the item there says otherwise, so two pages on one vault can't overwrite each other's change.
 */
final class Items
{
    /** The app's folder in the vault (xe-agent names an app's folder by its id): the one folder this store serves. */
    public const APP = 'com.acidtumbleweed.xevault';
    public const NAME = 'passwords';
    /** An item file at most: the bytes in base64, the lines around them. */
    public const MAX_TEXT = 28 * 1024 * 1024;
    private const STAMP = '~^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$~';

    // region drives

    /**
     * The drives plugged in, and on each vault what xe-vault has there (its facts, from the first lines of the files):
     * [{path, name, writable, vault, id, passwords (the document is there), saved, files (file items)}].
     */
    public static function Drives(): array
    {
        return array_map(function (array $d) {
            $meta = $d['vault'] ? self::Facts(self::File($d['path'], self::NAME)) : null;
            return ['path' => $d['path'], 'name' => $d['name'], 'writable' => $d['writable'], 'vault' => $d['vault'], 'id' => $d['id'],
                'passwords' => $meta !== null, 'saved' => $meta['saved'] ?? '', 'files' => $d['vault'] ? count(self::FileItems($d['path'])) : 0];
        }, Vault::Drives());
    }

    // endregion

    // region the head

    /** vault.json, checked, or null when there's no vault; throws when it's there but damaged. */
    public static function Head(string $root): ?array
    {
        return Vault::Head($root);
    }

    /**
     * Writes vault.json: a new vault (with $create: there must be none, and $readme goes beside it) or the same vault's
     * head locked with a new password (the id and `created` must be the ones there). Returns the head as written.
     */
    public static function PutHead(string $root, mixed $head, bool $create, string $readme = ''): array
    {
        $h = self::CheckHead($head);
        $dir = "$root/" . Vault::FOLDER;
        $old = Vault::Head($root);
        if ($create)
        {
            if ($old !== null)
                throw new \RuntimeException('That drive has a vault already: open it with its password.');
            if (!is_writable($root))
                throw new \RuntimeException('That drive can\'t be written (is it read-only?).');
            @mkdir($dir, 0700, true);
        }
        else
        {
            if ($old === null)
                throw new \RuntimeException('That drive has no vault.');
            if ($old['id'] !== $h['id'] || $old['created'] !== $h['created'])
                throw new \RuntimeException('That isn\'t the vault on this drive.');
        }
        self::Write("$dir/vault.json", json_encode($h, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", !$create);
        if ($create && $readme !== '')
            self::Write("$dir/README.txt", $readme, true);
        return $h;
    }

    /** A head as xe-agent writes one, with its fields in xe-agent's order; anything else is refused. */
    public static function CheckHead(mixed $h): array
    {
        $hex = fn(mixed $v, ?int $bytes = null) => is_string($v) && preg_match('~^[0-9a-f]+$~', $v) && strlen($v) % 2 === 0 && ($bytes === null || strlen($v) === 2 * $bytes);
        $stamp = fn(mixed $v) => is_string($v) && preg_match(self::STAMP, $v) === 1;
        if (!is_array($h) || ($h['format'] ?? '') !== Vault::FORMAT || !$hex($h['id'] ?? null, 8) || !$stamp($h['created'] ?? null)
            || !is_array($h['kdf'] ?? null) || ($h['kdf']['alg'] ?? '') !== 'argon2id13' || !is_int($h['kdf']['ops'] ?? null) || $h['kdf']['ops'] < 1
            || !is_int($h['kdf']['mem'] ?? null) || $h['kdf']['mem'] < 8192 || $h['kdf']['mem'] > 1024 * 1024 * 1024 || !$hex($h['kdf']['salt'] ?? null, SODIUM_CRYPTO_PWHASH_SALTBYTES)
            || !is_array($h['key'] ?? null) || !$hex($h['key']['nonce'] ?? null, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES)
            || !$hex($h['key']['box'] ?? null, SODIUM_CRYPTO_SECRETBOX_KEYBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES)
            || (isset($h['changed']) && !$stamp($h['changed'])))
            throw new \InvalidArgumentException('That isn\'t a vault\'s head.');
        $out = ['format' => Vault::FORMAT, 'id' => $h['id'], 'created' => $h['created'],
            'kdf' => ['alg' => 'argon2id13', 'ops' => $h['kdf']['ops'], 'mem' => $h['kdf']['mem'], 'salt' => $h['kdf']['salt']],
            'key' => ['nonce' => $h['key']['nonce'], 'box' => $h['key']['box']]];
        if (isset($h['changed']))
            $out['changed'] = $h['changed'];
        return $out;
    }

    // endregion

    // region items

    /** The facts of every item of this app's, from the first lines of the files (nothing is opened): [{name, label, saved, bytes, locked}], by name. */
    public static function All(string $root): array
    {
        $out = [];
        foreach (glob("$root/" . Vault::FOLDER . '/' . self::APP . '/*.xev') ?: [] as $file)
            if (($m = self::Facts($file)) !== null && $m['name'] === basename($file, '.xev'))
                $out[] = $m;
        usort($out, fn($x, $y) => strcmp($x['name'], $y['name']));
        return $out;
    }

    /** One item's text, as written. */
    public static function Get(string $root, string $name): string
    {
        $file = self::File($root, $name);
        if (!is_file($file))
            throw new \InvalidArgumentException('There\'s no such item in that vault.');
        $text = (string)@file_get_contents($file, false, null, 0, (int)self::MAX_TEXT);
        if (self::Facts($file) === null)
            throw new \RuntimeException('The item is damaged.');
        return $text;
    }

    /**
     * Writes an item, checked to be one (the shape xe-agent's Vault reads; what's inside stays sealed). $was: the
     * `saved` the page read of this item before ('' when there was none), or null to write whatever is there over.
     * @return array the item's facts
     */
    public static function Put(string $root, string $name, string $text, ?string $was): array
    {
        $meta = self::CheckItem($name, $text);
        $file = self::File($root, $name);
        if ($was !== null)
        {
            $now = is_file($file) ? (self::Facts($file)['saved'] ?? '?') : '';
            if ($now !== $was)
                throw new Stale('The vault changed since the page read it (another window, or xe-agent?): it was read again. Try once more.');
        }
        @mkdir(dirname($file), 0700, true);
        self::Write($file, $text, true);
        return $meta;
    }

    public static function Delete(string $root, string $name): void
    {
        $file = self::File($root, $name);
        if (!is_file($file))
            throw new \InvalidArgumentException('There\'s no such item in that vault.');
        unlink($file);
        @rmdir(dirname($file));
    }

    /** An item's text checked line by line: the header, a facts line that says this app and this name, a nonce, a box as long as the facts say. */
    public static function CheckItem(string $name, string $text): array
    {
        $name = Vault::CheckName($name);
        if (strlen($text) > self::MAX_TEXT)
            throw new \InvalidArgumentException('An item can hold ' . (Vault::MAX_ITEM >> 20) . ' MB at most.');
        $lines = explode("\n", $text);
        $m = json_decode($lines[1] ?? '', true);
        $nonce = base64_decode($lines[2] ?? '', true);
        $box = base64_decode($lines[3] ?? '', true);
        $keys = ['app', 'name', 'label', 'saved', 'bytes', 'locked'];
        if (!empty($m['locked']))
            array_push($keys, 'salt', 'ops', 'mem');
        if (count($lines) !== 5 || $lines[0] !== Vault::ITEM_HEADER || $lines[4] !== '' || !is_array($m) || array_keys($m) !== $keys
            || $m['app'] !== self::APP || $m['name'] !== $name || !is_string($m['label']) || mb_strlen($m['label']) > 120 || preg_match('~[\x00-\x1f]~', $m['label'])
            || !is_string($m['saved']) || !preg_match(self::STAMP, $m['saved']) || !is_int($m['bytes']) || $m['bytes'] < 0 || $m['bytes'] > Vault::MAX_ITEM || !is_bool($m['locked'])
            || ($m['locked'] && (!is_string($m['salt']) || !preg_match('~^[0-9a-f]{32}$~', $m['salt']) || !is_int($m['ops']) || $m['ops'] < 1 || !is_int($m['mem']) || $m['mem'] < 8192 || $m['mem'] > 1024 * 1024 * 1024))
            || $nonce === false || strlen($nonce) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES
            || $box === false || strlen($box) !== $m['bytes'] + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES)
            throw new \InvalidArgumentException('That isn\'t an item of the vault\'s.');
        return self::View($m);
    }

    // endregion

    private static function File(string $root, string $name): string
    {
        return "$root/" . Vault::FOLDER . '/' . self::APP . '/' . Vault::CheckName($name) . '.xev';
    }

    /** The names of the file items in a vault, from their names alone. */
    public static function FileItems(string $root): array
    {
        $out = [];
        foreach (glob("$root/" . Vault::FOLDER . '/' . self::APP . '/file-*.xev') ?: [] as $f)
            if (preg_match('~/(file-[0-9a-f]{12})\.xev$~', $f, $m))
                $out[] = $m[1];
        return $out;
    }

    /** An item's facts from its first two lines, or null when the file isn't an item's. */
    private static function Facts(string $file): ?array
    {
        $fh = @fopen($file, 'rb');
        if ($fh === false)
            return null;
        $header = rtrim((string)fgets($fh, 100), "\n");
        $line = rtrim((string)fgets($fh, 4096), "\n");
        fclose($fh);
        $m = json_decode($line, true);
        if ($header !== Vault::ITEM_HEADER || !is_array($m) || !is_string($m['app'] ?? null) || !is_string($m['name'] ?? null))
            return null;
        return self::View($m);
    }

    private static function View(array $m): array
    {
        return ['name' => (string)$m['name'], 'label' => (string)($m['label'] ?? ''), 'saved' => (string)($m['saved'] ?? ''), 'bytes' => (int)($m['bytes'] ?? 0), 'locked' => !empty($m['locked'])];
    }

    /** Writes a file whole (a temp name, then renamed): never a half-written vault on a drive pulled out. */
    private static function Write(string $file, string $text, bool $replace): void
    {
        if (!$replace && file_exists($file))
            throw new \RuntimeException(basename($file) . ' is there already.');
        $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $text) !== strlen($text))
        {
            @unlink($tmp);
            throw new \RuntimeException('It couldn\'t be written to the drive (is it full, or read-only?).');
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $file))
        {
            @unlink($tmp);
            throw new \RuntimeException('It couldn\'t be written to the drive.');
        }
    }
}
