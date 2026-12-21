<?php

namespace XeVault\Web;

/** web/config.php, checked. XEVAULT_WEB_CONFIG=<file> names another (tests). */
final class Config
{
    private static ?array $c = null;

    public static function Get(): array
    {
        if (self::$c !== null)
            return self::$c;
        $file = getenv('XEVAULT_WEB_CONFIG') ?: dirname(__DIR__) . '/config.php';
        if (!is_file($file))
            throw new \RuntimeException('xe-vault isn\'t set up on this server yet: web/config.php is missing (php web/bin/xevault setup).');
        // Read as it is now: PHP's compile cache would otherwise keep an edited config (xevault signup, say) for a while.
        if (function_exists('opcache_invalidate'))
            @opcache_invalidate($file, true);
        $c = require $file;
        if (!is_array($c) || !is_string($c['data'] ?? null) || $c['data'] === '' || !preg_match('~^[0-9a-f]{64}$~', (string)($c['pepper'] ?? '')))
            throw new \RuntimeException('web/config.php needs a data folder and a 64-hex pepper (php web/bin/xevault setup).');
        $c += ['quota' => 256 * 1024 * 1024, 'max_items' => 2100, 'max_accounts' => 100, 'session_idle' => 30, 'session_max' => 12, 'https' => true, 'signup' => 'invite'];
        if (!in_array($c['signup'], ['open', 'invite', 'off'], true))
            throw new \RuntimeException('web/config.php: signup is open, invite or off.');
        $data = rtrim($c['data'], '/');
        if (!is_dir($data) || !is_writable($data))
            throw new \RuntimeException("The data folder $data isn't there or can't be written.");
        // Under a web server only: in the CLI (xevault invite, in the project folder) there's no web root, and realpath('') would be the folder we're in.
        $doc = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
        $root = $doc === '' ? '' : (realpath($doc) ?: '');
        if ($root !== '' && str_starts_with(realpath($data) . '/', $root . '/'))
            throw new \RuntimeException('The data folder is inside the web root: move it outside (web/config.php).');
        $c['data'] = $data;
        return self::$c = $c;
    }

    /** A folder under the data folder, made if need be. */
    public static function Dir(string $name): string
    {
        $dir = self::Get()['data'] . "/$name";
        if (!is_dir($dir))
            @mkdir($dir, 0700, true);
        return $dir;
    }

    /** For tests: forget the config read. */
    public static function Reset(): void
    {
        self::$c = null;
    }
}
