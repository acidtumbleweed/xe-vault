<?php

namespace XeAgent;

/**
 * The one piece of xe-agent that lib/Vault.php needs: a copy of its Clock::Now (the rest of xe-agent's Clock is about
 * budgets, which xe-vault has none of). Tests set $now.
 */
final class Clock
{
    public static ?int $now = null;

    public static function Now(): int
    {
        return self::$now ?? time();
    }
}
