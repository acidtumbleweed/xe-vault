<?php

namespace XeVault\Web;

use XeAgent\Clock;
use XeAgent\Vault;
use XeVault\Items;

/**
 * Accounts: each one a folder holding its vault in the drive vault's format (`Items` reads and writes it with the
 * account's folder as the root), made from an invite the server's admin issued (web/bin/xevault invite). What the
 * server keeps of a sign-in is a verifier: a keyed hash (the server's pepper) of the sign-in secret the page makes
 * one way from the stretched password (format.js loginSecret). Neither the password nor the vault's key ever reaches
 * the server, so the server can't open a vault, and neither can someone who copies the data folder.
 *
 *   <data>/accounts/<id>/account.json         {id, name, created, verifier, changed?, seen?}
 *   <data>/accounts/<id>/xe-vault/            vault.json, README.txt, com.acidtumbleweed.xevault/*.xev (Items)
 *   <data>/names/<name>                       the account's id (a name is taken once)
 *   <data>/invites/<hash of the token>.json   {name, expires}
 */
final class Accounts
{
    public const NAME = '~^[a-z0-9][a-z0-9._-]{1,39}$~';
    private const README = <<<TXT
        xe-vault (web)
        ==============

        This folder is one account's vault on an xe-vault web server, in the same format as the drive vault that xe-agent
        defined: vault.json is the vault's key locked with the account's password (Argon2id + XSalsa20-Poly1305), and
        com.acidtumbleweed.xevault/*.xev are the encrypted items (XChaCha20-Poly1305). The password is stretched and the
        items sealed in the person's browser; the server has never seen the password or the key and can't open any of it.
        Copied onto a removable drive as xe-vault/, this folder is a drive vault that xe-vault's desktop app opens with
        the same password.

        TXT;

    /** A name as typed, checked and lower-cased. */
    public static function CheckName(string $name): string
    {
        $name = strtolower(trim($name));
        if (!preg_match(self::NAME, $name))
            throw new \InvalidArgumentException('A name is 2 to 40 letters, digits, dots, dashes and underscores, starting with a letter or digit.');
        return $name;
    }

    /** The account's folder: the root `Items` works under. */
    public static function Root(string $id): string
    {
        return Config::Dir('accounts') . "/$id";
    }

    /** An account by name, or null. */
    public static function ByName(string $name): ?array
    {
        $file = Config::Dir('names') . '/' . self::CheckName($name);
        if (!is_file($file))
            return null;
        return self::ById(trim((string)file_get_contents($file)));
    }

    public static function ById(string $id): ?array
    {
        if (!preg_match('~^[0-9a-f]{16}$~', $id))
            return null;
        $a = json_decode((string)@file_get_contents(self::Root($id) . '/account.json'), true);
        return is_array($a) && ($a['id'] ?? '') === $id ? $a : null;
    }

    // region invites

    /** An invite for a name nobody has: the token for the link /join/<token>, good for $days. */
    public static function Invite(string $name, int $days = 7): string
    {
        $name = self::CheckName($name);
        if (self::ByName($name) !== null)
            throw new \InvalidArgumentException("There's an account called $name already.");
        $token = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        self::Write(Config::Dir('invites') . '/' . self::TokenHash($token) . '.json',
            json_encode(['name' => $name, 'expires' => Clock::Now() + max(1, $days) * 86400]));
        return $token;
    }

    /** The invite a token names: {name, expires}; throws when there's none (used, expired, made up). */
    public static function InviteOf(string $token): array
    {
        if (!preg_match('~^[A-Za-z0-9_-]{16,64}$~', $token))
            throw new \InvalidArgumentException('That isn\'t an invite link.');
        $i = json_decode((string)@file_get_contents(Config::Dir('invites') . '/' . self::TokenHash($token) . '.json'), true);
        if (!is_array($i) || !is_string($i['name'] ?? null))
            throw new \InvalidArgumentException('That invite isn\'t one of this server\'s, or it was used already.');
        if ((int)$i['expires'] < Clock::Now())
            throw new \InvalidArgumentException('That invite has expired: ask for a new one.');
        if (self::ByName($i['name']) !== null)
            throw new \InvalidArgumentException('That invite was used already.');
        return $i;
    }

    private static function TokenHash(string $token): string
    {
        return bin2hex(sodium_crypto_generichash($token, hex2bin(Config::Get()['pepper']), 16));
    }

    /**
     * A new account from an invite: its folder, its vault's head (the page made it) with a README, its verifier. The
     * name is taken with an exclusive create, so two joins with one invite can't both win.
     */
    public static function Join(string $token, mixed $head, string $secret): array
    {
        $i = self::InviteOf($token);
        $verifier = self::Verifier($secret);
        $h = Items::CheckHead($head);
        $id = bin2hex(random_bytes(8));
        $root = self::Root($id);
        $nameFile = Config::Dir('names') . "/{$i['name']}";
        $fh = @fopen($nameFile, 'x');
        if ($fh === false)
            throw new \InvalidArgumentException('That invite was used already.');
        try
        {
            fwrite($fh, $id);
            fclose($fh);
            @mkdir($root, 0700, true);
            Items::PutHead($root, $h, true, self::README);
            $a = ['id' => $id, 'name' => $i['name'], 'created' => gmdate('Y-m-d\TH:i:s\Z', Clock::Now()), 'verifier' => $verifier];
            self::Write("$root/account.json", json_encode($a, JSON_PRETTY_PRINT) . "\n");
        }
        catch (\Throwable $e)
        {
            @unlink($nameFile);
            exec('rm -rf ' . escapeshellarg($root));
            throw $e;
        }
        @unlink(Config::Dir('invites') . '/' . self::TokenHash($token) . '.json');
        return $a;
    }

    // endregion

    // region signing in

    /**
     * What the page stretches the password with for a name: the vault's own salt and costs for an account, and for
     * a name that isn't one, a salt made from the name (the same every time), so the answer doesn't say which names
     * are accounts.
     */
    public static function Kdf(string $name): array
    {
        try
        {
            $a = self::ByName($name);
            $h = $a === null ? null : Vault::Head(self::Root($a['id']));
        }
        catch (\Throwable)
        {
            $h = null;
        }
        if ($h !== null)
            return ['salt' => $h['kdf']['salt'], 'ops' => (int)$h['kdf']['ops'], 'mem' => (int)$h['kdf']['mem']];
        $fake = sodium_crypto_generichash('kdf:' . strtolower(trim($name)), hex2bin(Config::Get()['pepper']), 16);
        return ['salt' => bin2hex($fake), 'ops' => 3, 'mem' => 128 * 1024 * 1024];
    }

    /** The account the name and sign-in secret are for, or a RuntimeException ("isn't right") for either being wrong. */
    public static function Login(string $name, string $secret): array
    {
        $a = null;
        try { $a = self::ByName($name); } catch (\InvalidArgumentException) { }
        $verifier = $a['verifier'] ?? bin2hex(random_bytes(32));
        $given = preg_match('~^[0-9a-f]{64}$~', $secret) ? self::Verifier($secret) : bin2hex(random_bytes(32));
        if ($a === null || !hash_equals($verifier, $given))
            throw new \RuntimeException('That name or password isn\'t right.');
        $a['seen'] = gmdate('Y-m-d\TH:i:s\Z', Clock::Now());
        self::Write(self::Root($a['id']) . '/account.json', json_encode($a, JSON_PRETTY_PRINT) . "\n");
        return $a;
    }

    /**
     * A new password: the page's rewrapped head (the same vault, the same key) and the new sign-in secret, after the
     * old one is checked again here. The head goes first; if the verifier can't be written, the old head is put back.
     */
    public static function ChangePassword(array $a, mixed $head, string $oldSecret, string $newSecret): array
    {
        if (!preg_match('~^[0-9a-f]{64}$~', $oldSecret) || !hash_equals($a['verifier'], self::Verifier($oldSecret)))
            throw new \RuntimeException('The password now isn\'t right.');
        $verifier = self::Verifier($newSecret);
        $root = self::Root($a['id']);
        $before = Vault::Head($root);
        $written = Items::PutHead($root, $head, false);
        $a['verifier'] = $verifier;
        $a['changed'] = gmdate('Y-m-d\TH:i:s\Z', Clock::Now());
        try
        {
            self::Write("$root/account.json", json_encode($a, JSON_PRETTY_PRINT) . "\n");
        }
        catch (\Throwable $e)
        {
            if ($before !== null)
                Items::PutHead($root, $before, false);
            throw $e;
        }
        return $written;
    }

    /** The verifier kept for a sign-in secret: a keyed hash, so the data folder alone isn't enough to try passwords against. */
    public static function Verifier(string $secret): string
    {
        if (!preg_match('~^[0-9a-f]{64}$~', $secret))
            throw new \InvalidArgumentException('The sign-in secret isn\'t one.');
        return bin2hex(sodium_crypto_generichash(hex2bin($secret), hex2bin(Config::Get()['pepper']), 32));
    }

    // endregion

    // region room

    /** The bytes an account's items take, and how many there are: [bytes, items]. */
    public static function Usage(string $id): array
    {
        $bytes = 0;
        $n = 0;
        foreach (glob(self::Root($id) . '/' . Vault::FOLDER . '/' . Items::APP . '/*.xev') ?: [] as $f)
        {
            $bytes += (int)filesize($f);
            $n++;
        }
        return [$bytes, $n];
    }

    /** Throws when writing $bytes as item $name would take the account past its quota. */
    public static function CheckRoom(string $id, string $name, int $bytes): void
    {
        $c = Config::Get();
        [$used, $n] = self::Usage($id);
        $file = self::Root($id) . '/' . Vault::FOLDER . '/' . Items::APP . "/$name.xev";
        $there = is_file($file) ? (int)filesize($file) : 0;
        if ($used - $there + $bytes > (int)$c['quota'])
            throw new \RuntimeException('The vault is full: it can hold ' . round($c['quota'] / 1048576) . ' MB on this server. Delete a file or two first.');
        if ($there === 0 && $n >= (int)$c['max_items'])
            throw new \RuntimeException('The vault holds ' . $c['max_items'] . ' items at most on this server.');
    }

    /** Every account, for the admin: [{name, created, seen, bytes, items}], by name. */
    public static function All(): array
    {
        $out = [];
        foreach (glob(Config::Dir('accounts') . '/*/account.json') ?: [] as $f)
        {
            $a = json_decode((string)file_get_contents($f), true);
            if (!is_array($a))
                continue;
            [$bytes, $items] = self::Usage($a['id']);
            $out[] = ['name' => $a['name'], 'id' => $a['id'], 'created' => $a['created'], 'seen' => $a['seen'] ?? '', 'bytes' => $bytes, 'items' => $items];
        }
        usort($out, fn($x, $y) => strcmp($x['name'], $y['name']));
        return $out;
    }

    /** An account and everything in it, gone (the admin, on request). */
    public static function Remove(string $name): void
    {
        $a = self::ByName($name) ?? throw new \InvalidArgumentException("There's no account called $name.");
        Sessions::EndAll($a['id']);
        @unlink(Config::Dir('names') . "/{$a['name']}");
        exec('rm -rf ' . escapeshellarg(self::Root($a['id'])));
    }

    // endregion

    private static function Write(string $file, string $text): void
    {
        $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $text) !== strlen($text) || !@rename($tmp, $file))
        {
            @unlink($tmp);
            throw new \RuntimeException('The server couldn\'t write to its data folder.');
        }
        @chmod($file, 0600);
    }
}
