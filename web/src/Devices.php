<?php

namespace XeVault\Web;

use XeAgent\Clock;

/**
 * Drives as a way into an account. A drive's identity is a signing key its page derives from the vault key
 * (public/js/device.js), so a drive proves itself by signing a one-time challenge under this server's host, and
 * nothing reusable crosses. For each drive the server keeps its public key, the account it opens, and that account's
 * vault key sealed under the drive's key, made in the page: the server can't open it, and neither can a copy of the
 * data folder.
 *
 *   <data>/devices/<hash of the public key>.json      {pub, account, box, nonce, added, seen, name}
 *   <data>/challenges/<hash of the public key>.json   {challenge, expires, ip}: one at a time, good for two minutes, used once
 *
 * What a drive signs (device.js challengeText): "xe-vault device v2\n<action>\n<host>\n<challenge>", the action being
 * login, join or link, so a signature answers one question on one server once. (v1, "xe-vault device login v1\n<host>\n
 * <challenge>", named no action; it's still accepted for the 0.4.0 desktop app, and goes once that's behind us.)
 */
final class Devices
{
    public const PUB = '~^[0-9a-f]{64}$~';
    public const SIG = '~^[0-9a-f]{128}$~';
    private const BOX = '~^[0-9a-f]{96}$~';
    private const NONCE = '~^[0-9a-f]{48}$~';

    /**
     * Challenges waiting at once, at most, from one address (anyone may ask for one; a drive signs its challenge within
     * seconds, so a person never has more than one or two waiting) and in all (the folder can't be made to grow without
     * end). Both answer a 429 until the oldest run out, two minutes at most.
     */
    public static int $maxWaitingEach = 20;
    public static int $maxWaiting = 2000;

    /** A fresh challenge for a device to sign (an earlier one for the same device is dropped; ones past their time are swept). */
    public static function Challenge(string $pub, string $ip = ''): string
    {
        $pub = self::CheckPub($pub);
        $waiting = 0;
        $mine = 0;
        $own = self::File('challenges', $pub);
        foreach (glob(Config::Dir('challenges') . '/*.json') ?: [] as $f)
        {
            $c = json_decode((string)@file_get_contents($f), true);
            if (!is_array($c) || (int)($c['expires'] ?? 0) < Clock::Now())
                @unlink($f);
            elseif ($f !== $own)
            {
                $waiting++;
                if (($c['ip'] ?? '') === $ip)
                    $mine++;
            }
        }
        if ($mine >= self::$maxWaitingEach)
            throw new Wait('Too many drive sign-ins are waiting from this address: try again in a minute or two.');
        if ($waiting >= self::$maxWaiting)
            throw new Wait('The server is busy with sign-ins: try again in a minute.');
        $challenge = bin2hex(random_bytes(16));
        self::Write($own, json_encode(['challenge' => $challenge, 'expires' => Clock::Now() + 120, 'ip' => $ip]));
        return $challenge;
    }

    /**
     * The device's answer checked: the signature over the challenge waiting for it, under this host and for this action
     * (login, join or link), with the device's key; the challenge is used up. Throws (InvalidArgumentException) for anything else.
     */
    public static function Verify(string $pub, string $sig, string $host, string $action = 'login'): void
    {
        $pub = self::CheckPub($pub);
        $file = self::File('challenges', $pub);
        $c = json_decode((string)@file_get_contents($file), true);
        @unlink($file);
        if (!is_array($c) || !is_string($c['challenge'] ?? null) || (int)($c['expires'] ?? 0) < Clock::Now())
            throw new \InvalidArgumentException('That drive\'s sign-in took too long or came out of turn: try again.');
        if (!preg_match(self::SIG, $sig))
            throw new \InvalidArgumentException('That isn\'t the drive\'s signature.');
        // v2 names the action; v1 is the 0.4.0 desktop app's (see the top).
        foreach (["xe-vault device v2\n$action\n$host\n{$c['challenge']}", "xe-vault device login v1\n$host\n{$c['challenge']}"] as $text)
            if (sodium_crypto_sign_verify_detached(hex2bin($sig), $text, hex2bin($pub)))
                return;
        throw new \InvalidArgumentException('That isn\'t the drive\'s signature.');
    }

    /** What the server keeps for a device, or null: {pub, account, box, nonce, added, seen, name}. */
    public static function Of(string $pub): ?array
    {
        $d = json_decode((string)@file_get_contents(self::File('devices', self::CheckPub($pub))), true);
        return is_array($d) && ($d['pub'] ?? '') === $pub ? $d : null;
    }

    /**
     * A drive linked to an account: the account's key sealed for it, as the page made it. A drive opens one account:
     * linked to another already, it's refused until removed there.
     */
    public static function Link(string $accountId, string $pub, mixed $box, mixed $nonce, string $name = ''): array
    {
        $pub = self::CheckPub($pub);
        self::CheckBox($box, $nonce);
        $was = self::Of($pub);
        if ($was !== null && $was['account'] !== $accountId)
            throw new \InvalidArgumentException(self::TAKEN);
        $name = mb_substr(trim(preg_replace('~[\p{C}\s]+~u', ' ', $name) ?? ''), 0, 60);
        $d = ['pub' => $pub, 'account' => $accountId, 'box' => $box, 'nonce' => $nonce, 'added' => $was['added'] ?? gmdate('Y-m-d\TH:i:s\Z', Clock::Now()),
            'seen' => $was['seen'] ?? '', 'name' => $name !== '' ? $name : ($was['name'] ?? '')];
        self::Write(self::File('devices', $pub), json_encode($d, JSON_PRETTY_PRINT) . "\n");
        return $d;
    }

    /** The device signed in: its `seen` moves on. */
    public static function Seen(array $d): void
    {
        $d['seen'] = gmdate('Y-m-d\TH:i:s\Z', Clock::Now());
        self::Write(self::File('devices', $d['pub']), json_encode($d, JSON_PRETTY_PRINT) . "\n");
    }

    /** The drives that open an account: [{pub, added, seen, name}], oldest first. */
    public static function OfAccount(string $accountId): array
    {
        $out = [];
        foreach (glob(Config::Dir('devices') . '/*.json') ?: [] as $f)
        {
            $d = json_decode((string)@file_get_contents($f), true);
            if (is_array($d) && ($d['account'] ?? '') === $accountId)
                $out[] = ['pub' => $d['pub'], 'added' => $d['added'], 'seen' => $d['seen'], 'name' => $d['name'] ?? ''];
        }
        usort($out, fn($x, $y) => strcmp($x['added'], $y['added']));
        return $out;
    }

    /** A drive no longer opens the account, and the sessions it opened end now (the key it holds is the vault's own, unchanged: a lost drive calls for a new vault key, not only this). */
    public static function Remove(string $accountId, string $pub): void
    {
        $d = self::Of($pub);
        if ($d === null || $d['account'] !== $accountId)
            throw new \InvalidArgumentException('That drive doesn\'t open this account.');
        @unlink(self::File('devices', $pub));
        Sessions::EndDevice($accountId, $pub);
    }

    /** Every drive of an account, when the account goes. */
    public static function RemoveAll(string $accountId): void
    {
        foreach (self::OfAccount($accountId) as $d)
            @unlink(self::File('devices', $d['pub']));
    }

    public const TAKEN = 'That drive opens another account on this server already: remove it from that account first.';

    /** The sealed key as the page made it (device.js sealKey): a secretbox of a 32-byte key, and its nonce, in hex. */
    public static function CheckBox(mixed $box, mixed $nonce): void
    {
        if (!is_string($box) || !preg_match(self::BOX, $box) || !is_string($nonce) || !preg_match(self::NONCE, $nonce))
            throw new \InvalidArgumentException('The sealed key for the drive isn\'t one.');
    }

    public static function CheckPub(string $pub): string
    {
        $pub = strtolower(trim($pub));
        if (!preg_match(self::PUB, $pub))
            throw new \InvalidArgumentException('That isn\'t a drive\'s key.');
        return $pub;
    }

    private static function File(string $kind, string $pub): string
    {
        return Config::Dir($kind) . '/' . bin2hex(sodium_crypto_generichash(hex2bin($pub), hex2bin(Config::Get()['pepper']), 16)) . '.json';
    }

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
