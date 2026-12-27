<?php

namespace XeVault\Web;

use XeAgent\Clock;

/**
 * Who's signed in: a random token, a file named by the token's hash with the account and the times. The page on this
 * site gets the token in a cookie it can't read (HttpOnly, Secure, SameSite=Strict, __Host- behind HTTPS); an app on
 * another origin (the desktop app syncing a drive with this server) gets it in the answer and sends it back in the
 * header X-Xe-Vault-Token, and for such a request the cookie counts for nothing (`$tokenOnly`), so another site can
 * never act on a cookie. A session ends after `session_idle` minutes without a request, after `session_max` hours
 * whatever happens, when the page locks (/api/logout), when the password changes (every other session), or when the
 * admin removes the account. A session alone opens nothing: the key is in the page, and only while it's open.
 */
final class Sessions
{
    public const HEADER = 'HTTP_X_XE_VAULT_TOKEN';
    /** Set by the front controller for a request from another origin: the cookie is ignored, and Start() sets none. */
    public static bool $tokenOnly = false;
    private static ?array $current = null;
    private static bool $looked = false;

    public static function Cookie(): string
    {
        return Config::Get()['https'] ? '__Host-xv' : 'xv';
    }

    /** A new session for an account: the token, which goes out in the cookie too (unless $tokenOnly). $device: the drive (its public key) that signed in, if one did. Old sessions past their time are swept. */
    public static function Start(string $accountId, string $device = ''): string
    {
        self::Sweep();
        $token = bin2hex(random_bytes(32));
        $now = Clock::Now();
        self::Write(self::File($token), json_encode(['account' => $accountId, 'created' => $now, 'seen' => $now] + ($device !== '' ? ['device' => $device] : [])));
        if (!self::$tokenOnly)
            self::SetCookie($token, 0);
        self::$current = ['account' => $accountId, 'created' => $now, 'seen' => $now, 'token' => $token, 'header' => self::$tokenOnly];
        self::$looked = true;
        return $token;
    }

    /** The signed-in account's id, or null. The session's `seen` moves on (written once a minute at most). */
    public static function Current(): ?string
    {
        if (self::$looked)
            return self::$current['account'] ?? null;
        self::$looked = true;
        [$token, $header] = self::Given();
        if (!preg_match('~^[0-9a-f]{64}$~', $token))
            return null;
        $file = self::File($token);
        $s = json_decode((string)@file_get_contents($file), true);
        if (!is_array($s) || !self::Alive($s))
        {
            if (is_array($s))
                @unlink($file);
            return null;
        }
        if (Clock::Now() - (int)$s['seen'] > 60)
        {
            $s['seen'] = Clock::Now();
            self::Write($file, json_encode($s));
        }
        self::$current = $s + ['token' => $token, 'header' => $header];
        return $s['account'];
    }

    /** This session ends; the cookie is cleared. */
    public static function End(): void
    {
        [$token, $header] = self::Given();
        if (preg_match('~^[0-9a-f]{64}$~', $token))
            @unlink(self::File($token));
        if (!$header && !self::$tokenOnly)
            self::SetCookie('', 1);
        self::$current = null;
        self::$looked = true;
    }

    /** The token this request carries: [token, from the header?]. The header first; the cookie only for the page on this site. */
    private static function Given(): array
    {
        $h = (string)($_SERVER[self::HEADER] ?? '');
        if ($h !== '')
            return [$h, true];
        return [self::$tokenOnly ? '' : (string)($_COOKIE[self::Cookie()] ?? ''), false];
    }

    /** Every session of an account ends, except this one when $keepThis: how many ended. */
    public static function EndAll(string $accountId, bool $keepThis = false): int
    {
        $mine = $keepThis ? self::File(self::$current['token'] ?? '') : '';
        $n = 0;
        foreach (glob(Config::Dir('sessions') . '/*.json') ?: [] as $f)
        {
            $s = json_decode((string)@file_get_contents($f), true);
            if (is_array($s) && ($s['account'] ?? '') === $accountId && $f !== $mine && @unlink($f))
                $n++;
        }
        return $n;
    }

    /**
     * The sessions a drive opened on an account end (the drive was removed from it): how many. Not this one: whoever
     * is removing the drive from their own session is at the keyboard, and keeps it.
     */
    public static function EndDevice(string $accountId, string $device): int
    {
        $mine = self::File(self::$current['token'] ?? '');
        $n = 0;
        foreach (glob(Config::Dir('sessions') . '/*.json') ?: [] as $f)
        {
            $s = json_decode((string)@file_get_contents($f), true);
            if (is_array($s) && ($s['account'] ?? '') === $accountId && ($s['device'] ?? '') === $device && $f !== $mine && @unlink($f))
                $n++;
        }
        return $n;
    }

    private static function Alive(array $s): bool
    {
        $c = Config::Get();
        $now = Clock::Now();
        return $now - (int)($s['seen'] ?? 0) <= (int)$c['session_idle'] * 60 && $now - (int)($s['created'] ?? 0) <= (int)$c['session_max'] * 3600;
    }

    private static function Sweep(): void
    {
        foreach (glob(Config::Dir('sessions') . '/*.json') ?: [] as $f)
        {
            $s = json_decode((string)@file_get_contents($f), true);
            if (!is_array($s) || !self::Alive($s))
                @unlink($f);
        }
    }

    private static function File(string $token): string
    {
        return Config::Dir('sessions') . '/' . bin2hex(sodium_crypto_generichash($token, '', 16)) . '.json';
    }

    private static function SetCookie(string $value, int $expires): void
    {
        setcookie(self::Cookie(), $value, ['expires' => $expires, 'path' => '/', 'secure' => (bool)Config::Get()['https'], 'httponly' => true, 'samesite' => 'Strict']);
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
