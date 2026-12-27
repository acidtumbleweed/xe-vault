<?php

namespace XeVault\Web;

/** web/config.php, checked, and written (setup, the signup rule). XEVAULT_WEB_CONFIG=<file> names another (xe-developer's local server, tests). */
final class Config
{
    private static ?array $c = null;

    /** The config file: web/config.php, or the one XEVAULT_WEB_CONFIG names. */
    public static function File(): string
    {
        return getenv('XEVAULT_WEB_CONFIG') ?: dirname(__DIR__) . '/config.php';
    }

    public static function Get(): array
    {
        if (self::$c !== null)
            return self::$c;
        $file = self::File();
        if (!is_file($file))
            throw new \RuntimeException('xe-vault isn\'t set up on this server yet: web/config.php is missing (php web/bin/xevault setup).');
        // Read as it is now: PHP's compile cache would otherwise keep an edited config (xevault signup, say) for a while.
        if (function_exists('opcache_invalidate'))
            @opcache_invalidate($file, true);
        $c = require $file;
        if (!is_array($c) || !is_string($c['data'] ?? null) || $c['data'] === '' || !preg_match('~^[0-9a-f]{64}$~', (string)($c['pepper'] ?? '')))
            throw new \RuntimeException('web/config.php needs a data folder and a 64-hex pepper (php web/bin/xevault setup).');
        $c += ['quota' => 256 * 1024 * 1024, 'max_items' => 2100, 'max_accounts' => 100, 'session_idle' => 30, 'session_max' => 12, 'https' => true, 'signup' => 'invite', 'first_admin' => false];
        if (!in_array($c['signup'], ['open', 'invite', 'off'], true))
            throw new \RuntimeException('web/config.php: signup is open, invite or off.');
        if (!is_bool($c['first_admin']))
            throw new \RuntimeException('web/config.php: first_admin is true or false.');
        // How this server sends mail (the second sign-in step's codes): one of Mail's transports, or nothing.
        if (array_key_exists('mail', $c) && ($c['mail'] = Mail::Check($c['mail'])) === null)
            unset($c['mail']);
        $data = rtrim($c['data'], '/');
        if (!is_dir($data) || !is_writable($data))
        {
            // The sentence goes to whoever asked the page (a 503), so the path stays in the log.
            error_log("xe-vault: the data folder $data isn't there or can't be written.");
            throw new \RuntimeException('The data folder (`data` in web/config.php) isn\'t there or can\'t be written.');
        }
        // Under a web server only: in the CLI (xevault invite, in the project folder) there's no web root, and realpath('') would be the folder we're in.
        $doc = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
        $root = $doc === '' ? '' : (realpath($doc) ?: '');
        if ($root !== '' && str_starts_with(realpath($data) . '/', $root . '/'))
            throw new \RuntimeException('The data folder is inside the web root: move it outside (web/config.php).');
        $c['data'] = $data;
        return self::$c = $c;
    }

    /**
     * Writes the config: one setting a line, the data folder first, booleans as words; whole or not at all (a temp file,
     * then renamed), and the next Get() reads it. Setup writes the first one; `xevault signup` and the admin's Server
     * panel change the signup rule in it.
     */
    public static function Write(array $c): string
    {
        $file = self::File();
        $c = ['data' => $c['data'] ?? ''] + $c;
        $lines = '';
        foreach ($c as $k => $v)
            $lines .= '    ' . var_export($k, true) . ' => ' . (is_bool($v) ? ($v ? 'true' : 'false') : var_export($v, true)) . ",\n";
        $text = "<?php\n\n// xe-vault on the web (see config.example.php). Written by xe-vault: web/bin/xevault, or the admin's Server panel.\nreturn [\n$lines];\n";
        @mkdir(dirname($file), 0700, true);
        $tmp = "$file.tmp-" . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $text) !== strlen($text) || !@chmod($tmp, 0600) || !@rename($tmp, $file))
        {
            @unlink($tmp);
            throw new \RuntimeException("The config $file can't be written.");
        }
        if (function_exists('opcache_invalidate'))
            @opcache_invalidate($file, true);
        self::$c = null;
        return $file;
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
