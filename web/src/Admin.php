<?php

namespace XeVault\Web;

/**
 * The server's admin: one account, whose id is in <data>/admin. Signed in, the admin's page has the Server panel (who
 * may make an account, invite codes, the accounts), the same things web/bin/xevault does on the server. The admin's
 * account is made at setup (`xevault setup` asks the name and password, on the server's own terminal), or named later
 * (`xevault admin <name>`), or, when the config says `first_admin`, is the first account made on the page: a server
 * on your own computer (xe-developer's Serve). An admin is an account like any other: no vault is open to it.
 */
final class Admin
{
    /** The admin's account, or null when there's none (or its account is gone). */
    public static function Get(): ?array
    {
        $id = trim((string)@file_get_contents(self::File()));
        return $id === '' ? null : Accounts::ById($id);
    }

    public static function Is(string $id): bool
    {
        return (self::Get()['id'] ?? null) === $id;
    }

    /** The account named is the admin now (there's one at a time). */
    public static function Set(string $name): array
    {
        $a = Accounts::ByName($name) ?? throw new \InvalidArgumentException("There's no account called $name.");
        $tmp = self::File() . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $a['id']) !== strlen($a['id']) || !@rename($tmp, self::File()))
        {
            @unlink($tmp);
            throw new \RuntimeException('The server couldn\'t write to its data folder.');
        }
        @chmod(self::File(), 0600);
        return $a;
    }

    /** Whether the next account made becomes the admin: the config says first_admin, and there's none yet. */
    public static function Vacant(): bool
    {
        return Config::Get()['first_admin'] && self::Get() === null;
    }

    /** A new account takes the admin's place when it's vacant: an exclusive create, so of two joins at once one gets it. */
    public static function Claim(string $id): bool
    {
        if (!self::Vacant())
            return false;
        if (is_file(self::File()))
            @unlink(self::File());
        $fh = @fopen(self::File(), 'x');
        if ($fh === false)
            return false;
        fwrite($fh, $id);
        fclose($fh);
        @chmod(self::File(), 0600);
        return true;
    }

    /** No admin (the admin's account was removed). */
    public static function Clear(): void
    {
        @unlink(self::File());
    }

    private static function File(): string
    {
        return Config::Get()['data'] . '/admin';
    }
}
