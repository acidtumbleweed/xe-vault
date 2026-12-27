<?php

namespace XeVault\Web;

use XeAgent\Clock;

/**
 * A second step when signing in with a name and password: a code mailed to the person, asked for after the password
 * checks out, so a password alone opens nothing. Optional, per account, turned on from Settings on the page (an
 * address, a code mailed to it and typed back) and off again with the password. Only name + password sign-ins take
 * it: a drive is already something the person has, and opens the account on its own, which is also the way in for
 * someone whose mailbox is gone (or the admin's php web/bin/xevault second <name> off, on the server).
 *
 *   account.json                second: {kind: 'email', to: <the address, sealed>, since}
 *   <data>/pending/<hash>.json  {account, kind: 'login' | 'enrol', id, hash, salt, created, tries, to?}: one of each
 *                               kind per account at a time (the file is named by the account and the kind)
 *
 * The address is sealed under a key made from the config's pepper, so a copy of the data folder alone holds no
 * addresses; the code is kept as a keyed hash the same way, so a copy can't check guesses against it either, and the
 * checks are constant-time. A code is six digits, good for ten minutes and five tries (the fifth miss burns it); a
 * sign-in while one is waiting reuses it instead of mailing another, and the mails sent for an account are counted
 * (Limits), so a stolen password can't be used to flood the mailbox.
 */
final class Second
{
    public const TTL = 600;
    public const TRIES = 5;
    /** Mails for one account, counted like sign-in misses (Limits: this many free, then a minute, two, four… between). */
    public const MAILS = 5;
    public const GONE = 'That code ran out, or was missed too often: sign in again for a new one.';
    public const GONE_ENROL = 'That code ran out, or was missed too often: send a new one.';

    /** The account's second step as the page may know it: null, or ['kind' => 'email', 'hint' => 'j***@example.com']. */
    public static function Of(array $a): ?array
    {
        $s = $a['second'] ?? null;
        if (!is_array($s) || ($s['kind'] ?? '') !== 'email')
            return null;
        try { return ['kind' => 'email', 'hint' => Mail::Hint(self::Open((string)($s['to'] ?? '')))]; }
        catch (\Throwable) { return ['kind' => 'email', 'hint' => '…']; }
    }

    /**
     * A sign-in that passed the password, for an account with a second step: the code is mailed (or the one mailed
     * minutes ago still stands, and nothing more goes), and the page is told what to ask for:
     * {second: 'email', pending, hint, sent}. No session yet.
     */
    public static function Begin(array $a, string $host): array
    {
        $to = self::Open((string)($a['second']['to'] ?? ''));
        $file = self::File($a['id'], 'login');
        $p = self::Read($file);
        $sent = false;
        if ($p === null)
        {
            [$p, $code] = self::Make($a['id'], 'login');
            self::Post($to, $host, $a['id'], "{$code} is your code to sign in to {$host} as {$a['name']}.", $file, $p, $code);
            $sent = true;
        }
        return ['second' => 'email', 'pending' => $a['id'] . ':' . $p['id'], 'hint' => Mail::Hint($to), 'sent' => $sent];
    }

    /**
     * The second step finished: the code typed is the pending sign-in's. Answers the account's id. A miss counts and
     * the fifth burns the pending sign-in; a late or burned one is Gone (the page starts the sign-in again).
     */
    public static function Finish(string $pending, string $code): string
    {
        if (!preg_match('~^([0-9a-f]{16}):([0-9a-f]{32})$~', $pending, $m))
            throw new Gone(self::GONE);
        $file = self::File($m[1], 'login');
        $p = self::Read($file);
        if ($p === null || !hash_equals($p['id'], $m[2]))
            throw new Gone(self::GONE);
        self::Try($file, $p, $code, self::GONE);
        @unlink($file);
        return $m[1];
    }

    /** Turning the step on, first half: the address, a code mailed to it (Confirm turns it on). {pending, hint} */
    public static function Ask(array $a, string $to, string $host): array
    {
        if (!Mail::Ready())
            throw new \RuntimeException(Mail::NONE);
        $to = Mail::CheckAddress($to);
        $file = self::File($a['id'], 'enrol');
        [$p, $code] = self::Make($a['id'], 'enrol', $to);
        self::Post($to, $host, $a['id'], "{$code} is your code to turn on the second sign-in step for {$a['name']} on {$host}.", $file, $p, $code);
        return ['pending' => $p['id'], 'hint' => Mail::Hint($to)];
    }

    /** Turning the step on, second half: the code from that mail. The account, with the step on. */
    public static function Confirm(array $a, string $pending, string $code): array
    {
        $file = self::File($a['id'], 'enrol');
        $p = self::Read($file);
        if ($p === null || !preg_match('~^[0-9a-f]{32}$~', $pending) || !hash_equals($p['id'], $pending))
            throw new Gone(self::GONE_ENROL);
        self::Try($file, $p, $code, self::GONE_ENROL);
        @unlink($file);
        $a['second'] = ['kind' => 'email', 'to' => $p['to'], 'since' => gmdate('Y-m-d\TH:i:s\Z', Clock::Now())];
        Accounts::Put($a);
        return $a;
    }

    /** The step off: the name and password alone sign in again. */
    public static function Off(array $a): array
    {
        unset($a['second']);
        Accounts::Put($a);
        @unlink(self::File($a['id'], 'login'));
        @unlink(self::File($a['id'], 'enrol'));
        return $a;
    }

    // region pending sign-ins

    /** A pending sign-in or enrolment: six digits, hashed; one file per account and kind. [$record, $code] */
    private static function Make(string $accountId, string $kind, string $to = ''): array
    {
        self::Sweep();
        $code = sprintf('%06d', random_int(0, 999999));
        $salt = bin2hex(random_bytes(8));
        $p = ['account' => $accountId, 'kind' => $kind, 'id' => bin2hex(random_bytes(16)), 'salt' => $salt, 'hash' => self::Hash("$salt\n$code"), 'created' => Clock::Now(), 'tries' => 0]
            + ($to !== '' ? ['to' => self::Seal($to)] : []);
        return [$p, $code];
    }

    /** The mail with the code, counted for the account; the pending record is written only once the mail went. */
    private static function Post(string $to, string $host, string $accountId, string $first, string $file, array $p, string $code): void
    {
        Limits::Check("mail:$accountId", self::MAILS);
        $text = "$first\n\nIt's good for ten minutes. Whoever is typing it in has your password: if that isn't you, sign in from a browser you trust and change the password.\n\n"
            . "xe-vault on $host asks for this code on its own sign-in page only, never by mail, message or phone.\n";
        Mail::Send($to, "$code is your xe-vault code", $text);
        Limits::Fail("mail:$accountId", self::MAILS);
        self::Write($file, $p);
    }

    /** The code tried against a pending record: nothing when right; a miss counted (the fifth burns the record) and thrown. */
    private static function Try(string $file, array $p, string $code, string $gone): void
    {
        $code = trim($code);
        if (preg_match('~^[0-9]{6}$~', $code) && hash_equals($p['hash'], self::Hash("{$p['salt']}\n$code")))
            return;
        $p['tries']++;
        if ($p['tries'] >= self::TRIES)
        {
            @unlink($file);
            throw new Gone($gone);
        }
        self::Write($file, $p);
        $left = self::TRIES - $p['tries'];
        throw new \InvalidArgumentException("That code isn't right ($left " . ($left === 1 ? 'try' : 'tries') . ' left).');
    }

    private static function Read(string $file): ?array
    {
        $p = json_decode((string)@file_get_contents($file), true);
        if (!is_array($p) || !is_string($p['id'] ?? null) || !is_string($p['hash'] ?? null) || !is_string($p['salt'] ?? null))
            return null;
        if ((int)($p['created'] ?? 0) + self::TTL < Clock::Now())
        {
            @unlink($file);
            return null;
        }
        $p['tries'] = (int)($p['tries'] ?? 0);
        return $p;
    }

    /** Records past their time go (the folder holds two per account at most, so this is cheap). */
    private static function Sweep(): void
    {
        foreach (glob(Config::Dir('pending') . '/*.json') ?: [] as $f)
        {
            $p = json_decode((string)@file_get_contents($f), true);
            if (!is_array($p) || (int)($p['created'] ?? 0) + self::TTL < Clock::Now())
                @unlink($f);
        }
    }

    private static function File(string $accountId, string $kind): string
    {
        return Config::Dir('pending') . '/' . bin2hex(sodium_crypto_generichash("$accountId\n$kind", '', 16)) . '.json';
    }

    private static function Write(string $file, array $p): void
    {
        $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, json_encode($p)) === false || !@rename($tmp, $file))
        {
            @unlink($tmp);
            throw new \RuntimeException('The server couldn\'t write to its data folder.');
        }
    }

    // endregion

    // region keyed with the pepper

    private static function Key(string $use): string
    {
        return sodium_crypto_generichash("xe-vault $use v1", hex2bin(Config::Get()['pepper']), 32);
    }

    private static function Hash(string $text): string
    {
        return bin2hex(sodium_crypto_generichash($text, self::Key('second'), 32));
    }

    /** Text sealed under the server's own key (secretbox; hex of nonce + box): the address in account.json. */
    public static function Seal(string $text): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return bin2hex($nonce . sodium_crypto_secretbox($text, $nonce, self::Key('mail')));
    }

    public static function Open(string $sealed): string
    {
        $raw = @hex2bin($sealed);
        $open = is_string($raw) && strlen($raw) > SODIUM_CRYPTO_SECRETBOX_NONCEBYTES
            ? sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), self::Key('mail')) : false;
        if ($open === false)
            throw new \RuntimeException('The address for this account\'s second step can\'t be read (the server\'s pepper changed?): php web/bin/xevault second <name> off, and turn it on again.');
        return $open;
    }

    // endregion
}
