<?php

namespace XeVault\Web;

use XeAgent\Clock;

/**
 * Slowing down guessing: a counter per key (a name being signed in to, an address) in a file. After `free` failures
 * the key waits: 1 minute, then 2, 4, 8… up to an hour, for each failure beyond. A success clears the key's count.
 */
final class Limits
{
    /** Throws (a Wait, for a 429) when the key is waiting. */
    public static function Check(string $key, int $free = 5): void
    {
        $l = self::Read($key);
        if ($l['until'] > Clock::Now())
            throw new Wait('Too many tries: wait ' . max(1, (int)ceil(($l['until'] - Clock::Now()) / 60)) . ' minute(s) and try again.');
    }

    public static function Fail(string $key, int $free = 5): void
    {
        $l = self::Read($key);
        $l['fails']++;
        if ($l['fails'] > $free)
            $l['until'] = Clock::Now() + min(3600, 60 * 2 ** min(20, $l['fails'] - $free - 1));
        @file_put_contents(self::File($key), json_encode($l), LOCK_EX);
    }

    public static function Clear(string $key): void
    {
        @unlink(self::File($key));
    }

    private static function Read(string $key): array
    {
        $l = json_decode((string)@file_get_contents(self::File($key)), true);
        $l = is_array($l) ? $l : [];
        // A count older than an hour starts over.
        if ((int)($l['at'] ?? 0) < Clock::Now() - 3600)
            $l = [];
        return ['fails' => (int)($l['fails'] ?? 0), 'until' => (int)($l['until'] ?? 0), 'at' => Clock::Now()];
    }

    private static function File(string $key): string
    {
        return Config::Dir('limits') . '/' . bin2hex(sodium_crypto_generichash($key, '', 16)) . '.json';
    }
}
