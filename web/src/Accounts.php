<?php

namespace XeVault\Web;

use XeAgent\Clock;
use XeAgent\Vault;
use XeVault\Items;

/**
 * Accounts: each one a folder holding its vault in the drive vault's format (`Items` reads and writes it with the
 * account's folder as the root), made from the page ("Create an account") as the config's `signup` allows: `invite`
 * (a code the admin issued, web/bin/xevault invite, one account each), `open` (anyone), `off` (nobody). What the
 * server keeps of a sign-in is a verifier: a keyed hash (the server's pepper) of the sign-in secret the page makes
 * one way from the stretched password (format.js loginSecret). Neither the password nor the vault's key ever reaches
 * the server, so the server can't open a vault, and neither can someone who copies the data folder.
 *
 *   <data>/accounts/<id>/account.json         {id, name, created, verifier, changed?, seen?, driveOnly?}
 *   <data>/accounts/<id>/xe-vault/            vault.json, README.txt, com.acidtumbleweed.xevault/*.xev (Items)
 *   <data>/names/<name>                       the account's id (a name is taken once)
 *   <data>/invites/<hash of the code>.json    {expires}
 *   <data>/admin                              the admin's account id (Admin)
 */
final class Accounts
{
    public const NAME = '~^[a-z0-9][a-z0-9._-]{1,39}$~';
    /** What a right password gets when the account opens with a drive alone (Settings on the page; `driveOnly` in account.json). */
    public const DRIVE_ONLY = 'This account opens only with one of its drives: on the sign-in page, open the drive (💾), then ☁ Account.';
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

    /** An invite: a code for one new account (typed on the page, or in the link /join/<code>), good for $days. */
    public static function Invite(int $days = 7): string
    {
        $code = rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=');
        self::Write(self::InviteFile($code), json_encode(['expires' => Clock::Now() + max(1, $days) * 86400]));
        return $code;
    }

    /** The invite a code names: {expires}; throws when there's none (used, expired, made up). */
    public static function InviteOf(string $code): array
    {
        if (!preg_match('~^[A-Za-z0-9_-]{16,64}$~', trim($code)))
            throw new \InvalidArgumentException('That isn\'t an invite code.');
        $i = json_decode((string)@file_get_contents(self::InviteFile(trim($code))), true);
        if (!is_array($i) || !is_int($i['expires'] ?? null))
            throw new \InvalidArgumentException('That invite isn\'t one of this server\'s, or it was used already.');
        if ($i['expires'] < Clock::Now())
            throw new \InvalidArgumentException('That invite has expired: ask for a new one.');
        return $i;
    }

    private static function InviteFile(string $code): string
    {
        return Config::Dir('invites') . '/' . bin2hex(sodium_crypto_generichash($code, hex2bin(Config::Get()['pepper']), 16)) . '.json';
    }

    /**
     * A new account from the page: the name chosen, a code when the server's `signup` is `invite` (one given is checked
     * and used up whatever the rule), its vault's head (the page made it), its verifier.
     */
    public static function Join(string $name, ?string $code, mixed $head, string $secret): array
    {
        $c = Config::Get();
        $name = self::CheckName($name);
        if ($c['signup'] === 'off')
            throw new \RuntimeException('This server isn\'t taking new accounts.');
        $code = $code === null ? '' : trim($code);
        if ($code === '' && $c['signup'] === 'invite')
            throw new \InvalidArgumentException('An invite code is needed to make an account on this server.');
        return self::Create($name, $head, $secret, $code);
    }

    /**
     * An account, whatever the signup rule: a join's, or the admin's at setup. Its folder gets the head with a README,
     * account.json the verifier. The name is taken with an exclusive create and a code given is used up with a rename,
     * so two at once can't share either; one that fails after that gives both back.
     */
    public static function Create(string $name, mixed $head, string $secret, string $code = ''): array
    {
        $c = Config::Get();
        $name = self::CheckName($name);
        if ($code !== '')
            self::InviteOf($code);
        if (self::ByName($name) !== null)
            throw new \InvalidArgumentException("The name $name is taken: choose another.");
        if (count(glob(Config::Dir('names') . '/*') ?: []) >= (int)$c['max_accounts'])
            throw new \RuntimeException('This server has as many accounts as it takes.');
        $verifier = self::Verifier($secret);
        $h = Items::CheckHead($head);
        $id = bin2hex(random_bytes(8));
        $root = self::Root($id);
        $nameFile = Config::Dir('names') . "/$name";
        $taken = $code === '' ? null : self::InviteFile($code) . ".taken-$id";
        if ($taken !== null && !@rename(self::InviteFile($code), $taken))
            throw new \InvalidArgumentException('That invite was used already.');
        $fh = @fopen($nameFile, 'x');
        if ($fh === false)
        {
            if ($taken !== null)
                @rename($taken, self::InviteFile($code));
            throw new \InvalidArgumentException("The name $name is taken: choose another.");
        }
        try
        {
            fwrite($fh, $id);
            fclose($fh);
            @mkdir($root, 0700, true);
            Items::PutHead($root, $h, true, self::README);
            $a = ['id' => $id, 'name' => $name, 'created' => gmdate('Y-m-d\TH:i:s\Z', Clock::Now()), 'verifier' => $verifier];
            self::Write("$root/account.json", json_encode($a, JSON_PRETTY_PRINT) . "\n");
        }
        catch (\Throwable $e)
        {
            @unlink($nameFile);
            exec('rm -rf ' . escapeshellarg($root));
            if ($taken !== null)
                @rename($taken, self::InviteFile($code));
            throw $e;
        }
        if ($taken !== null)
            @unlink($taken);
        return $a;
    }

    /**
     * A vault's head and sign-in secret for a password, made on this computer the way the page makes them in the
     * browser: for the admin's account at setup, with the password typed on the server's own terminal. xe-agent's Vault
     * makes the vault (the same format) in a scratch folder, which goes; the key is dropped; the password isn't kept.
     * [$head, $secret]
     */
    public static function VaultFor(string $password): array
    {
        Vault::CheckPassword($password);
        $scratch = sys_get_temp_dir() . '/xe-vault-setup-' . bin2hex(random_bytes(6));
        if (!@mkdir($scratch, 0700, true))
            throw new \RuntimeException("A scratch folder couldn't be made under " . sys_get_temp_dir() . '.');
        try
        {
            $key = Vault::Create($scratch, $password);
            sodium_memzero($key);
            $head = Vault::Head($scratch);
            $pw = sodium_crypto_pwhash(32, $password, hex2bin($head['kdf']['salt']), (int)$head['kdf']['ops'], (int)$head['kdf']['mem'], SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
            $secret = bin2hex(sodium_crypto_generichash('xe-vault web sign-in v1', $pw, 32));
            sodium_memzero($pw);
            return [$head, $secret];
        }
        finally
        {
            exec('rm -rf ' . escapeshellarg($scratch));
        }
    }

    /** How many invites are waiting to be used (the expired ones are swept on the way). */
    public static function Invites(): int
    {
        $n = 0;
        foreach (glob(Config::Dir('invites') . '/*.json') ?: [] as $f)
        {
            $i = json_decode((string)@file_get_contents($f), true);
            if (is_array($i) && is_int($i['expires'] ?? null) && $i['expires'] >= Clock::Now())
                $n++;
            else
                @unlink($f);
        }
        return $n;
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

    /** Every account, for the admin: [{name, created, seen, bytes, items, admin}], by name. */
    public static function All(): array
    {
        $out = [];
        $admin = Admin::Get()['id'] ?? null;
        foreach (glob(Config::Dir('accounts') . '/*/account.json') ?: [] as $f)
        {
            $a = json_decode((string)file_get_contents($f), true);
            if (!is_array($a))
                continue;
            [$bytes, $items] = self::Usage($a['id']);
            $out[] = ['name' => $a['name'], 'created' => $a['created'], 'seen' => $a['seen'] ?? '', 'bytes' => $bytes, 'items' => $items, 'admin' => $a['id'] === $admin,
                'drives' => count(Devices::OfAccount($a['id'])), 'driveOnly' => !empty($a['driveOnly']), 'second' => !empty($a['second'])];
        }
        usort($out, fn($x, $y) => strcmp($x['name'], $y['name']));
        return $out;
    }

    /** The account signed in (with a drive): its `seen` moves on. */
    public static function Touch(array $a): void
    {
        $a['seen'] = gmdate('Y-m-d\TH:i:s\Z', Clock::Now());
        self::Write(self::Root($a['id']) . '/account.json', json_encode($a, JSON_PRETTY_PRINT) . "\n");
    }

    /**
     * Whether the account opens with one of its drives alone, a name and password refused (the drive is the second
     * factor: whoever learns the password still needs a drive). On only while a drive is linked; off is the way back
     * in for someone whose drives are all gone (Settings while signed in with a drive, or php web/bin/xevault drive-only <name> off).
     */
    /** The account's record written (account.json), whole or not at all. */
    public static function Put(array $a): void
    {
        self::Write(self::Root($a['id']) . '/account.json', json_encode($a, JSON_PRETTY_PRINT) . "\n");
    }

    public static function SetDriveOnly(array $a, bool $on): array
    {
        if ($on && !Devices::OfAccount($a['id']))
            throw new \InvalidArgumentException('Link a drive to this account first: with none, nothing could open it.');
        if ($on)
            $a['driveOnly'] = true;
        else
            unset($a['driveOnly']);
        self::Write(self::Root($a['id']) . '/account.json', json_encode($a, JSON_PRETTY_PRINT) . "\n");
        return $a;
    }

    /** A new name for an account (a drive's generic name made a person's): the names index moves; the id, the vault and the sessions stay. */
    public static function Rename(array $a, string $name): array
    {
        $name = self::CheckName($name);
        if ($name === $a['name'])
            return $a;
        $names = Config::Dir('names');
        $fh = @fopen("$names/$name", 'x');
        if ($fh === false)
            throw new \InvalidArgumentException("The name $name is taken: choose another.");
        fwrite($fh, $a['id']);
        fclose($fh);
        $was = $a['name'];
        $a['name'] = $name;
        try
        {
            self::Write(self::Root($a['id']) . '/account.json', json_encode($a, JSON_PRETTY_PRINT) . "\n");
        }
        catch (\Throwable $e)
        {
            @unlink("$names/$name");
            throw $e;
        }
        @unlink("$names/$was");
        return $a;
    }

    /** An account and everything in it, gone (the admin, on request). */
    public static function Remove(string $name): void
    {
        $a = self::ByName($name) ?? throw new \InvalidArgumentException("There's no account called $name.");
        Sessions::EndAll($a['id']);
        Devices::RemoveAll($a['id']);
        if (Admin::Is($a['id']))
            Admin::Clear();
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
