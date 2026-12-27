<?php

/*
 * xe-vault on the web: php tests/web.php (tests/run.php runs it too). Accounts (the signup rules: invite, open, off),
 * the admin, sessions and limits on a temp data folder, then the routes on php -S: an invite, joining with a head the
 * page would make, signing in (and failing, and being slowed), the items behind the session, stale writes, the quota,
 * the admin's routes, a password change that ends other sessions, signing out, the headers; then the CLI's setup.
 */

use XeAgent\Clock;
use XeAgent\Vault;
use XeVault\Items;
use XeVault\Web\Accounts;
use XeVault\Web\Admin;
use XeVault\Web\Devices;
use XeVault\Web\Config;
use XeVault\Web\Gone;
use XeVault\Web\Limits;
use XeVault\Web\Mail;
use XeVault\Web\Second;
use XeVault\Web\Wait;

require __DIR__ . '/../web/autoload.php';
if (!function_exists('test'))
    require __DIR__ . '/lib.php';

$tmp = sys_get_temp_dir() . '/xe-vault-web-test-' . getmypid();
@mkdir("$tmp/data", 0700, true);
register_shutdown_function(fn() => exec('rm -rf ' . escapeshellarg($tmp)));
Clock::$now = strtotime('2026-12-20 10:00:00 UTC');
Vault::$ops = 1;
Vault::$mem = 8192 * 1024;
$pepper = bin2hex(random_bytes(32));
/** This test's config, with $over on top of it, in place (Config forgets what it read). */
function web_config(array $over = []): void
{
    global $tmp, $pepper;
    @mkdir("$tmp/outbox", 0700, true);
    $c = $over + ['data' => "$tmp/data", 'pepper' => $pepper, 'quota' => 200000, 'max_items' => 4, 'session_idle' => 30, 'session_max' => 12, 'https' => false,
        'mail' => ['transport' => 'folder', 'dir' => "$tmp/outbox"]];
    file_put_contents("$tmp/config.php", '<?php return ' . var_export($c, true) . ';');
    Config::Reset();
}
web_config();
putenv("XEVAULT_WEB_CONFIG=$tmp/config.php");
defined('PW') || define('PW', 'correct horse battery staple');

/** The last mail the folder transport wrote (headers and body), and how many there are. */
function last_mail(): string
{
    global $tmp;
    $files = glob("$tmp/outbox/*.eml") ?: [];
    sort($files);
    return $files ? (string)file_get_contents(end($files)) : '';
}
function mails(): int
{
    global $tmp;
    return count(glob("$tmp/outbox/*.eml") ?: []);
}
/** The six-digit code in a mail. */
function code_in(string $mail): string
{
    preg_match('~\b(\d{6})\b~', $mail, $m);
    return $m[1] ?? '';
}

/** A vault's head and key, as the page makes them (here: xe-agent's PHP on a scratch folder), and the sign-in secret for the password. */
function vault_for(string $password): array
{
    global $tmp;
    $scratch = "$tmp/scratch-" . bin2hex(random_bytes(3));
    mkdir($scratch);
    $key = Vault::Create($scratch, $password);
    $head = Vault::Head($scratch);
    $pw = sodium_crypto_pwhash(32, $password, hex2bin($head['kdf']['salt']), (int)$head['kdf']['ops'], (int)$head['kdf']['mem'], SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    $secret = bin2hex(sodium_crypto_generichash('xe-vault web sign-in v1', $pw, 32));
    return [$head, $key, $secret, $scratch];
}
/** A drive's identity for a server, as public/js/device.js makes it from the vault key: [pub (hex), sign(text) → hex, seal(accountKey) → [box, nonce]]. */
function device_for(string $key): array
{
    $kp = sodium_crypto_sign_seed_keypair(sodium_crypto_generichash('xe-vault device v1', $key, SODIUM_CRYPTO_SIGN_SEEDBYTES));
    $sk = sodium_crypto_sign_secretkey($kp);
    $boxKey = sodium_crypto_generichash('xe-vault device box v1', $key, SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    return [bin2hex(sodium_crypto_sign_publickey($kp)), fn(string $text) => bin2hex(sodium_crypto_sign_detached($text, $sk)),
        function (string $accountKey) use ($boxKey): array {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            return [bin2hex(sodium_crypto_secretbox($accountKey, $nonce, $boxKey)), bin2hex($nonce)];
        }];
}
/** An item's text as xe-agent's Vault writes it. */
function web_item_text(string $scratch, string $key, string $name, string $data): string
{
    Vault::Seal($scratch, $key, Items::APP, $name, $name === 'passwords' ? 'Passwords' : 'File', $data);
    return file_get_contents("$scratch/xe-vault/" . Items::APP . "/$name.xev");
}

test('the config: read from the folder it is in (the CLI in the project, the data folder under it), refused under a web root', function () use ($tmp) {
    $was = getcwd();
    chdir($tmp);
    Config::Reset();
    same("$tmp/data", Config::Get()['data'], 'the CLI, run where the data folder is: no web root to be inside of');
    $_SERVER['DOCUMENT_ROOT'] = $tmp;
    Config::Reset();
    rejected(fn() => Config::Get(), 'inside the web root');
    unset($_SERVER['DOCUMENT_ROOT']);
    chdir($was);
    web_config(['first_admin' => 'yes']);
    rejected(fn() => Config::Get(), 'first_admin is true or false');
    web_config();
    same([false, 'invite'], [Config::Get()['first_admin'], Config::Get()['signup']], 'the defaults');
    // Written: the data folder first, booleans as words, read back the same; the next Get() sees it.
    web_config(['mail' => 'yes']);
    rejected(fn() => Config::Get(), 'mail needs a transport');
    web_config(['mail' => ['transport' => 'smtp', 'host' => 'smtp.example.com']]);
    rejected(fn() => Config::Get(), 'needs port');
    web_config(['mail' => ['transport' => 'php', 'from' => 'not an address']]);
    rejected(fn() => Config::Get(), 'sender address');
    web_config(['mail' => null]);
    ok(!isset(Config::Get()['mail']), 'null = none');
    web_config();
    same('folder', Config::Get()['mail']['transport']);
    Config::Write(['signup' => 'open', 'first_admin' => true] + Config::Get());
    $text = file_get_contents("$tmp/config.php");
    ok(str_starts_with($text, "<?php\n") && preg_match("~^    'data' => ~m", $text) && str_contains($text, "'first_admin' => true,") && str_contains($text, "'https' => false,"), $text);
    same(['open', true, 200000], [Config::Get()['signup'], Config::Get()['first_admin'], Config::Get()['quota']]);
    web_config();
});

test('accounts: the signup rules (invite: a code, used once; open; off), signed in with the right secret only; the kdf answer gives nothing away', function () {
    // The default rule, invite: a code for one account, whatever name the person chooses.
    same('invite', Config::Get()['signup']);
    $code = Accounts::Invite();
    ok(preg_match('~^[A-Za-z0-9_-]{16}$~', $code) === 1, $code);
    same(['expires'], array_keys(Accounts::InviteOf($code)));
    same(['expires'], array_keys(Accounts::InviteOf(" $code ")), 'spaces around it are fine');
    rejected(fn() => Accounts::InviteOf('made-up-code-made-up'), 'isn\'t one of this server\'s');
    rejected(fn() => Accounts::InviteOf('short'), 'isn\'t an invite code');
    [$head, $key, $secret] = vault_for(PW);
    rejected(fn() => Accounts::Join('x', $code, $head, $secret), 'A name is');
    rejected(fn() => Accounts::Join('Bad Name!', $code, $head, $secret), 'A name is');
    rejected(fn() => Accounts::Join('Ann', null, $head, $secret), 'invite code is needed');
    rejected(fn() => Accounts::Join('Ann', '', $head, $secret), 'invite code is needed');
    rejected(fn() => Accounts::Join('Ann', 'made-up-code-made-up', $head, $secret), 'isn\'t one of this server\'s');
    rejected(fn() => Accounts::Join('Ann', $code, ['junk' => 1], $secret), 'isn\'t a vault\'s head');
    rejected(fn() => Accounts::Join('Ann', $code, $head, 'nothex'), 'isn\'t one');
    same(['expires'], array_keys(Accounts::InviteOf($code)), 'a join that failed gave the code back');
    $a = Accounts::Join('Ann', $code, $head, $secret);
    same(['id', 'name', 'created', 'verifier'], array_keys($a));
    same('ann', $a['name'], 'lower-cased');
    ok($a['verifier'] !== $secret, 'the verifier isn\'t the secret itself');
    same($head, Vault::Head(Accounts::Root($a['id'])), 'the vault\'s head, as given');
    ok(is_file(Accounts::Root($a['id']) . '/xe-vault/README.txt'));
    rejected(fn() => Accounts::Join('bob', $code, $head, $secret), 'used already');
    rejected(fn() => Accounts::InviteOf($code), 'used already');
    $code2 = Accounts::Invite();
    rejected(fn() => Accounts::Join('ann', $code2, $head, $secret), 'taken');
    same(['expires'], array_keys(Accounts::InviteOf($code2)), 'the code is still good after a taken name');
    same([], glob(Config::Dir('invites') . '/*.taken-*'), 'nothing half-taken left behind');
    same($a['id'], Accounts::ByName('Ann')['id']);
    same(null, Accounts::ByName('bob'));
    // Open: no code needed; one given must still be real, and is used up.
    web_config(['signup' => 'open']);
    same('carol', Accounts::Join('Carol', null, $head, $secret)['name']);
    rejected(fn() => Accounts::Join('dave', 'made-up-code-made-up', $head, $secret), 'isn\'t one of this server\'s');
    same('dave', Accounts::Join('dave', $code2, $head, $secret)['name']);
    rejected(fn() => Accounts::InviteOf($code2), 'used already');
    // Off: nobody, code or not. And the room for accounts.
    web_config(['signup' => 'off']);
    $code3 = Accounts::Invite();
    rejected(fn() => Accounts::Join('erin', $code3, $head, $secret), 'isn\'t taking new accounts');
    rejected(fn() => Accounts::Join('erin', null, $head, $secret), 'isn\'t taking new accounts');
    web_config(['signup' => 'open', 'max_accounts' => 3]);
    rejected(fn() => Accounts::Join('erin', null, $head, $secret), 'as many accounts as it takes');
    web_config(['signup' => 'bogus']);
    rejected(fn() => Config::Get(), 'open, invite or off');
    web_config();
    Accounts::Remove('carol');
    Accounts::Remove('dave');
    // Signing in.
    same('ann', Accounts::Login('ann', $secret)['name']);
    same('2026-12-20T10:00:00Z', Accounts::ByName('ann')['seen']);
    rejected(fn() => Accounts::Login('ann', bin2hex(random_bytes(32))), 'isn\'t right');
    rejected(fn() => Accounts::Login('ann', 'junk'), 'isn\'t right');
    rejected(fn() => Accounts::Login('bob', $secret), 'isn\'t right');
    rejected(fn() => Accounts::Login('Bad Name!', $secret), 'isn\'t right');
    // The kdf answer: an account's own salt, a steady made-up one for anyone else, the same shape.
    same(['salt' => $head['kdf']['salt'], 'ops' => 1, 'mem' => 8388608], Accounts::Kdf('ann'));
    $fake = Accounts::Kdf('bob');
    same(['salt', 'ops', 'mem'], array_keys($fake));
    same($fake, Accounts::Kdf('BOB'));
    ok($fake['salt'] !== Accounts::Kdf('carol')['salt']);
    // An expired invite.
    $old = Accounts::Invite(1);
    Clock::$now += 2 * 86400;
    rejected(fn() => Accounts::InviteOf($old), 'expired');
    rejected(fn() => Accounts::Join('late', $old, $head, $secret), 'expired');
    Clock::$now -= 2 * 86400;
    // The list, and removal.
    same(['ann'], array_column(Accounts::All(), 'name'));
    Accounts::Remove('ann');
    same([], Accounts::All());
    same(null, Accounts::ByName('ann'));
    rejected(fn() => Accounts::Remove('ann'), 'no account');
});

test('the admin: one account, named in the data folder; set by name; the first account made takes the place only when the config says so; gone with the account; a vault made here at setup', function () use ($tmp) {
    web_config(['signup' => 'open']);
    same(null, Admin::Get());
    ok(!Admin::Vacant(), 'first_admin is off by default: nobody takes the place by being first');
    [$head, , $secret] = vault_for(PW);
    $a = Accounts::Join('ann', null, $head, $secret);
    ok(!Admin::Claim($a['id']));
    same(null, Admin::Get());
    web_config(['signup' => 'open', 'first_admin' => true]);
    ok(Admin::Vacant());
    ok(Admin::Claim($a['id']), 'the first account takes it');
    same('ann', Admin::Get()['name']);
    ok(Admin::Is($a['id']) && !Admin::Is('0000000000000000') && !Admin::Vacant());
    $b = Accounts::Join('bob', null, $head, $secret);
    ok(!Admin::Claim($b['id']), 'the place is taken');
    same(['ann' => true, 'bob' => false], array_column(Accounts::All(), 'admin', 'name'));
    same('bob', Admin::Set('Bob')['name'], 'named by hand, whatever the case');
    same(['ann' => false, 'bob' => true], array_column(Accounts::All(), 'admin', 'name'));
    rejected(fn() => Admin::Set('nobody'), 'no account called nobody');
    Accounts::Remove('bob');
    same(null, Admin::Get(), 'the admin removed: there is none');
    ok(Admin::Vacant() && Admin::Claim($a['id']), 'and the place can be taken again');
    Admin::Clear();
    same(null, Admin::Get());
    // The admin's vault at setup: made here with the password typed at the terminal, as the page would make it.
    [$h, $s] = Accounts::VaultFor('a password typed at setup');
    $scratch = "$tmp/setup-vault";
    mkdir("$scratch/xe-vault", 0700, true);
    file_put_contents("$scratch/xe-vault/vault.json", json_encode($h));
    same(32, strlen(Vault::Open($scratch, 'a password typed at setup')), 'the password opens it');
    rejected(fn() => Vault::Open($scratch, 'another password'), 'doesn\'t open');
    $pw = sodium_crypto_pwhash(32, 'a password typed at setup', hex2bin($h['kdf']['salt']), (int)$h['kdf']['ops'], (int)$h['kdf']['mem'], SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    same(bin2hex(sodium_crypto_generichash('xe-vault web sign-in v1', $pw, 32)), $s, 'the sign-in secret is the page\'s formula');
    same([], glob(sys_get_temp_dir() . '/xe-vault-setup-*') ?: [], 'the scratch folder is gone');
    rejected(fn() => Accounts::VaultFor('short'), 'at least 10');
    $c = Accounts::Create('carol', $h, $s);
    same($c['id'], Accounts::Login('carol', $s)['id'], 'the account made at setup signs in');
    same(1, count(array_filter(Accounts::All(), fn($x) => $x['name'] === 'carol')));
    // Invites waiting: counted, the expired swept (the accounts test left a few behind: cleared first).
    foreach (glob(Config::Dir('invites') . '/*') ?: [] as $f)
        unlink($f);
    same(0, Accounts::Invites());
    Accounts::Invite(2);
    $old = Accounts::Invite(1);
    same(2, Accounts::Invites());
    Clock::$now += 86400 + 1;
    same(1, Accounts::Invites());
    rejected(fn() => Accounts::InviteOf($old), 'isn\'t one of this server\'s');
    Clock::$now = strtotime('2026-12-20 10:00:00 UTC');
    Accounts::Remove('ann');
    Accounts::Remove('carol');
    foreach (glob(Config::Dir('invites') . '/*') ?: [] as $f)
        unlink($f);
    web_config();
});

test('devices: a challenge signed under the host, used once; a drive linked to one account, listed, removed; gone with the account', function () {
    web_config();
    foreach (Accounts::All() as $row)
        Accounts::Remove($row['name']);
    [$head, $key, $secret] = vault_for(PW);
    $a = Accounts::Create('dana', $head, $secret);
    [$pub, $sign, $seal] = device_for($key);
    rejected(fn() => Devices::Challenge('not a key'), 'drive\'s key');
    $c = Devices::Challenge($pub);
    ok(preg_match('~^[0-9a-f]{32}$~', $c) === 1, $c);
    $v2 = fn(string $action, string $host, string $c) => $sign("xe-vault device v2\n$action\n$host\n$c");
    rejected(fn() => Devices::Verify($pub, $v2('login', 'other.example', $c), 'vault.example'), 'signature');
    rejected(fn() => Devices::Verify($pub, $v2('login', 'vault.example', $c), 'vault.example'), 'took too long');
    $c = Devices::Challenge($pub);
    rejected(fn() => Devices::Verify($pub, $v2('join', 'vault.example', $c), 'vault.example', 'login'), 'signature');
    $c = Devices::Challenge($pub);
    Devices::Verify($pub, $v2('login', 'vault.example', $c), 'vault.example');
    rejected(fn() => Devices::Verify($pub, $v2('login', 'vault.example', $c), 'vault.example'), 'took too long');
    $c = Devices::Challenge($pub);
    Devices::Verify($pub, $v2('link', 'vault.example', $c), 'vault.example', 'link');
    $c = Devices::Challenge($pub);
    Devices::Verify($pub, $sign("xe-vault device login v1\nvault.example\n$c"), 'vault.example', 'join');
    $c = Devices::Challenge($pub);
    Clock::$now += 121;
    rejected(fn() => Devices::Verify($pub, $v2('login', 'vault.example', $c), 'vault.example'), 'took too long');
    Clock::$now -= 121;
    rejected(fn() => Devices::Verify($pub, 'zz', 'vault.example'), 'took too long');
    same(null, Devices::Of($pub));
    [$box, $nonce] = $seal($key);
    rejected(fn() => Devices::Link($a['id'], $pub, 'short', $nonce), 'sealed key');
    $d = Devices::Link($a['id'], $pub, $box, $nonce, " My\x00 stick ");
    same([$pub, $a['id'], $box, $nonce, '2026-12-20T10:00:00Z', '', 'My stick'], [$d['pub'], $d['account'], $d['box'], $d['nonce'], $d['added'], $d['seen'], $d['name']]);
    same($d, Devices::Of($pub));
    same([['pub' => $pub, 'added' => '2026-12-20T10:00:00Z', 'seen' => '', 'name' => 'My stick']], Devices::OfAccount($a['id']));
    $b = Accounts::Create('bo', vault_for('another password x')[0], bin2hex(random_bytes(32)));
    rejected(fn() => Devices::Link($b['id'], $pub, $box, $nonce), 'another account');
    same([], Devices::OfAccount($b['id']));
    [$box2, $nonce2] = $seal($key);
    $d2 = Devices::Link($a['id'], $pub, $box2, $nonce2);
    same(['2026-12-20T10:00:00Z', $box2, 'My stick'], [$d2['added'], $d2['box'], $d2['name']], 'linked again: a new box, the first date and the name kept');
    Clock::$now += 60;
    Devices::Seen($d2);
    same('2026-12-20T10:01:00Z', Devices::Of($pub)['seen']);
    Clock::$now -= 60;
    rejected(fn() => Devices::Remove($b['id'], $pub), 'doesn\'t open this account');
    [$pub2, , $seal2] = device_for(random_bytes(32));
    [$bx, $nn] = $seal2($key);
    Devices::Link($a['id'], $pub2, $bx, $nn);
    same(2, count(Devices::OfAccount($a['id'])));
    Devices::Remove($a['id'], $pub2);
    same([$pub], array_column(Devices::OfAccount($a['id']), 'pub'));
    Accounts::Remove('dana');
    same(null, Devices::Of($pub), 'gone with the account');
    // Challenges can't pile up: past their time they go; one address has so many waiting at most (asking again for the same
    // drive replaces its challenge, and doesn't count), and the server in all.
    $before = count(glob(Config::Dir('challenges') . '/*.json'));
    for ($i = 0; $i < 5; $i++)
        Devices::Challenge(bin2hex(random_bytes(32)));
    same($before + 5, count(glob(Config::Dir('challenges') . '/*.json')));
    Clock::$now += 121;
    Devices::Challenge($pub);
    same(1, count(glob(Config::Dir('challenges') . '/*.json')), 'the old ones swept');
    Clock::$now -= 121;
    [$each, $all] = [Devices::$maxWaitingEach, Devices::$maxWaiting];
    [Devices::$maxWaitingEach, Devices::$maxWaiting] = [5, 12];
    Devices::Challenge($pub, '10.0.0.9');
    for ($i = 0; $i < 4; $i++)
        Devices::Challenge(bin2hex(random_bytes(32)), '10.0.0.9');
    rejected(fn() => Devices::Challenge(bin2hex(random_bytes(32)), '10.0.0.9'), 'from this address', Wait::class);
    Devices::Challenge($pub, '10.0.0.9');
    same(5, count(glob(Config::Dir('challenges') . '/*.json')), 'the same drive asking again replaces its own');
    for ($i = 0; $i < 5; $i++)
        Devices::Challenge(bin2hex(random_bytes(32)), '10.0.0.10');
    for ($i = 0; $i < 2; $i++)
        Devices::Challenge(bin2hex(random_bytes(32)), '10.0.0.11');
    rejected(fn() => Devices::Challenge(bin2hex(random_bytes(32)), '10.0.0.12'), 'busy', Wait::class);
    same(12, count(glob(Config::Dir('challenges') . '/*.json')));
    Clock::$now += 121;
    Devices::Challenge(bin2hex(random_bytes(32)), '10.0.0.9');
    same(1, count(glob(Config::Dir('challenges') . '/*.json')), 'two minutes on, all of them ran out');
    Clock::$now -= 121;
    [Devices::$maxWaitingEach, Devices::$maxWaiting] = [$each, $all];
    foreach (glob(Config::Dir('challenges') . '/*.json') as $f)
        unlink($f);
    Accounts::Remove('bo');
    // A new name for an account: the index moves, the id stays; a taken name is refused.
    $a = Accounts::Create('temp-name', vault_for('yet another one!')[0], bin2hex(random_bytes(32)));
    $b = Accounts::Create('taken', vault_for('and one more…!')[0], bin2hex(random_bytes(32)));
    rejected(fn() => Accounts::Rename($a, 'taken'), 'taken');
    rejected(fn() => Accounts::Rename($a, 'A B'), 'name');
    $a2 = Accounts::Rename($a, 'Dana.two');
    same([$a['id'], 'dana.two'], [$a2['id'], $a2['name']]);
    same($a['id'], Accounts::ByName('dana.two')['id']);
    same(null, Accounts::ByName('temp-name'));
    same(['dana.two', 'taken'], array_column(Accounts::All(), 'name'));
    Accounts::Remove('dana.two');
    Accounts::Remove('taken');
});

test('limits: after five misses a key waits, longer each time; a success clears it', function () {
    Limits::Check('name:x');
    for ($i = 0; $i < 5; $i++)
        Limits::Fail('name:x');
    Limits::Check('name:x');
    Limits::Fail('name:x');
    rejected(fn() => Limits::Check('name:x'), 'wait 1 minute', Wait::class);
    Clock::$now += 61;
    Limits::Check('name:x');
    Limits::Fail('name:x');
    rejected(fn() => Limits::Check('name:x'), 'wait 2 minute', Wait::class);
    Limits::Clear('name:x');
    Limits::Check('name:x');
    Clock::$now = strtotime('2026-12-20 10:00:00 UTC');
    // The files of counts that no longer count are swept, on a failure, once in ten minutes.
    foreach (glob(Config::Dir('limits') . '/*.json') as $f)
        unlink($f);
    Limits::Sweep(true);
    Limits::Fail('name:old');
    Limits::Fail('name:older');
    same(2, count(glob(Config::Dir('limits') . '/*.json')));
    Clock::$now += 7200;
    Limits::Fail('name:new');
    same(1, count(glob(Config::Dir('limits') . '/*.json')), 'two hours on: the stale counts are swept, the new one stays');
    Clock::$now -= 7200;
    foreach (glob(Config::Dir('limits') . '/*.json') as $f)
        unlink($f);
});

test('mail: the folder transport writes the message; SMTP talks to a server (a fake one here: EHLO, AUTH LOGIN, the envelope, a dot-stuffed message, QUIT) and refuses to go on with a wrong password; addresses checked and hinted', function () use ($tmp) {
    same('j***@example.com', Mail::Hint('jeff@example.com'));
    same('Jeff@Example.com', Mail::CheckAddress(' Jeff@Example.com '));
    foreach (['', 'jeff', 'jeff@', '@example.com', "jeff@example.com\nBcc: x@y.z", 'jeff@example.com, bob@example.com', str_repeat('a', 250) . '@x.com'] as $bad)
        rejected(fn() => Mail::CheckAddress($bad), 'isn\'t one', InvalidArgumentException::class);
    ok(Mail::Ready());
    $before = mails();
    Mail::Send('ann@example.com', 'Hello ✓ there', "Line one.\n.a line that starts with a dot\nBye\n\n");
    same($before + 1, mails());
    $mail = last_mail();
    ok(str_contains($mail, "To: ann@example.com\r\n") && str_contains($mail, 'Subject: =?UTF-8?B?' . base64_encode('Hello ✓ there') . "?=\r\n") && str_contains($mail, "From: xe-vault <xe-vault@localhost>\r\n"), $mail);
    ok(str_ends_with($mail, "\r\n\r\nLine one.\r\n.a line that starts with a dot\r\nBye\r\n"), json_encode($mail));
    // SMTP against the fake server: the dialogue it logs.
    $fake = function (string $pass) use ($tmp): array {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(stream_socket_get_name($sock, false), strrpos(stream_socket_get_name($sock, false), ':') + 1);
        fclose($sock);
        $log = "$tmp/smtp-$port.log";
        $proc = proc_open(['php', 'tests/smtp-fake.php', (string)$port, $log], [], $pipes, dirname(__DIR__));
        for ($i = 0; $i < 100; $i++)
        {
            usleep(20_000);
            if (@fsockopen('127.0.0.1', $port, $c, $m, 0.2))
                break;
        }
        web_config(['mail' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => $port, 'user' => 'vault@example.com', 'pass' => $pass, 'from' => 'vault@example.com', 'name' => 'The vault']]);
        $e = null;
        try { Mail::Send('ann@example.com', 'Your code', "123456 is your code.\n.dot\n"); }
        catch (\Throwable $e) { }
        proc_close($proc);
        return [$e, (string)@file_get_contents($log)];
    };
    [$e, $log] = $fake('sekret');
    same(null, $e?->getMessage());
    foreach (["C: EHLO ", "C: AUTH LOGIN\n", 'C: ' . base64_encode('vault@example.com') . "\n", 'C: ' . base64_encode('sekret') . "\n", "C: MAIL FROM:<vault@example.com>\n", "C: RCPT TO:<ann@example.com>\n", "C: DATA\n",
        "D: From: The vault <vault@example.com>\n", "D: To: ann@example.com\n", "D: Subject: Your code\n", "D: Content-Type: text/plain; charset=utf-8\n", "D: \nD: 123456 is your code.\nD: ..dot\nD: .\n", "C: QUIT\n"] as $want)
        ok(str_contains($log, $want), "the dialogue lacks " . json_encode($want) . ":\n$log");
    [$e, $log] = $fake('wrong');
    ok($e !== null && str_contains($e->getMessage(), 'password') && str_contains($e->getMessage(), '535'), (string)$e?->getMessage());
    ok(!str_contains($log, 'MAIL FROM'), 'nothing sent after the refusal');
    web_config();
    rejected(fn() => Mail::Send('nope', 'x', 'y'), 'isn\'t one');
});

test('the second step: an address and a code mailed to it, the code back turns it on; a sign-in then gets a code (one at a time, five tries, ten minutes), the mails per account counted; off again; the address sealed', function () {
    web_config();
    [$head, , $secret] = vault_for(PW);
    $a = Accounts::Create('sue', $head, $secret);
    same(null, Second::Of($a));
    rejected(fn() => Second::Ask($a, 'not an address', 'vault.test'), 'isn\'t one');
    $before = mails();
    $ask = Second::Ask($a, ' Sue@Example.com ', 'vault.test');
    same(['pending', 'hint'], array_keys($ask));
    same('S***@Example.com', $ask['hint']);
    same($before + 1, mails());
    $mail = last_mail();
    $code = code_in($mail);
    ok(preg_match('~^\d{6}$~', $code) === 1, $mail);
    ok(str_contains($mail, "To: Sue@Example.com\r\n") && str_contains($mail, "Subject: $code is your xe-vault code") && str_contains($mail, "$code is your code to turn on the second sign-in step for sue on vault.test."), $mail);
    rejected(fn() => Second::Confirm($a, 'nonsense', $code), 'send a new one', Gone::class);
    rejected(fn() => Second::Confirm($a, $ask['pending'], '12345'), '4 tries left', InvalidArgumentException::class);
    rejected(fn() => Second::Confirm($a, $ask['pending'], $code === '000000' ? '000001' : '000000'), '3 tries left');
    $a = Second::Confirm($a, $ask['pending'], " $code ");
    same(['kind' => 'email', 'hint' => 'S***@Example.com'], Second::Of($a));
    same(['kind' => 'email', 'hint' => 'S***@Example.com'], Second::Of(Accounts::ByName('sue')), 'written');
    $raw = (string)file_get_contents(Accounts::Root($a['id']) . '/account.json');
    ok(!str_contains(strtolower($raw), 'example.com'), 'the address isn\'t in the clear: ' . $raw);
    same('Sue@Example.com', Second::Open($a['second']['to']));
    rejected(fn() => Second::Open('deadbeef'), 'pepper changed');
    rejected(fn() => Second::Confirm($a, $ask['pending'], $code), 'send a new one', Gone::class);
    // A sign-in: the code mailed once; another sign-in meanwhile gets the same pending step and no mail.
    $n = mails();
    $b = Second::Begin($a, 'vault.test');
    same(['second' => 'email', 'hint' => 'S***@Example.com', 'sent' => true], array_diff_key($b, ['pending' => 1]));
    ok(preg_match('~^[0-9a-f]{16}:[0-9a-f]{32}$~', $b['pending']) === 1, $b['pending']);
    same($n + 1, mails());
    $mail = last_mail();
    ok(str_contains($mail, code_in($mail) . ' is your code to sign in to vault.test as sue.'), $mail);
    $again = Second::Begin($a, 'vault.test');
    same([$b['pending'], false], [$again['pending'], $again['sent']]);
    same($n + 1, mails(), 'nothing more mailed');
    rejected(fn() => Second::Finish('nonsense', code_in($mail)), 'sign in again', Gone::class);
    rejected(fn() => Second::Finish(bin2hex(random_bytes(8)) . ':' . bin2hex(random_bytes(16)), code_in($mail)), 'sign in again', Gone::class);
    for ($i = 4; $i >= 1; $i--)
        rejected(fn() => Second::Finish($b['pending'], '999999'), "$i " . ($i === 1 ? 'try' : 'tries') . ' left');
    rejected(fn() => Second::Finish($b['pending'], '999999'), 'sign in again', Gone::class);
    rejected(fn() => Second::Finish($b['pending'], code_in($mail)), 'sign in again', Gone::class);
    // Burned: the next sign-in mails a new code.
    $c = Second::Begin($a, 'vault.test');
    ok($c['pending'] !== $b['pending'] && $c['sent'], json_encode($c));
    same($n + 2, mails());
    same($a['id'], Second::Finish($c['pending'], code_in(last_mail())));
    rejected(fn() => Second::Finish($c['pending'], code_in(last_mail())), 'sign in again', Gone::class);
    // Ten minutes on, a code is gone.
    $d = Second::Begin($a, 'vault.test');
    Clock::$now += Second::TTL + 1;
    rejected(fn() => Second::Finish($d['pending'], code_in(last_mail())), 'sign in again', Gone::class);
    Clock::$now -= Second::TTL + 1;
    same([], glob(Config::Dir('pending') . '/*.json'), 'nothing left waiting');
    // The mails for one account are counted like misses (Limits: MAILS free, then a wait, longer each time).
    Limits::Clear('mail:' . $a['id']);
    for ($i = 0; $i <= Second::MAILS; $i++)
        Second::Ask($a, 'sue@example.com', 'vault.test');
    rejected(fn() => Second::Ask($a, 'sue@example.com', 'vault.test'), 'wait 1 minute', Wait::class);
    rejected(fn() => Second::Begin($a, 'vault.test'), 'wait 1 minute', Wait::class);
    Limits::Clear('mail:' . $a['id']);
    $a = Second::Off($a);
    same(null, Second::Of($a));
    same(null, Second::Of(Accounts::ByName('sue')));
    same([], glob(Config::Dir('pending') . '/*.json'), 'off takes the pending steps with it');
    // No mail set up: the step can't be asked for.
    web_config(['mail' => null]);
    rejected(fn() => Second::Ask($a, 'sue@example.com', 'vault.test'), 'can\'t send mail');
    web_config();
    Accounts::Remove('sue');
});

test('the web routes on php -S: join, sign in, the vault behind the session, the quota, the admin\'s, a new password, out', function () use ($tmp) {
    // The server is another process on the real clock, so this test runs on it too: an invite made here on the frozen
    // 2026-12-20 ran out on the server's 2026-12-27 and the whole test failed by the calendar.
    $frozen = Clock::$now;
    Clock::$now = null;
    web_config();
    foreach (Accounts::All() as $row)
        Accounts::Remove($row['name']);
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(stream_socket_get_name($sock, false), strrpos(stream_socket_get_name($sock, false), ':') + 1);
    fclose($sock);
    $proc = proc_open(['php', '-S', "127.0.0.1:$port", 'web/public/index.php'], [1 => ['file', "$tmp/server.log", 'a'], 2 => ['file', "$tmp/server.log", 'a']], $pipes,
        dirname(__DIR__), ['XEVAULT_WEB_CONFIG' => "$tmp/config.php", 'PATH' => getenv('PATH')]);
    ok(is_resource($proc), 'php -S started');
    $jars = ['a' => [], 'b' => [], 'c' => [], 'd' => []];
    try
    {
        for ($i = 0; $i < 100; $i++)
        {
            usleep(50_000);
            if (@fsockopen('127.0.0.1', $port, $c, $m, 0.2))
                break;
        }
        $call = function (string $method, string $path, array|string|null $body = null, array $headers = ['X-Xe-Vault: 1'], string $type = 'application/json', string $jar = 'a') use ($port, &$jars): array {
            $cookies = &$jars[$jar];
            $h = array_merge($headers, ["Content-Type: $type"]);
            if ($cookies)
                $h[] = 'Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($cookies), $cookies));
            $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $h), 'content' => is_array($body) ? json_encode($body) : (string)$body, 'ignore_errors' => true, 'timeout' => 30]]);
            $text = file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
            preg_match('~ (\d{3}) ~', $http_response_header[0] ?? '', $m);
            foreach ($http_response_header as $line)
                if (preg_match('~^Set-Cookie: ([^=]+)=([^;]*)~', $line, $cm))
                {
                    if ($cm[2] === '' || str_contains($line, 'expires=Thu, 01 Jan 1970')) unset($cookies[$cm[1]]);
                    else $cookies[$cm[1]] = $cm[2];
                }
            $json = json_decode((string)$text, true);
            return [(int)($m[1] ?? 0), is_array($json) ? $json : ['raw' => (string)$text, 'headers' => $http_response_header]];
        };
        $line = fn(array $line, string $bytes) => json_encode($line) . "\n" . $bytes;
        // The page and its files, the headers.
        [$status, $d] = $call('GET', '/', null, []);
        same(200, $status);
        ok(str_contains($d['raw'], 'data-signin'), 'the sign-in page');
        $hdr = fn(array $d, string $name) => array_values(array_filter($d['headers'] ?? [], fn($l) => stripos($l, "$name:") === 0))[0] ?? '';
        ok(str_contains($hdr($d, 'Content-Security-Policy'), "default-src 'none'") && str_contains($hdr($d, 'Content-Security-Policy'), "'wasm-unsafe-eval'"), $hdr($d, 'Content-Security-Policy'));
        same('X-Frame-Options: DENY', $hdr($d, 'X-Frame-Options'));
        same('Cache-Control: no-store', $hdr($d, 'Cache-Control'));
        same('', $hdr($d, 'Strict-Transport-Security'), 'no HSTS without https in the config');
        [$status, $d] = $call('GET', '/join/abcdefghijklmnopqrstuvwx', null, []);
        same(200, $status, 'the join page is the same page');
        [$status, $d] = $call('GET', '/js/app.js', null, []);
        same(200, $status);
        ok(str_contains($hdr($d, 'Content-Type'), 'application/javascript') && str_contains($hdr($d, 'Cache-Control'), 'no-cache') && !str_contains($hdr($d, 'Cache-Control'), 'max-age') && $hdr($d, 'ETag') !== '', json_encode($d['headers']));
        $etag = trim(substr($hdr($d, 'ETag'), 5));
        [$status] = $call('GET', '/js/app.js', null, ["If-None-Match: $etag"]);
        same(304, $status);
        [$status] = $call('GET', '/vendor/sodium.js', null, []);
        same(200, $status);
        [$status] = $call('GET', '/js/../src/Items.php', null, []);
        same(404, $status);
        [$status] = $call('GET', '/index.php', null, []);
        same(404, $status);
        [$status, $d] = $call('GET', '/api/me', null, []);
        same([200, null, false, 'invite', false], [$status, $d['name'], $d['admin'], $d['signup'], $d['firstAdmin']]);
        // Not from the page: no header, another origin, another site.
        [$status] = $call('POST', '/api/kdf', ['name' => 'x'], []);
        same(403, $status, 'no header');
        [$status] = $call('POST', '/api/kdf', ['name' => 'x'], ['X-Xe-Vault: 1', 'Origin: https://evil.example']);
        same(403, $status, 'another origin');
        [$status, $d] = $call('POST', '/api/kdf', ['name' => 'x'], ['X-Xe-Vault: 1', 'Origin: http://127.0.0.1.evil.example']);
        same(403, $status, 'not a local app either');
        [$status, $d] = $call('OPTIONS', '/api/kdf', null, ['Origin: http://127.0.0.1.evil.example', 'Access-Control-Request-Method: POST']);
        same([404, ''], [$status, $hdr($d, 'Access-Control-Allow-Origin')], 'and no CORS for it');
        [$status] = $call('POST', '/api/kdf', ['name' => 'x'], ['X-Xe-Vault: 1', 'Sec-Fetch-Site: cross-site']);
        same(403, $status, 'another site');
        [$status] = $call('POST', '/api/kdf', ['name' => 'x'], ['X-Xe-Vault: 1', "Origin: http://127.0.0.1:$port", 'Sec-Fetch-Site: same-origin']);
        same(200, $status, 'this origin');
        // Signed out: the vault's routes say so.
        [$status, $d] = $call('POST', '/api/head');
        same([401, 'Sign in again.'], [$status, $d['error']]);
        [$status] = $call('POST', '/api/items/put', $line(['name' => 'passwords', 'was' => ''], 'x'), ['X-Xe-Vault: 1'], 'application/octet-stream');
        same(401, $status);
        [$status] = $call('POST', '/api/items/put', 'not even a line', ['X-Xe-Vault: 1'], 'application/octet-stream');
        same(401, $status, 'a stranger\'s body isn\'t even read: the session is checked first');
        // An invite, and joining with the head the page made.
        $code = Accounts::Invite();
        [$status, $d] = $call('POST', '/api/invite', ['code' => $code]);
        same([200, true], [$status, $d['ok']]);
        [$status, $d] = $call('POST', '/api/invite', ['code' => 'nothing-like-an-invite-x']);
        same(422, $status);
        [$head, $key, $secret, $scratch] = vault_for(PW);
        [$status, $d] = $call('POST', '/api/join', ['name' => 'jeff', 'head' => $head, 'secret' => $secret]);
        same([422, 'An invite code is needed to make an account on this server.'], [$status, $d['error']]);
        [$status, $d] = $call('POST', '/api/join', ['name' => 'jeff', 'code' => $code, 'head' => $head, 'secret' => $secret]);
        same([200, 'jeff', false], [$status, $d['name'], $d['admin']], json_encode($d));
        ok(isset($jars['a']['xv']) && strlen($jars['a']['xv']) === 64, 'a session cookie: ' . json_encode($jars['a']));
        [$status, $d] = $call('GET', '/api/me');
        same('jeff', $d['name']);
        [$status, $d] = $call('POST', '/api/head');
        same($head, $d['head']);
        [$status, $d] = $call('POST', '/api/items');
        same([], $d['items']);
        // Items behind the session; the quota (200000 bytes, 4 items in this test's config).
        $text = web_item_text($scratch, $key, 'passwords', '{"format":"xe-vault v2"}');
        [$status, $d] = $call('POST', '/api/items/put', $line(['name' => 'passwords', 'was' => ''], $text), ['X-Xe-Vault: 1'], 'application/octet-stream');
        same(200, $status, json_encode($d));
        same('passwords', $d['meta']['name']);
        [$status, $d] = $call('POST', '/api/items/put', $line(['name' => 'passwords', 'was' => ''], $text), ['X-Xe-Vault: 1'], 'application/octet-stream');
        same(409, $status, 'stale');
        [$status, $d] = $call('POST', '/api/items/get', ['name' => 'passwords']);
        same($text, $d['raw']);
        $big = web_item_text($scratch, $key, 'file-aaaaaaaaaaaa', str_repeat('x', 120000));
        [$status, $d] = $call('POST', '/api/items/put', $line(['name' => 'file-aaaaaaaaaaaa', 'was' => ''], $big), ['X-Xe-Vault: 1'], 'application/octet-stream');
        same(200, $status, json_encode($d));
        [$status, $d] = $call('POST', '/api/items/put', $line(['name' => 'file-bbbbbbbbbbbb', 'was' => ''], web_item_text($scratch, $key, 'file-bbbbbbbbbbbb', str_repeat('y', 60000))), ['X-Xe-Vault: 1'], 'application/octet-stream');
        same(422, $status);
        ok(str_contains($d['error'], 'full'), $d['error']);
        [$status, $d] = $call('POST', '/api/items/put', $line(['name' => 'file-aaaaaaaaaaaa', 'was' => null], $big), ['X-Xe-Vault: 1'], 'application/octet-stream');
        same(200, $status, 'the same item again fits (its own size is not counted twice)');
        $small = fn(string $n) => web_item_text($scratch, $key, $n, 'z');
        [$status] = $call('POST', '/api/items/put', $line(['name' => 'file-cccccccccccc', 'was' => ''], $small('file-cccccccccccc')), ['X-Xe-Vault: 1'], 'application/octet-stream');
        same(200, $status);
        [$status] = $call('POST', '/api/items/put', $line(['name' => 'file-dddddddddddd', 'was' => ''], $small('file-dddddddddddd')), ['X-Xe-Vault: 1'], 'application/octet-stream');
        same(200, $status);
        [$status, $d] = $call('POST', '/api/items/put', $line(['name' => 'file-eeeeeeeeeeee', 'was' => ''], $small('file-eeeeeeeeeeee')), ['X-Xe-Vault: 1'], 'application/octet-stream');
        same(422, $status);
        ok(str_contains($d['error'], '4 items at most'), $d['error']);
        [$status, $d] = $call('POST', '/api/items/delete', ['name' => 'file-dddddddddddd']);
        same(200, $status);
        [$status, $d] = $call('POST', '/api/items');
        same(['file-aaaaaaaaaaaa', 'file-cccccccccccc', 'passwords'], array_column($d['items'], 'name'));
        // The admin's routes: for the admin alone; the rule written to the config; an invite that joins someone; an account removed, not the admin's own.
        [$status, $d] = $call('POST', '/api/admin');
        same([403, 'Only the server\'s admin can do that.'], [$status, $d['error']]);
        Admin::Set('jeff');
        [$status, $d] = $call('POST', '/api/admin');
        same(200, $status, json_encode($d));
        same(['jeff', 'invite', ['jeff'], [true], 0, 200000], [$d['admin'], $d['signup'], array_column($d['accounts'], 'name'), array_column($d['accounts'], 'admin'), $d['invites'], $d['quota']]);
        [$status, $d] = $call('GET', '/api/me', null, []);
        same([true, 'jeff'], [$d['admin'], $d['name']]);
        [$status, $d] = $call('POST', '/api/admin/invite', ['days' => 3]);
        same(200, $status, json_encode($d));
        ok(preg_match('~^[A-Za-z0-9_-]{16}$~', $d['code']) === 1 && $d['days'] === 3, json_encode($d));
        $invite = $d['code'];
        [$status, $d] = $call('POST', '/api/admin');
        same(1, $d['invites']);
        [$status, $d] = $call('POST', '/api/admin/signup', ['rule' => 'sometimes']);
        same(422, $status);
        [$status, $d] = $call('POST', '/api/admin/signup', ['rule' => 'off']);
        same([200, 'off'], [$status, $d['signup']]);
        Config::Reset();
        same(['off', 4], [Config::Get()['signup'], Config::Get()['max_items']], 'written to the config file, the rest kept');
        [$status, $d] = $call('GET', '/api/me', null, []);
        same('off', $d['signup']);
        [$head3, , $secret3] = vault_for(PW);
        [$status, $d] = $call('POST', '/api/join', ['name' => 'kim', 'code' => $invite, 'head' => $head3, 'secret' => $secret3], ['X-Xe-Vault: 1'], 'application/json', 'b');
        same(422, $status, 'off is off, code or not');
        [$status, $d] = $call('POST', '/api/admin/signup', ['rule' => 'invite']);
        same(200, $status);
        [$status, $d] = $call('POST', '/api/join', ['name' => 'kim', 'code' => $invite, 'head' => $head3, 'secret' => $secret3], ['X-Xe-Vault: 1'], 'application/json', 'b');
        same([200, 'kim', false], [$status, $d['name'], $d['admin']], json_encode($d));
        [$status, $d] = $call('POST', '/api/admin', null, ['X-Xe-Vault: 1'], 'application/json', 'b');
        same(403, $status, 'kim is no admin');
        [$status, $d] = $call('POST', '/api/admin');
        same([['jeff', 'kim'], 0], [array_column($d['accounts'], 'name'), $d['invites']]);
        [$status, $d] = $call('POST', '/api/admin/remove', ['name' => 'Jeff']);
        same(422, $status, 'not the admin\'s own');
        ok(str_contains($d['error'], 'your own account'), $d['error']);
        [$status, $d] = $call('POST', '/api/admin/remove', ['name' => 'nobody']);
        same(422, $status);
        [$status, $d] = $call('POST', '/api/admin/remove', ['name' => 'kim']);
        same(200, $status, json_encode($d));
        [$status, $d] = $call('POST', '/api/head', null, ['X-Xe-Vault: 1'], 'application/json', 'b');
        same(401, $status, 'kim\'s session is over with the account');
        $jars['b'] = [];
        same(['jeff'], array_column(Accounts::All(), 'name'));
        // Sign out, sign in: the wrong secret, then the right one; the misses are counted.
        [$status, $d] = $call('POST', '/api/logout');
        same(200, $status);
        same([], $jars['a'], 'the cookie is cleared');
        [$status, $d] = $call('POST', '/api/head');
        same(401, $status);
        [$status, $d] = $call('POST', '/api/kdf', ['name' => 'JEFF']);
        same($head['kdf']['salt'], $d['salt']);
        for ($i = 0; $i < 6; $i++)
        {
            [$status, $d] = $call('POST', '/api/login', ['name' => 'jeff', 'secret' => bin2hex(random_bytes(32))]);
            same(422, $status);
        }
        [$status, $d] = $call('POST', '/api/login', ['name' => 'jeff', 'secret' => $secret]);
        same(429, $status, 'slowed down after six misses, even with the right secret');
        ok(str_contains($d['error'], 'wait'), $d['error']);
        Limits::Check('name:jeff', 30);
        rejected(fn() => Limits::Check('name:jeff@127.0.0.1'), 'wait', Wait::class);
        Limits::Clear('name:jeff@127.0.0.1');
        Limits::Clear('ip:127.0.0.1');
        [$status, $d] = $call('POST', '/api/login', ['name' => 'Jeff', 'secret' => $secret]);
        same([200, 'jeff', true], [$status, $d['name'], $d['admin']], json_encode($d));
        // A second session (another device); a password change from it ends the first.
        [$status, $d] = $call('POST', '/api/login', ['name' => 'jeff', 'secret' => $secret], ['X-Xe-Vault: 1'], 'application/json', 'b');
        same(200, $status);
        [$head2, , $secret2] = vault_for('a brand new password');
        $head2 = ['id' => $head['id'], 'created' => $head['created'], 'changed' => '2026-12-21T10:00:00Z'] + $head2;
        [$status, $d] = $call('POST', '/api/head/put', ['head' => $head2, 'old' => bin2hex(random_bytes(32)), 'new' => $secret2], ['X-Xe-Vault: 1'], 'application/json', 'b');
        same(422, $status, 'the old secret is checked');
        [$status, $d] = $call('POST', '/api/head/put', ['head' => ['id' => bin2hex(random_bytes(8))] + $head2, 'old' => $secret, 'new' => $secret2], ['X-Xe-Vault: 1'], 'application/json', 'b');
        same(422, $status, 'another vault\'s head is refused');
        [$status, $d] = $call('POST', '/api/head/put', ['head' => $head2, 'old' => $secret, 'new' => $secret2], ['X-Xe-Vault: 1'], 'application/json', 'b');
        same(200, $status, json_encode($d));
        same('2026-12-21T10:00:00Z', $d['head']['changed']);
        [$status, $d] = $call('POST', '/api/head', null, ['X-Xe-Vault: 1'], 'application/json', 'b');
        same(200, $status, 'the session that changed it goes on');
        [$status, $d] = $call('POST', '/api/head');
        same(401, $status, 'the other session is over');
        [$status] = $call('POST', '/api/login', ['name' => 'jeff', 'secret' => $secret]);
        same(422, $status, 'the old password no longer signs in');
        [$status] = $call('POST', '/api/login', ['name' => 'jeff', 'secret' => $secret2]);
        same(200, $status);
        same(['jeff'], array_column(Accounts::All(), 'name'));
        [$status] = $call('POST', '/api/nothing');
        same(404, $status);
        // A drive as the way in. Its identity from its key; first the drive opens nothing here, then an account is made for it (the sign-up rule holds), then it signs in.
        [$dHead, $dKey, $dSecret, $dScratch] = vault_for('the drive\'s own password');
        [$pub, $sign, $seal] = device_for($dKey);
        $challenge = function (string $jar = 'a', string $action = 'login') use ($call, $pub, $sign, $port): string {
            [$status, $d] = $call('POST', '/api/device/challenge', ['pub' => $pub], ['X-Xe-Vault: 1'], 'application/json', $jar);
            same(200, $status, json_encode($d));
            return $sign("xe-vault device v2\n$action\n127.0.0.1:$port\n{$d['challenge']}");
        };
        [$status, $d] = $call('POST', '/api/device/challenge', ['pub' => 'nope']);
        same(422, $status);
        [$status, $d] = $call('POST', '/api/device/login', ['pub' => $pub, 'sig' => $challenge()], ['X-Xe-Vault: 1'], 'application/json', 'c');
        same([200, ['unknown' => true]], [$status, $d], 'unknown here: no name, no session');
        same([], $jars['c'], 'no session');
        [$status, $d] = $call('POST', '/api/device/login', ['pub' => $pub, 'sig' => str_repeat('0', 128)], ['X-Xe-Vault: 1'], 'application/json', 'c');
        same(422, $status, 'no challenge waiting');
        [$box, $nonce] = $seal($dKey);
        $joinBody = ['pub' => $pub, 'head' => $dHead, 'secret' => $dSecret, 'box' => $box, 'nonce' => $nonce, 'device' => 'KINGSTON'];
        [$status, $d] = $call('POST', '/api/device/join', $joinBody + ['sig' => $challenge('c')], ['X-Xe-Vault: 1'], 'application/json', 'c');
        same(422, $status, 'a login signature doesn\'t join: the action is signed too');
        ok(str_contains($d['error'], 'signature'), $d['error']);
        [$status, $d] = $call('POST', '/api/device/join', $joinBody + ['sig' => $challenge('c', 'join')], ['X-Xe-Vault: 1'], 'application/json', 'c');
        same(422, $status, 'the rule is invite');
        ok(str_contains($d['error'], 'invite code'), $d['error']);
        same([], Devices::OfAccount('x'), 'nothing linked');
        same(['jeff'], array_column(Accounts::All(), 'name'), 'no account made');
        [$status, $d] = $call('POST', '/api/device/join', ['sig' => $challenge('c', 'join'), 'code' => Accounts::Invite(), 'box' => 'bad'] + $joinBody, ['X-Xe-Vault: 1'], 'application/json', 'c');
        same(422, $status, 'a bad box is refused before anything is made');
        same(['jeff'], array_column(Accounts::All(), 'name'));
        [$status, $d] = $call('POST', '/api/device/join', $joinBody + ['sig' => $challenge('c', 'join'), 'code' => Accounts::Invite()], ['X-Xe-Vault: 1'], 'application/json', 'c');
        same([200, 'drive-' . substr($pub, 0, 10), false], [$status, $d['name'], $d['admin']], json_encode($d));
        ok(isset($jars['c']['xv']), 'signed in');
        $driveName = $d['name'];
        [$status, $d] = $call('POST', '/api/head', null, ['X-Xe-Vault: 1'], 'application/json', 'c');
        same($dHead, $d['head'], 'the drive\'s own head is the account\'s');
        [$status, $d] = $call('POST', '/api/devices', null, ['X-Xe-Vault: 1'], 'application/json', 'c');
        same([[$pub, 'KINGSTON']], array_map(fn($x) => [$x['pub'], $x['name']], $d['devices']));
        [$status, $d] = $call('POST', '/api/login', ['name' => $driveName, 'secret' => $dSecret], ['X-Xe-Vault: 1'], 'application/json', 'c');
        same(200, $status, 'the drive\'s password signs in to it too');
        [$status, $d] = $call('POST', '/api/logout', null, ['X-Xe-Vault: 1'], 'application/json', 'c');
        [$status, $d] = $call('POST', '/api/device/join', $joinBody + ['sig' => $challenge('c', 'join'), 'code' => Accounts::Invite()], ['X-Xe-Vault: 1'], 'application/json', 'c');
        same(422, $status, 'the drive opens an account already');
        ok(str_contains($d['error'], 'another account'), $d['error']);
        [$status, $d] = $call('POST', '/api/device/login', ['pub' => $pub, 'sig' => $challenge('c')], ['X-Xe-Vault: 1'], 'application/json', 'c');
        same([200, $driveName, $box, $nonce, false], [$status, $d['name'], $d['box'], $d['nonce'], $d['admin']], json_encode($d));
        ok(isset($jars['c']['xv']), 'signed in with the drive');
        ok(Devices::Of($pub)['seen'] !== '', 'the drive\'s seen moves on (the server runs on the real clock)');
        // A new name for the drive's account, from the page.
        [$status, $d] = $call('POST', '/api/account/rename', ['name' => 'jeff'], ['X-Xe-Vault: 1'], 'application/json', 'c');
        same(422, $status, 'taken');
        [$status, $d] = $call('POST', '/api/account/rename', ['name' => 'Mia'], ['X-Xe-Vault: 1'], 'application/json', 'c');
        same([200, 'mia'], [$status, $d['name']]);
        [$status, $d] = $call('GET', '/api/me', null, [], 'application/json', 'c');
        same('mia', $d['name']);
        // A second drive linked to jeff's account from his page: the signature, the key sealed for that drive.
        [$pub2, $sign2, $seal2] = device_for(random_bytes(32));
        [$status, $d] = $call('POST', '/api/device/challenge', ['pub' => $pub2]);
        $sig2 = $sign2("xe-vault device login v1\n127.0.0.1:$port\n{$d['challenge']}");
        [$box2, $nonce2] = $seal2($key);
        [$status, $d] = $call('POST', '/api/devices/add', ['pub' => $pub2, 'sig' => $sig2, 'box' => $box2, 'nonce' => $nonce2]);
        same([200, $pub2], [$status, $d['pub']], 'the v1 text (the 0.4.0 desktop app\'s) is still taken: ' . json_encode($d));
        [$status, $d] = $call('POST', '/api/devices/add', ['pub' => $pub2, 'sig' => $sig2, 'box' => $box2, 'nonce' => $nonce2]);
        same(422, $status, 'the challenge was used up');
        [$status, $d] = $call('POST', '/api/devices/add', ['pub' => $pub, 'sig' => $challenge('a', 'link'), 'box' => $box2, 'nonce' => $nonce2]);
        same(422, $status, 'mia\'s drive can\'t be jeff\'s too');
        ok(str_contains($d['error'], 'another account'), $d['error']);
        [$status, $d] = $call('POST', '/api/devices');
        same([[$pub2], false], [array_column($d['devices'], 'pub'), $d['driveOnly']]);
        // Drive-only: with a drive linked, jeff's name and password alone no longer sign in (the right secret is told why, a
        // wrong one what it's always told); the last drive can't go while it's on; off again, and the password is back.
        [$status, $d] = $call('POST', '/api/account/drive-only', ['on' => true]);
        same([200, true], [$status, $d['driveOnly']], json_encode($d));
        [$status, $d] = $call('POST', '/api/login', ['name' => 'jeff', 'secret' => $secret2], ['X-Xe-Vault: 1'], 'application/json', 'd');
        same(403, $status, json_encode($d));
        ok(str_contains($d['error'], 'only with one of its drives'), $d['error']);
        same([], $jars['d'], 'no session');
        [$status, $d] = $call('POST', '/api/login', ['name' => 'jeff', 'secret' => bin2hex(random_bytes(32))], ['X-Xe-Vault: 1'], 'application/json', 'd');
        same(422, $status);
        ok(str_contains($d['error'], 'isn\'t right'), $d['error']);
        [$status, $d] = $call('POST', '/api/devices/remove', ['pub' => $pub2]);
        same(422, $status);
        ok(str_contains($d['error'], 'turn that off'), $d['error']);
        [$status, $d] = $call('POST', '/api/devices');
        same([[$pub2], true], [array_column($d['devices'], 'pub'), $d['driveOnly']]);
        [$status, $d] = $call('POST', '/api/account/drive-only', ['on' => false]);
        same([200, false], [$status, $d['driveOnly']]);
        [$status, $d] = $call('POST', '/api/login', ['name' => 'jeff', 'secret' => $secret2], ['X-Xe-Vault: 1'], 'application/json', 'd');
        same(200, $status, json_encode($d));
        // Sign out everywhere else: jeff is signed in on a (this page), b and d; from a, the other two end.
        [$status, $d] = $call('POST', '/api/sessions/end-others');
        same([200, 2], [$status, $d['ended']], json_encode($d));
        [$status] = $call('POST', '/api/head', null, ['X-Xe-Vault: 1'], 'application/json', 'd');
        same(401, $status);
        [$status] = $call('POST', '/api/head', null, ['X-Xe-Vault: 1'], 'application/json', 'b');
        same(401, $status);
        [$status] = $call('POST', '/api/head');
        same(200, $status, 'this one stays');
        [$status, $d] = $call('POST', '/api/sessions/end-others');
        same([200, 0], [$status, $d['ended']]);
        $jars['b'] = [];
        $jars['d'] = [];
        // The second step: jeff (on a) gives an address and gets a code (the folder transport: a file), turns it on; a name + password sign-in on d then takes the code.
        [$status, $d] = $call('GET', '/api/me');
        same([true, null], [$d['mail'], $d['second']], json_encode($d));
        [$status, $d] = $call('POST', '/api/account/second/ask', ['to' => 'not an address']);
        same(422, $status);
        ok(str_contains($d['error'], 'isn\'t one'), $d['error']);
        [$status, $d] = $call('POST', '/api/account/second/ask', ['to' => 'Jeff@Example.com']);
        same([200, 'J***@Example.com'], [$status, $d['hint'] ?? null], json_encode($d));
        $pend = $d['pending'];
        $mail = last_mail();
        ok(str_contains($mail, "To: Jeff@Example.com\r\n") && str_contains($mail, "turn on the second sign-in step for jeff on 127.0.0.1:$port."), $mail);
        $code = code_in($mail);
        [$status, $d] = $call('POST', '/api/account/second/confirm', ['pending' => $pend, 'code' => $code === '000000' ? '000001' : '000000']);
        same(422, $status);
        ok(str_contains($d['error'], '4 tries left') && empty($d['gone']), json_encode($d));
        [$status, $d] = $call('POST', '/api/account/second/confirm', ['pending' => $pend, 'code' => $code]);
        same([200, 'email', 'J***@Example.com'], [$status, $d['second']['kind'] ?? null, $d['second']['hint'] ?? null], json_encode($d));
        [$status, $d] = $call('GET', '/api/me');
        same('email', $d['second']['kind'] ?? null);
        [$status, $d] = $call('POST', '/api/login', ['name' => 'jeff', 'secret' => $secret2], ['X-Xe-Vault: 1'], 'application/json', 'd');
        same([200, 'email', true], [$status, $d['second'] ?? null, $d['sent'] ?? null], json_encode($d));
        same([], $jars['d'], 'the password alone: no session');
        $pend = $d['pending'];
        $code = code_in(last_mail());
        [$status, $d] = $call('POST', '/api/login', ['name' => 'jeff', 'secret' => $secret2], ['X-Xe-Vault: 1'], 'application/json', 'd');
        same([$pend, false], [$d['pending'] ?? null, $d['sent'] ?? null], 'the code waiting stands: nothing more is mailed');
        [$status, $d] = $call('POST', '/api/login/second', ['pending' => $pend, 'code' => 'wrong'], ['X-Xe-Vault: 1'], 'application/json', 'd');
        same(422, $status);
        ok(str_contains($d['error'], '4 tries left') && empty($d['gone']), json_encode($d));
        [$status, $d] = $call('POST', '/api/login/second', ['pending' => 'nonsense', 'code' => $code], ['X-Xe-Vault: 1'], 'application/json', 'd');
        same([422, true], [$status, $d['gone'] ?? null], json_encode($d));
        [$status, $d] = $call('POST', '/api/login/second', ['pending' => $pend, 'code' => $code], ['X-Xe-Vault: 1'], 'application/json', 'd');
        same([200, 'jeff'], [$status, $d['name'] ?? null], json_encode($d));
        ok($jars['d'] !== [], 'signed in: a cookie');
        [$status] = $call('POST', '/api/head', null, ['X-Xe-Vault: 1'], 'application/json', 'd');
        same(200, $status);
        [$status, $d] = $call('POST', '/api/login/second', ['pending' => $pend, 'code' => $code], ['X-Xe-Vault: 1'], 'application/json', 'd');
        same([422, true], [$status, $d['gone'] ?? null], 'used up');
        [$status, $d] = $call('POST', '/api/account/second/off', ['secret' => bin2hex(random_bytes(32))]);
        same(422, $status);
        ok(str_contains($d['error'], 'isn\'t right'), $d['error']);
        [$status, $d] = $call('POST', '/api/account/second/off', ['secret' => $secret2]);
        same([200, true], [$status, array_key_exists('second', $d) && $d['second'] === null], json_encode($d));
        [$status, $d] = $call('POST', '/api/login', ['name' => 'jeff', 'secret' => $secret2], ['X-Xe-Vault: 1'], 'application/json', 'd');
        same([200, 'jeff'], [$status, $d['name'] ?? null], json_encode($d));
        ok(!isset($d['second']), 'no second step now');
        $jars['d'] = [];
        // Deleting one's own account: the password (its secret) once more; drive-only needs a drive; the admin's can't go this way.
        [$headT, , $secretT] = vault_for('a throwaway password');
        [$status, $d] = $call('POST', '/api/join', ['name' => 'tmp', 'code' => Accounts::Invite(), 'head' => $headT, 'secret' => $secretT], ['X-Xe-Vault: 1'], 'application/json', 'd');
        same(200, $status, json_encode($d));
        [$status, $d] = $call('POST', '/api/account/drive-only', ['on' => true], ['X-Xe-Vault: 1'], 'application/json', 'd');
        same(422, $status, 'no drive linked: refused');
        ok(str_contains($d['error'], 'Link a drive'), $d['error']);
        [$status, $d] = $call('POST', '/api/account/delete', ['secret' => bin2hex(random_bytes(32))], ['X-Xe-Vault: 1'], 'application/json', 'd');
        same(422, $status);
        ok(str_contains($d['error'], 'isn\'t right'), $d['error']);
        same(['jeff', 'mia', 'tmp'], array_column(Accounts::All(), 'name'));
        [$status, $d] = $call('POST', '/api/account/delete', ['secret' => $secretT], ['X-Xe-Vault: 1'], 'application/json', 'd');
        same([200, true], [$status, $d['ok']], json_encode($d));
        same([], $jars['d'], 'the cookie is cleared');
        [$status] = $call('POST', '/api/head', null, ['X-Xe-Vault: 1'], 'application/json', 'd');
        same(401, $status);
        same(['jeff', 'mia'], array_column(Accounts::All(), 'name'));
        [$status, $d] = $call('POST', '/api/account/delete', ['secret' => $secret2]);
        same(422, $status, 'the admin\'s stays');
        ok(str_contains($d['error'], 'admin'), $d['error']);
        // Token mode: the desktop app, from another origin. A preflight; the cookie counts for nothing; the token does; CORS lets the origin read.
        $desk = ['X-Xe-Vault: 1', 'Origin: http://127.0.0.1:39999', 'Sec-Fetch-Site: cross-site'];
        [$status, $d] = $call('OPTIONS', '/api/device/login', null, ['Origin: http://127.0.0.1:39999', 'Access-Control-Request-Method: POST', 'Access-Control-Request-Headers: content-type,x-xe-vault,x-xe-vault-token']);
        same(204, $status);
        same('Access-Control-Allow-Origin: http://127.0.0.1:39999', $hdr($d, 'Access-Control-Allow-Origin'));
        ok(str_contains($hdr($d, 'Access-Control-Allow-Headers'), 'X-Xe-Vault-Token'), $hdr($d, 'Access-Control-Allow-Headers'));
        [$status, $d] = $call('POST', '/api/head', null, $desk);
        same(401, $status, 'jeff\'s cookie is in the jar, but it counts for nothing from another origin');
        // The desktop's link step signs in with the name and password too, so the second step goes through it: the token comes after the code.
        $ja = Accounts::ByName('jeff');
        $ja['second'] = ['kind' => 'email', 'to' => Second::Seal('jeff@example.com'), 'since' => '2026-12-27T00:00:00Z'];
        Accounts::Put($ja);
        [$status, $d] = $call('POST', '/api/login', ['name' => 'jeff', 'secret' => $secret2], $desk);
        same([200, 'email'], [$status, $d['second'] ?? null], json_encode($d));
        ok(!isset($d['token']), 'no token before the code');
        [$status, $d] = $call('POST', '/api/login/second', ['pending' => $d['pending'], 'code' => code_in(last_mail())], $desk);
        same([200, 'jeff'], [$status, $d['name'] ?? null], json_encode($d));
        ok(preg_match('~^[0-9a-f]{64}$~', $d['token'] ?? '') === 1, 'a token after the code: ' . json_encode($d));
        [$status, $d] = $call('POST', '/api/logout', null, [...$desk, "X-Xe-Vault-Token: {$d['token']}"]);
        same(200, $status);
        Second::Off(Accounts::ByName('jeff'));
        [$status, $d] = $call('POST', '/api/device/challenge', ['pub' => $pub2], $desk);
        same(200, $status, json_encode($d));
        $sig2 = $sign2("xe-vault device v2\nlogin\n127.0.0.1:$port\n{$d['challenge']}");
        $jarBefore = $jars['a'];
        [$status, $d] = $call('POST', '/api/device/login', ['pub' => $pub2, 'sig' => $sig2], $desk);
        same([200, 'jeff', $box2], [$status, $d['name'], $d['box']], json_encode($d));
        ok(preg_match('~^[0-9a-f]{64}$~', $d['token'] ?? '') === 1, 'a token in the answer: ' . json_encode($d));
        same($jarBefore, $jars['a'], 'no cookie set');
        $token = $d['token'];
        [$status, $d] = $call('POST', '/api/items', null, [...$desk, "X-Xe-Vault-Token: $token"]);
        same(200, $status, json_encode($d));
        same(['file-aaaaaaaaaaaa', 'file-cccccccccccc', 'passwords'], array_column($d['items'], 'name'));
        [$status, $d] = $call('POST', '/api/items', null, ['X-Xe-Vault: 1', "X-Xe-Vault-Token: $token"]);
        same(200, $status, 'the token header alone is token mode too (no Origin at all)');
        [$status, $d] = $call('POST', '/api/items', null, [...$desk, 'X-Xe-Vault-Token: ' . str_repeat('0', 64)]);
        same(401, $status);
        [$status, $d] = $call('POST', '/api/account/rename', ['name' => 'nope'], [...$desk, "X-Xe-Vault-Token: $token"]);
        same(403, $status, 'the account\'s settings are for the page on this site');
        [$status, $d] = $call('POST', '/api/account/second/ask', ['to' => 'jeff@example.com'], [...$desk, "X-Xe-Vault-Token: $token"]);
        same(403, $status, 'the second step is set up on the page');
        [$status, $d] = $call('POST', '/api/account/drive-only', ['on' => false], [...$desk, "X-Xe-Vault-Token: $token"]);
        same(403, $status);
        [$status, $d] = $call('POST', '/api/account/delete', ['secret' => $secret2], [...$desk, "X-Xe-Vault-Token: $token"]);
        same(403, $status);
        [$status, $d] = $call('POST', '/api/sessions/end-others', null, [...$desk, "X-Xe-Vault-Token: $token"]);
        same(403, $status);
        [$status, $d] = $call('POST', '/api/admin', null, [...$desk, "X-Xe-Vault-Token: $token"]);
        same(403, $status);
        [$status, $d] = $call('POST', '/api/head/put', ['head' => $head2, 'old' => $secret2, 'new' => $secret2], [...$desk, "X-Xe-Vault-Token: $token"]);
        same(403, $status);
        [$status, $d] = $call('POST', '/api/items/put', $line(['name' => 'file-cccccccccccc', 'was' => null], $small('file-cccccccccccc')), [...$desk, "X-Xe-Vault-Token: $token"], 'application/octet-stream');
        same(200, $status, 'a write with the token: ' . json_encode($d));
        // The page removes that drive: the session it opened ends with it.
        [$status, $d] = $call('POST', '/api/devices/remove', ['pub' => $pub2]);
        same(200, $status);
        [$status, $d] = $call('POST', '/api/items', null, [...$desk, "X-Xe-Vault-Token: $token"]);
        same(401, $status, 'the drive\'s session ended with it');
        [$status, $d] = $call('POST', '/api/logout', null, [...$desk, "X-Xe-Vault-Token: $token"]);
        same(200, $status);
        same($jarBefore, $jars['a'], 'the page\'s cookie untouched');
        [$status, $d] = $call('POST', '/api/head');
        same(200, $status, 'the page\'s own session goes on');
        [$status, $d] = $call('POST', '/api/devices/remove', ['pub' => $pub2]);
        same(422, $status, 'gone already');
        [$status, $d] = $call('POST', '/api/devices');
        same([], $d['devices']);
    }
    finally
    {
        proc_terminate($proc);
        proc_close($proc);
        Clock::$now = $frozen;
    }
});

test('the CLI: setup asks who the admin is (--admin, the password piped in with no terminal; or --first-admin) and makes the account; admin, accounts, remove say who it is', function () use ($tmp) {
    $run = function (array $args, string $stdin = '', string $config = '') use ($tmp): array {
        $p = proc_open(array_merge(['php', 'web/bin/xevault'], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__),
            ['XEVAULT_WEB_CONFIG' => $config ?: "$tmp/cli/config.php", 'PATH' => getenv('PATH'), 'HOME' => "$tmp/cli"]);
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        return [proc_close($p), $out];
    };
    @mkdir("$tmp/cli", 0700, true);
    [$code, $out] = $run(['setup', '--http', "--data=$tmp/cli/data"]);
    same(1, $code, $out);
    ok(str_contains($out, '--admin=<name>') && str_contains($out, '--first-admin'), $out);
    ok(!is_file("$tmp/cli/config.php"), 'nothing written');
    [$code, $out] = $run(['setup', '--http', "--data=$tmp/cli/data", '--admin=ann', '--first-admin']);
    same(1, $code);
    ok(str_contains($out, 'not both'), $out);
    [$code, $out] = $run(['setup', '--http', "--data=$tmp/cli/data", '--admin=ann']);
    same(1, $code);
    ok(str_contains($out, 'read from stdin'), $out);
    [$code, $out] = $run(['setup', '--http', "--data=$tmp/cli/data", '--admin=ann'], "short\n");
    same(1, $code);
    ok(str_contains($out, 'at least 10'), $out);
    [$code, $out] = $run(['setup', '--http', "--data=$tmp/cli/data", '--admin=a b'], PW . "\n");
    same(1, $code);
    ok(str_contains($out, 'A name is'), $out);
    ok(!is_file("$tmp/cli/config.php"), 'still nothing written');
    [$code, $out] = $run(['setup', '--http', '--signup=open', "--data=$tmp/cli/data", '--admin=Ann'], PW . "\n");
    same(0, $code, $out);
    ok(str_contains($out, "The admin's account: ann") && str_contains($out, 'Server'), $out);
    $c = require "$tmp/cli/config.php";
    same([false, 'open', false], [$c['https'], $c['signup'], $c['first_admin']]);
    ok(is_file("$tmp/cli/data/admin") && is_file("$tmp/cli/data/.htaccess"));
    [$code, $out] = $run(['setup', '--http', "--data=$tmp/cli/data", '--admin=ann'], PW . "\n");
    same(1, $code);
    ok(str_contains($out, 'there already'), $out);
    [$code, $out] = $run(['admin']);
    same(0, $code);
    ok(str_contains($out, 'The admin is ann'), $out);
    [$code, $out] = $run(['accounts']);
    ok(str_contains($out, 'ann') && str_contains($out, '(the admin)'), $out);
    [$code, $out] = $run(['drive-only', 'ann', 'on']);
    same(1, $code);
    ok(str_contains($out, 'Link a drive'), $out);
    [$code, $out] = $run(['drive-only', 'ann', 'off']);
    same(0, $code, $out);
    ok(str_contains($out, 'name and password again'), $out);
    [$code, $out] = $run(['drive-only', 'ann', 'maybe']);
    same(1, $code);
    ok(str_contains($out, 'on|off'), $out);
    // Mail: none at setup; smtp asks the mailbox's password (stdin here); the password is kept but never shown; folder; a test mail; off.
    [$code, $out] = $run(['mail']);
    same(0, $code, $out);
    ok(str_contains($out, 'sends no mail yet'), $out);
    [$code, $out] = $run(['mail', 'smtp', '--host=smtp.example.com', '--user=v@example.com']);
    same(1, $code);
    ok(str_contains($out, 'needs --from'), $out);
    [$code, $out] = $run(['mail', 'smtp', '--host=smtp.example.com', '--user=v@example.com', '--from=v@example.com']);
    same(1, $code);
    ok(str_contains($out, 'read from stdin'), $out);
    [$code, $out] = $run(['mail', 'smtp', '--host=smtp.example.com', '--port=587', '--user=v@example.com', '--from=v@example.com', '--name=The vault'], "sekret\n");
    same(0, $code, $out);
    ok(str_contains($out, 'SMTP now: smtp.example.com:587 as v@example.com') && str_contains($out, 'mail-test'), $out);
    $c = require "$tmp/cli/config.php";
    same(['transport' => 'smtp', 'host' => 'smtp.example.com', 'port' => 587, 'user' => 'v@example.com', 'pass' => 'sekret', 'from' => 'v@example.com', 'name' => 'The vault'], $c['mail']);
    same(0o600, fileperms("$tmp/cli/config.php") & 0o777);
    [$code, $out] = $run(['mail']);
    ok(str_contains($out, 'smtp.example.com:587') && !str_contains($out, 'sekret'), $out);
    [$code, $out] = $run(['mail-test', 'nope']);
    same(1, $code);
    ok(str_contains($out, 'isn\'t one'), $out);
    [$code, $out] = $run(['mail', 'folder', "--dir=$tmp/cli/outbox"]);
    same(0, $code, $out);
    ok(str_contains($out, 'sent nowhere'), $out);
    [$code, $out] = $run(['mail-test', 'ann@example.com']);
    same(0, $code, $out);
    ok(str_contains($out, 'a file in'), $out);
    $sent = glob("$tmp/cli/outbox/*.eml");
    same(1, count($sent));
    ok(str_contains((string)file_get_contents($sent[0]), 'test mail from xe-vault'), (string)file_get_contents($sent[0]));
    [$code, $out] = $run(['second', 'ann', 'off']);
    same(0, $code, $out);
    ok(str_contains($out, 'no second step on'), $out);
    [$code, $out] = $run(['second', 'ann', 'on']);
    same(1, $code);
    ok(str_contains($out, 'second <name> off'), $out);
    [$code, $out] = $run(['second', 'nobody', 'off']);
    same(1, $code);
    ok(str_contains($out, 'no account called nobody'), $out);
    [$code, $out] = $run(['mail', 'nonsense']);
    same(1, $code);
    ok(str_contains($out, 'smtp --host'), $out);
    [$code, $out] = $run(['mail', 'off']);
    same(0, $code, $out);
    ok(str_contains($out, 'Mail is off'), $out);
    $c = require "$tmp/cli/config.php";
    ok(!isset($c['mail']));
    [$code, $out] = $run(['mail-test', 'ann@example.com']);
    same(1, $code);
    ok(str_contains($out, 'can\'t send mail'), $out);
    // The account made at setup signs in with the page's formula (the real Argon2id costs: a moment).
    putenv("XEVAULT_WEB_CONFIG=$tmp/cli/config.php");
    Config::Reset();
    $k = Accounts::Kdf('ann');
    same([3, 128 * 1024 * 1024], [$k['ops'], $k['mem']], 'the costs the page uses');
    $pw = sodium_crypto_pwhash(32, PW, hex2bin($k['salt']), $k['ops'], $k['mem'], SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    same('ann', Accounts::Login('ann', bin2hex(sodium_crypto_generichash('xe-vault web sign-in v1', $pw, 32)))['name']);
    ok(Admin::Is(Accounts::ByName('ann')['id']));
    putenv("XEVAULT_WEB_CONFIG=$tmp/config.php");
    Config::Reset();
    [$code, $out] = $run(['remove', 'ann', '--yes']);
    same(0, $code, $out);
    ok(str_contains($out, 'That was the admin'), $out);
    [$code, $out] = $run(['admin']);
    ok(str_contains($out, 'No admin:'), $out);
    [$code, $out] = $run(['admin', 'ann']);
    same(1, $code);
    ok(str_contains($out, 'no account called ann'), $out);
    // --first-admin: no account now, the config says so; the folder for the config is made.
    [$code, $out] = $run(['setup', '--http', '--signup=open', "--data=$tmp/cli2/data", '--first-admin'], '', "$tmp/cli2/config.php");
    same(0, $code, $out);
    ok(str_contains($out, 'first account made on the page becomes it'), $out);
    $c = require "$tmp/cli2/config.php";
    same([true, 'open'], [$c['first_admin'], $c['signup']]);
    [$code, $out] = $run(['admin'], '', "$tmp/cli2/config.php");
    ok(str_contains($out, 'No admin yet'), $out);
    [$code, $out] = $run(['accounts'], '', "$tmp/cli2/config.php");
    ok(str_contains($out, 'No accounts yet'), $out);
    [$code, $out] = $run(['help']);
    ok(str_contains($out, 'admin [<name>]') && str_contains($out, '--first-admin') && str_contains($out, 'drive-only') && str_contains($out, 'mail-test') && str_contains($out, 'second <name> off'), $out);
});

if (!defined('XEVAULT_TESTS_CONTINUE'))
{
    echo "\n$passed passed, $failed failed\n";
    exit($failed ? 1 : 0);
}
