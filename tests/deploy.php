<?php

/*
 * web/bin/deploy: php tests/deploy.php (tests/run.php runs it too). The pieces that need no server (what it parses and
 * checks, the setup's questions against a fake look at the server, the checks from outside against a fake site), then
 * the server side (--here) for real in a temp copy of this repository: a clone from a bare "origin", the first deploy
 * (packages, pages, the web root's pointer, a stray file moved aside), the setup, --check, a commit pushed to origin
 * seen by --dry-run and brought in by a deploy, changed files refused, --rollback; the local side drives it with ssh
 * replaced by a shell on this computer.
 */

define('XEVAULT_DEPLOY_LIB', true);
require dirname(__DIR__) . '/web/bin/deploy';
if (!function_exists('test'))
    require __DIR__ . '/lib.php';

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/xe-vault-deploy-test-' . getmypid();
@mkdir($tmp, 0700, true);
register_shutdown_function(fn() => exec('rm -rf ' . escapeshellarg($tmp)));

/** Run a closure with its output caught: [what it returned, the output]. */
function quiet(callable $fn): array
{
    ob_start();
    try
    {
        $r = $fn();
    }
    finally
    {
        $out = (string)ob_get_clean();
    }
    return [$r, $out];
}

function sh(string $cmd): string
{
    exec("$cmd 2>&1", $out, $code);
    if ($code !== 0)
        throw new RuntimeException("$cmd\n     " . implode("\n     ", $out));
    return trim(implode("\n", $out));
}

test('deploy: what it parses', function () {
    same(['setup' => true, 'branch' => 'main'], DeployArgs(['x', '--setup', '--branch=main', 'stray']));
    same(['u1@1.2.3.4', null], DeploySshAnswer('u1@1.2.3.4'));
    same(['u1@1.2.3.4', 65002], DeploySshAnswer('ssh -p 65002 u1@1.2.3.4'));
    same(['u1@1.2.3.4', null], DeploySshAnswer('u1, 1.2.3.4'));
    same(['u1@host.example.com', 2222], DeploySshAnswer('u1 host.example.com:2222'));
    same(['php', '-d', 'extension=sodium'], DeployPhpSplit('php  -d extension=sodium'));
    same('acidtumbleweed/xe-vault', DeployRepoFromRemote('git@github.com:acidtumbleweed/xe-vault.git'));
    same('acidtumbleweed/xe-vault', DeployRepoFromRemote('https://github.com/acidtumbleweed/xe-vault'));
    same('https://github.com/a/b.git', DeployCloneUrl('a/b'));
    same('/tmp/x.git', DeployCloneUrl('/tmp/x.git'));
    ok(DeployRepoOk('a/b') && DeployRepoOk('/tmp/o.git') && !DeployRepoOk('a/../b') && !DeployRepoOk('a b'));
    ok(DeployUnder('/home/u/d/x', '/home/u/d') && DeployUnder('/home/u/d', '/home/u/d/') && !DeployUnder('/home/u/dx', '/home/u/d') && !DeployUnder('/x', ''));
    // Response headers: names lowercased, a repeated name keeps every value (Hostinger adds a second content-security-policy).
    $h = [];
    foreach (["HTTP/2 200 \r\n", "Content-Type: text/html; charset=UTF-8\r\n", "content-security-policy: default-src 'none'; script-src 'self'\r\n",
        "content-security-policy: upgrade-insecure-requests\r\n", "Server: hcdn\r\n", "\r\n"] as $line)
        DeployHeaderLine($h, $line);
    same(['content-type' => 'text/html; charset=UTF-8', 'content-security-policy' => "default-src 'none'; script-src 'self', upgrade-insecure-requests", 'server' => 'hcdn'], $h);
    same('', DeploySaid("  \n"));
    same(': The page isn\'t built: run composer build on the server.', DeploySaid("<b>The page isn't built: run composer build on the server.</b>\nmore\n"));
});

test('deploy: the settings are checked, and the file reads back', function () {
    $good = ['ssh' => 'u1@1.2.3.4', 'port' => 65002, 'dir' => '/home/u1/xe-vault', 'data' => '/home/u1/xe-vault-data',
        'public' => '/home/u1/domains/v.example.com/public_html', 'url' => 'https://v.example.com/', 'php' => '/opt/alt/php83/usr/bin/php -d extension=sodium', 'branch' => 'main'];
    [$s, $p] = DeploySettings($good);
    same([], $p);
    same('https://v.example.com', $s['url']);
    [, $p] = DeploySettings(['ssh' => 'nope', 'port' => 'x', 'dir' => 'relative', 'data' => '/d', 'public' => '/p', 'php' => 'php; rm', 'branch' => '..']);
    same(['ssh', 'port', 'dir', 'php', 'branch'], array_map(fn($x) => strtok($x, ':'), $p));
    [, $p] = DeploySettings(['data' => '/home/u1/xe-vault/data'] + $good);
    ok(count($p) === 1 && str_starts_with($p[0], 'data:'), json_encode($p));
    [, $p] = DeploySettings(['data' => '/home/u1/domains/v.example.com/public_html/data'] + $good);
    ok(count($p) === 1 && str_starts_with($p[0], 'data:'), json_encode($p));
    [, $p] = DeploySettings(['public' => '/home/u1/xe-vault/public'] + $good);
    ok(count($p) === 1 && str_starts_with($p[0], 'public:'), json_encode($p));
    [, $p] = DeploySettings(['url' => 'ftp://x'] + $good);
    ok(count($p) === 1 && str_starts_with($p[0], 'url:'), json_encode($p));
    [, $p] = DeploySettings(['php' => 'php -d extension=sodium -d memory_limit=512M'] + $good);
    same([], $p);
    $back = eval('?>' . DeploySettingsFile($s));
    foreach (DEPLOY_SETTINGS as $k)
        same($s[$k], $back[$k], $k);
});

test('deploy: PHP choices and the look at the server', function () {
    $out = "HOME=/home/u1\nPHPV=8.1.34\nALT=/opt/alt/php84/usr/bin/php\nALT=/opt/alt/php83/usr/bin/php\nSODIUM=php=no\nSODIUM=/opt/alt/php83/usr/bin/php=flag\n"
        . "SODIUM=/opt/alt/php84/usr/bin/php=no\nDOMAIN=v.example.com\nPOINT=v.example.com=/home/u1/xe-vault\nDOMAIN=other.example.com\nPOINT=other.example.com=\n"
        . "APP=/home/u1/xe-vault\nDATA=/home/u1/xe-vault=/home/u1/xe-vault-data\nnoise\nAPP=../x\n";
    $p = DeployProbeParse($out);
    same('/home/u1', $p['home']);
    same('8.1.34', $p['php']);
    same(['/opt/alt/php83/usr/bin/php', '/opt/alt/php84/usr/bin/php'], $p['alts']);
    same(['v.example.com' => '/home/u1/xe-vault', 'other.example.com' => ''], $p['points']);
    same(['/home/u1/xe-vault'], $p['apps']);
    same(['/home/u1/xe-vault' => '/home/u1/xe-vault-data'], $p['data']);
    same('/opt/alt/php83/usr/bin/php -d extension=sodium', DeployPhpChoice('8.3', $p['alts'], $p['sodium']));
    same('', DeployPhpChoice('8.4', $p['alts'], $p['sodium']), 'no sodium at all');
    same('', DeployPhpChoice('8.2', $p['alts'], $p['sodium']), 'not on the server');
    same('/usr/bin/php', DeployPhpChoice('/usr/bin/php', $p['alts'], $p['sodium']));
    same('/opt/alt/php83/usr/bin/php -d extension=sodium', DeployPhpBest($p));
    same('php', DeployPhpBest(['php' => '8.3.1', 'sodium' => ['php' => 'yes'], 'alts' => []]));
    same('', DeployPhpBest(['php' => '8.1.0', 'sodium' => [], 'alts' => []]));
    same('8.3', DeployPhpVersion('/opt/alt/php83/usr/bin/php'));
});

test('deploy: the setup questions, with a fake look at the server', function () {
    $answers = [];
    $ask = function (string $q, string $default) use (&$answers) {
        $a = array_shift($answers);
        return $a === null || $a === '' ? $default : $a;
    };
    // Two domains, one pointing at a copy of the app whose config names its data folder; the plain php too old, 8.3 wants the flag.
    $answers = ['ssh -p 65002 u1@1.2.3.4', '', '1', '', '', '', '', '', ''];
    $probe = fn($ssh, $port) => DeployProbeParse("HOME=/home/u1\nPHPV=8.1.34\nALT=/opt/alt/php83/usr/bin/php\nSODIUM=php=no\nSODIUM=/opt/alt/php83/usr/bin/php=flag\n"
        . "DOMAIN=v.example.com\nPOINT=v.example.com=/home/u1/xe-vault\nDOMAIN=other.example.com\nAPP=/home/u1/xe-vault\nDATA=/home/u1/xe-vault=/home/u1/xe-vault-data\n");
    [$s, $out] = quiet(fn() => DeploySetup($ask, $probe));
    same('u1@1.2.3.4', $s['ssh']);
    same(65002, $s['port']);
    same('/home/u1/xe-vault', $s['dir']);
    same('/home/u1/xe-vault-data', $s['data']);
    same('/home/u1/domains/v.example.com/public_html', $s['public']);
    same('https://v.example.com', $s['url']);
    same('/opt/alt/php83/usr/bin/php -d extension=sodium', $s['php']);
    same('main', $s['branch']);
    ok(str_contains($out, 'Domains on this server') && str_contains($out, 'points at /home/u1/xe-vault') && str_contains($out, 'sodium loads with -d extension=sodium'), $out);
    // No domains folder: the paths typed; a data folder inside the app is refused and asked again; "8.3" with sodium built in.
    $answers = ['u1@1.2.3.4', '', '/home/u1/xe-vault', '/home/u1/xe-vault/data', '/home/u1/xe-vault-data', '/home/u1/public_html', '', '8.3', ''];
    $probe = fn() => DeployProbeParse("HOME=/home/u1\nPHPV=8.3.0\nSODIUM=php=yes\nALT=/opt/alt/php83/usr/bin/php\nSODIUM=/opt/alt/php83/usr/bin/php=yes\n");
    [$s, $out] = quiet(fn() => DeploySetup($ask, $probe));
    same('/home/u1/xe-vault-data', $s['data']);
    ok(str_contains($out, 'data: the data folder must be outside'), $out);
    same('/home/u1/public_html', $s['public']);
    same('', $s['url']);
    same('/opt/alt/php83/usr/bin/php', $s['php']);
    // A version the server lacks is asked again; without a look at the server (no ssh here) the defaults are plain.
    $answers = ['u1@1.2.3.4', '2222', '/home/u1/xe-vault', '', '/home/u1/domains/v.example.com/public_html', '', '8.5', '/usr/local/bin/php', ''];
    [$s, $out] = quiet(fn() => DeploySetup($ask, fn() => DeployProbeParse("HOME=/home/u1\nALT=/opt/alt/php83/usr/bin/php\nSODIUM=/opt/alt/php83/usr/bin/php=yes\n")));
    same(2222, $s['port']);
    same('/home/u1/xe-vault-data', $s['data']);
    same('https://v.example.com', $s['url']);
    same('/usr/local/bin/php', $s['php']);
    ok(str_contains($out, 'no PHP 8.5 with sodium'), $out);
    $answers = ['u1@1.2.3.4', '', '/home/u1/xe-vault', '', '/home/u1/domains/v.example.com/public_html', '', '', ''];
    [$s] = quiet(fn() => DeploySetup($ask, null));
    same(['php', 65002, 'https://v.example.com'], [$s['php'], $s['port'], $s['url']]);
    // Changing settings: the values so far are the defaults.
    $answers = ['', '', '', '', '', '', '', ''];
    [$t] = quiet(fn() => DeploySetup($ask, null, $s));
    same($s, $t);
});

test('deploy: the site seen from outside, against a fake site', function () {
    $site = function (array $over = []) {
        return function (string $url) use ($over): array {
            $path = (string)parse_url($url, PHP_URL_PATH);
            if (isset($over[$url]))
                return $over[$url];
            if (isset($over[$path]))
                return $over[$path];
            if (parse_url($url, PHP_URL_SCHEME) === 'http')
                return [301, ['location' => 'https://v.example.com/'], ''];
            if ($path === '/')
                return [200, ['content-security-policy' => "default-src 'none'; script-src 'self'", 'strict-transport-security' => 'max-age=31536000'], '<!DOCTYPE html><html><body>xe-vault</body></html>'];
            if ($path === '/api/me')
                return [200, ['content-type' => 'application/json'], json_encode(['name' => null, 'admin' => false, 'signup' => 'invite', 'firstAdmin' => false])];
            if ($path === '/js/app.js')
                return [200, ['cache-control' => 'private, no-cache'], '// js'];
            return [404, [], '{"error":"No such thing."}'];
        };
    };
    $levels = fn(array $r) => array_count_values(array_column($r, 0));
    $r = DeployHttpChecks('https://v.example.com', $site());
    same(['ok' => 7], $levels($r), json_encode($r));
    // The host's own policy beside the app's (as Hostinger sends them, joined by DeployHeaderLine): still the app's, and the other named.
    $r = DeployHttpChecks('https://v.example.com', $site(['https://v.example.com/' => [200, ['content-security-policy' => "default-src 'none'; script-src 'self', upgrade-insecure-requests", 'strict-transport-security' => 'max-age=1'], '<html>xe-vault</html>']]));
    same(['ok' => 7], $levels($r), json_encode($r));
    ok(str_contains($r[1][1], "default-src 'none'") && str_contains($r[1][1], 'the host adds its own policy: upgrade-insecure-requests'), $r[1][1]);
    $r = DeployHttpChecks('https://v.example.com', $site(['https://v.example.com/' => [200, ['content-security-policy' => 'upgrade-insecure-requests', 'server' => 'hcdn'], '<html>xe-vault</html>']]));
    ok($r[1][0] === 'warn' && str_contains($r[1][1], 'headers that came: content-security-policy, server'), $r[1][1]);
    // http://, open sign-ups and no admin yet, an hour's caching: warnings.
    $r = DeployHttpChecks('http://v.example.com', $site(['/' => [200, [], '<html>x</html>'], '/api/me' => [200, [], json_encode(['name' => null, 'signup' => 'open', 'firstAdmin' => true])],
        '/js/app.js' => [200, ['cache-control' => 'max-age=3600'], '']]));
    same(['ok' => 3, 'warn' => 5], $levels($r), json_encode($r));
    // A private file served and a dead API: failures, with what the server said.
    $r = DeployHttpChecks('https://v.example.com', $site(['/web/config.php' => [200, [], ''], '/api/me' => [500, [], "The page isn't built: run composer build on the server.\n"]]));
    same(['ok' => 5, 'fail' => 2], $levels($r), json_encode($r));
    $text = implode("\n", array_column($r, 1));
    ok(str_contains($text, "The page isn't built") && str_contains($text, 'web/config.php'), $text);
    // Nothing loads: one line, with what the server said; a page that isn't the app's.
    $r = DeployHttpChecks('https://v.example.com', fn() => [503, [], "The page isn't built: run composer build on the server.\n"]);
    same(1, count($r));
    ok($r[0][0] === 'fail' && str_contains($r[0][1], 'HTTP 503') && str_contains($r[0][1], "isn't built"), $r[0][1]);
    $r = DeployHttpChecks('https://v.example.com', fn() => [200, [], 'Index of /']);
    ok(str_contains($r[0][1], 'is the web root pointed at the app'), $r[0][1]);
});

test('deploy: the server side in a temp copy of this repository, driven by the local side', function () use ($root, $tmp) {
    if (DeployWhich(['git']) === null || DeployWhich(['composer2', 'composer']) === null)
    {
        echo "     (skipped: git and composer are needed)\n";
        return;
    }
    putenv('COMPOSER_ALLOW_SUPERUSER=1');
    $php = PHP_BINARY;
    $origin = "$tmp/origin.git";
    sh('git clone --quiet --bare ' . escapeshellarg($root) . ' ' . escapeshellarg($origin));
    $sha = sh('git -C ' . escapeshellarg($root) . ' rev-parse HEAD');
    sh('git -C ' . escapeshellarg($origin) . ' update-ref refs/heads/deploytest ' . $sha);
    $app = "$tmp/app";
    $data = "$tmp/xe-vault-data";
    $public = "$tmp/domains/v.example.com/public_html";
    mkdir($public, 0755, true);
    file_put_contents("$public/default.php", "<?php // the host's placeholder page\n");
    $s = ['ssh' => 'u1@127.0.0.1', 'port' => 65002, 'dir' => $app, 'data' => $data, 'public' => $public, 'url' => '', 'php' => $php, 'branch' => 'deploytest'];
    $file = "$tmp/deploy.php";
    file_put_contents($file, DeploySettingsFile($s));
    $GLOBALS['deployLocalShell'] = true;   // "ssh" = a shell on this computer
    $GLOBALS['deployNoFetch'] = true;
    $GLOBALS['deployWaitHint'] = 600;
    $head = fn() => sh('git -C ' . escapeshellarg($app) . ' rev-parse HEAD');
    try
    {
        // Before anything: the app isn't there.
        [$code, $out] = quiet(fn() => DeployLocal(['check' => true, 'config' => $file]));
        same(1, $code);
        ok(str_contains($out, "Nothing is installed at $app yet"), $out);
        // The clone step, and again (it's there).
        $remote = function (array $more, int $timeout = 300) use ($s) {
            $r = DeployRemote($s, array_merge(DeployHereArgs($s), $more), $timeout, $code);
            return [$r, $code];
        };
        [[$r, $code], $out] = quiet(fn() => $remote(['--install-step=clone', '--repo=' . $origin]));
        same(0, $code, $out . json_encode($r));
        ok(!empty($r['ok']) && empty($r['there']), $out);
        ok(is_file("$app/web/bin/xevault") && is_dir("$app/.git"), 'cloned');
        [[$r]] = quiet(fn() => $remote(['--install-step=clone']));
        ok(!empty($r['there']), 'a second time: there');
        // The packages, copied in: Composer then checks the lock and has nothing to fetch.
        sh('cp -a ' . escapeshellarg("$root/vendor") . ' ' . escapeshellarg("$app/vendor"));

        // The first deploy (--installing): packages, pages, the pointer written, the stray moved aside; no config yet is only a note.
        [[$r, $code], $out] = quiet(fn() => $remote(['--installing'], 600));
        same(0, $code, $out);
        ok(!empty($r['ok']) && $r['config'] === false, $out);
        ok(is_file("$app/build/web.php") && !is_dir("$app/build.next"), 'built');
        same(realpath("$app/web/public/index.php"), DeployPointerTarget($public), $out);
        same(file_get_contents("$app/web/public/.htaccess"), file_get_contents("$public/.htaccess"));
        ok(!is_file("$public/default.php") && count(glob("$public.old-*/default.php")) === 1, 'the stray moved aside, kept');
        ok(str_contains($out, 'No web/config.php yet: the setup comes next') && str_contains($out, 'The web root points here now'), $out);

        // The setup, as --install runs it on the server's terminal (here: the admin named, the password piped in).
        $env = array_diff_key(getenv(), ['XEVAULT_WEB_CONFIG' => 1]);
        $p = proc_open([$php, 'web/bin/xevault', 'setup', "--data=$data", '--admin=admin'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $app, $env);
        fwrite($pipes[0], "correct horse battery staple\n");
        fclose($pipes[0]);
        $setupOut = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        same(0, proc_close($p), $setupOut);

        // --check from the local side: everything in place (no url: the outside checks are skipped).
        [$code, $out] = quiet(fn() => DeployLocal(['check' => true, 'config' => $file]));
        same(0, $code, $out);
        foreach (['✓ PHP ' . PHP_VERSION, '✓ The code is at', '✓ Up to date with origin/deploytest', '✓ The packages are installed', '✓ The page is built',
            "✓ The data folder is $data, outside", '✓ The config says HTTPS', '✓ Sign-ups: invite', '✓ The admin is admin', '✓ The web root points here'] as $want)
            ok(str_contains($out, $want), "$want\n$out");
        ok(!str_contains($out, '✗') && !str_contains($out, '!!'), $out);

        // A commit on origin: --dry-run names it and changes nothing; a file changed on the server refuses a deploy; then it comes in.
        $dev = "$tmp/dev";
        sh('git clone --quiet --branch deploytest ' . escapeshellarg($origin) . ' ' . escapeshellarg($dev));
        file_put_contents("$dev/README.md", "\nA line for the deploy test.\n", FILE_APPEND);
        sh('git -C ' . escapeshellarg($dev) . ' -c user.name=t -c user.email=t@example.com commit -q -am "A test commit for the deploy" && git -C ' . escapeshellarg($dev) . ' push -q origin deploytest');
        $new = sh('git -C ' . escapeshellarg($dev) . ' rev-parse HEAD');
        [$code, $out] = quiet(fn() => DeployLocal(['dry-run' => true, 'config' => $file]));
        same(0, $code, $out);
        ok(str_contains($out, 'Coming in: 1 commit') && str_contains($out, 'A test commit for the deploy') && str_contains($out, 'README.md') && str_contains($out, 'Dry run'), $out);
        same($sha, $head(), 'unchanged by the dry run');
        file_put_contents("$app/README.md", "changed on the server\n", FILE_APPEND);
        [$code, $out] = quiet(fn() => DeployLocal(['config' => $file]));
        same(1, $code, $out);
        ok(str_contains($out, 'changed on the server') && str_contains($out, 'README.md'), $out);
        same($sha, $head(), 'refused');
        sh('git -C ' . escapeshellarg($app) . ' checkout -q -- README.md');
        [$code, $out] = quiet(fn() => DeployLocal(['config' => $file]));
        same(0, $code, $out);
        same($new, $head(), 'deployed');
        ok(str_contains($out, 'Deployed ' . substr($new, 0, 12)) && str_contains($out, 'Done.') && str_contains($out, '✓ The web root points here') && !str_contains($out, 'points here now'), $out);
        $last = json_decode((string)file_get_contents("$app/" . DEPLOY_LAST), true);
        same([$sha, $new, 'deploytest'], [$last['from'], $last['to'], $last['branch']]);
        same('0600', substr(sprintf('%o', fileperms("$app/web/config.php")), -4));
        same('0700', substr(sprintf('%o', fileperms($data)), -4));

        // Rollback: the code back, the vaults untouched; a second rollback is refused.
        [$code, $out] = quiet(fn() => DeployLocal(['rollback' => true, 'config' => $file]));
        same(0, $code, $out);
        same($sha, $head(), 'rolled back');
        ok(is_file("$data/admin") && is_file("$app/build/web.php"), 'the data folder as it was, the page built');
        [$code, $out] = quiet(fn() => DeployLocal(['rollback' => true, 'config' => $file]));
        same(1, $code, $out);
        ok(str_contains($out, 'already rolled back'), $out);
        [$code, $out] = quiet(fn() => DeployLocal(['check' => true, 'config' => $file]));
        ok(str_contains($out, 'rolled back') && str_contains($out, '1 newer commit'), $out);

        // Bad settings are named and nothing runs.
        file_put_contents("$tmp/bad.php", "<?php return ['ssh' => 'x', 'dir' => '/a', 'data' => '/a/data', 'public' => '/a'];");
        [$code, $out] = quiet(fn() => DeployLocal(['check' => true, 'config' => "$tmp/bad.php"]));
        same(2, $code, $out);
        ok(str_contains($out, 'ssh:') && str_contains($out, 'data:') && str_contains($out, 'public:'), $out);
    }
    finally
    {
        unset($GLOBALS['deployLocalShell'], $GLOBALS['deployNoFetch']);
    }
});

if (!defined('XEVAULT_TESTS_CONTINUE'))
{
    echo "\n$passed passed, $failed failed\n";
    exit($failed ? 1 : 0);
}
