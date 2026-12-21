<?php

/*
 * The PHP side of tests/js/compat.test.mjs: xe-agent's Vault (lib/Vault.php, the copy) making and opening what the
 * JavaScript core makes and opens, so the two formats are checked against each other on every test run.
 *
 *   php tests/js/oracle.php make <drive> <password> <item-password>   a vault with a plain and a locked item; prints {key}
 *   php tests/js/oracle.php open <drive> <password> <name> [<item-password>]   prints {meta, data (base64)}
 */

use XeAgent\Clock;
use XeAgent\Vault;

require __DIR__ . '/../../vendor/autoload.php';

Clock::$now = strtotime('2026-12-20 10:00:00 UTC');
Vault::$ops = 1;
Vault::$mem = 8192 * 1024;
const APP = 'com.acidtumbleweed.xevault';

try
{
    [, $cmd, $drive, $password] = $argv + [null, null, null, null];
    if ($cmd === 'make')
    {
        $key = Vault::Create($drive, $password);
        Vault::Seal($drive, $key, APP, 'plain', 'Plain ✓', "from php\n" . str_repeat('x', 1000));
        Vault::Seal($drive, $key, APP, 'locked', 'Locked', 'secret from php', Vault::NewItemLock($argv[4]));
        Vault::Seal($drive, $key, APP, 'empty', '', '');
        echo json_encode(['key' => bin2hex($key)]);
    }
    elseif ($cmd === 'open')
    {
        $key = Vault::Open($drive, $password);
        $r = Vault::Unseal($drive, $key, APP, $argv[4], $argv[5] ?? null);
        echo json_encode(['meta' => $r['meta'], 'data' => base64_encode($r['data'])]);
    }
    else
        throw new InvalidArgumentException('make or open');
}
catch (Throwable $e)
{
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
