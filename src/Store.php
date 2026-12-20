<?php

namespace XeVault;

use XeAgent\Clock;
use XeAgent\Vault;

/**
 * The passwords, as ONE item of the drive vault (xe-agent's `Vault`: lib/Vault.php): `xe-vault/<APP>/passwords.xev`
 * on the drive, holding a JSON document {format, categories: [{id, name}], entries: [{id, title, username, password,
 * url, notes, category, created, updated}]} encrypted whole. One item rather than one per password, because an item's
 * clear facts (its label, date and size) can be read without the password: this way nothing on the drive says what
 * accounts there are, only that there are passwords.
 *
 * Every change is a read-modify-write of that item with the vault key the page holds in memory after unlocking (it
 * never touches this computer's disk): Load, change, Save (a temp file, then renamed: never a half-written vault).
 * The methods return the whole document after the change, so the page shows what the drive holds.
 */
final class Store
{
    /** The app's folder in the vault (xe-agent names an app's folder by its id). */
    public const APP = 'com.acidtumbleweed.xevault';
    public const NAME = 'passwords';
    public const LABEL = 'Passwords';
    public const FORMAT = 'xe-vault passwords v1';
    public const LIMITS = ['title' => 120, 'username' => 200, 'password' => 1000, 'url' => 1000, 'notes' => 5000, 'name' => 60];
    public const MAX_ENTRIES = 20000;
    public const MAX_CATEGORIES = 500;

    // region drives

    /** The drives plugged in, and on each vault whether it has passwords: [{path, name, writable, vault, passwords, saved}]. */
    public static function Drives(): array
    {
        return array_map(function (array $d) {
            $item = null;
            if ($d['vault'])
                try { $item = Vault::Meta($d['path'], self::APP, self::NAME); } catch (\Throwable) { }
            return ['path' => $d['path'], 'name' => $d['name'], 'writable' => $d['writable'], 'vault' => $d['vault'],
                'passwords' => $item !== null, 'saved' => $item['saved'] ?? ''];
        }, Vault::Drives());
    }

    // endregion

    // region the vault

    /**
     * Opens the vault on $drive with the password (or makes a new one there with $create) and reads the passwords.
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

    /** The passwords on $drive: {data, saved} (an empty document, saved '', when the vault has none yet). */
    public static function Load(string $drive, string $hexKey): array
    {
        $drive = Vault::Drive($drive);
        $key = self::Key($hexKey);
        try
        {
            if (Vault::Meta($drive, self::APP, self::NAME) === null)
                return ['data' => self::Blank(), 'saved' => ''];
            $r = Vault::Unseal($drive, $key, self::APP, self::NAME);
            $data = json_decode($r['data'], true);
            sodium_memzero($r['data']);
            if (!is_array($data) || ($data['format'] ?? '') !== self::FORMAT)
                throw new \RuntimeException('The passwords on that drive aren\'t in a form this xe-vault reads (a newer xe-vault wrote them?).');
            return ['data' => self::Clean($data), 'saved' => $r['meta']['saved']];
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

    /** Removes a category; its passwords stay, with no category. */
    public static function DeleteCategory(string $drive, string $hexKey, string $id): array
    {
        $r = self::Load($drive, $hexKey);
        $data = $r['data'];
        $left = array_values(array_filter($data['categories'], fn($c) => $c['id'] !== $id));
        if (count($left) === count($data['categories']))
            throw new \InvalidArgumentException('There\'s no such category.');
        $data['categories'] = $left;
        $data['entries'] = array_map(fn($e) => $e['category'] === $id ? ['category' => null] + $e : $e, $data['entries']);
        return self::Save($drive, $hexKey, $data);
    }

    // endregion

    // region the document

    public static function Blank(): array
    {
        return ['categories' => [], 'entries' => []];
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
        return ['categories' => array_values($categories), 'entries' => array_values($entries)];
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
        $category = (string)($in['category'] ?? '');
        if ($category !== '' && !in_array($category, array_column($categories, 'id'), true))
            $category = '';
        $now = gmdate('Y-m-d\TH:i:s\Z', Clock::Now());
        return [
            'id' => $old['id'] ?? self::Id(),
            'title' => $title,
            'username' => self::Text($in['username'] ?? '', self::LIMITS['username']),
            'password' => self::Secret($in['password'] ?? '', self::LIMITS['password']),
            'url' => self::Text($in['url'] ?? '', self::LIMITS['url']),
            'notes' => self::Text($in['notes'] ?? '', self::LIMITS['notes'], true),
            'category' => $category === '' ? null : $category,
            'created' => self::When($old['created'] ?? null) ?? $now,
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

    /** One line of text (control characters become spaces; with $lines, line breaks stay), trimmed and cut. */
    private static function Text(mixed $v, int $max, bool $lines = false): string
    {
        if (!is_string($v) && !is_int($v) && !is_float($v))
            return '';
        $s = str_replace("\r\n", "\n", (string)$v);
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
