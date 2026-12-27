<?php

namespace XeVault\Web;

use XeAgent\Clock;

/**
 * Mail from this server: the codes of the second sign-in step (Second.php), a test mail from the CLI. One of three
 * transports, the config's `mail` (php web/bin/xevault mail … writes it; none = this server can't send mail, the
 * page says so, and the second step can't be turned on):
 *
 *   ['transport' => 'smtp', 'host' => 'smtp.example.com', 'port' => 465, 'user' => 'vault@example.com', 'pass' => '…',
 *    'from' => 'vault@example.com', 'name' => 'xe-vault']
 *       a mailbox's SMTP: TLS from the start on 465, STARTTLS on any other port (a password never goes over a plain
 *       connection, except to a relay on this same machine), AUTH LOGIN. Hostinger: smtp.hostinger.com, 465, a mailbox
 *       made on the domain in hPanel; the user is the full address.
 *   ['transport' => 'php', 'from' => 'vault@example.com', 'name' => 'xe-vault']
 *       PHP's mail(): the host's own sendmail. Nothing to make, but shared hosts' mail often lands in spam.
 *   ['transport' => 'folder', 'dir' => '/path']
 *       each mail written as a file there and sent nowhere: tests, and a server on your own computer.
 *
 * Plain text, one address a mail. Nothing of a mail is logged; the address it went to is the caller's business.
 */
final class Mail
{
    public const TRANSPORTS = ['smtp', 'php', 'folder'];
    public const NONE = 'This server can\'t send mail: its admin hasn\'t set that up yet (php web/bin/xevault mail, on the server).';

    /** Whether this server can send mail (the config has a transport). */
    public static function Ready(): bool
    {
        return isset(Config::Get()['mail']);
    }

    /** The config's `mail`, checked (Config::Get does this on every read): the transport and what it needs; null for none. */
    public static function Check(mixed $m): ?array
    {
        if ($m === null)
            return null;
        if (!is_array($m) || !in_array($m['transport'] ?? null, self::TRANSPORTS, true))
            throw new \RuntimeException('web/config.php: mail needs a transport, smtp, php or folder (php web/bin/xevault mail).');
        $need = ['smtp' => ['host', 'port', 'user', 'pass', 'from'], 'php' => ['from'], 'folder' => ['dir']][$m['transport']];
        foreach ($need as $k)
            if (!isset($m[$k]) || $m[$k] === '' || !(is_string($m[$k]) || is_int($m[$k])))
                throw new \RuntimeException("web/config.php: mail ({$m['transport']}) needs $k (php web/bin/xevault mail).");
        if (isset($m['from']))
            $m['from'] = self::CheckAddress((string)$m['from'], 'The sender address in web/config.php (mail: from)');
        if ($m['transport'] === 'smtp')
        {
            $m['port'] = (int)$m['port'];
            if ($m['port'] < 1 || $m['port'] > 65535 || preg_match('~[\s/:]~', (string)$m['host']))
                throw new \RuntimeException('web/config.php: mail needs a host name and a port from 1 to 65535.');
        }
        return $m;
    }

    /** An address checked: one mailbox, no spaces or line breaks, 254 characters at most; answered trimmed. */
    public static function CheckAddress(string $to, string $what = 'That email address'): string
    {
        $to = trim($to);
        if ($to === '' || strlen($to) > 254 || preg_match('~[\s,;<>"]~', $to) || !filter_var($to, FILTER_VALIDATE_EMAIL))
            throw new \InvalidArgumentException("$what isn't one (name@example.com).");
        return $to;
    }

    /** The address as the page may show it: its first letter, stars, the domain (j***@example.com). */
    public static function Hint(string $to): string
    {
        $at = strrpos($to, '@');
        return $at === false ? '***' : substr($to, 0, 1) . '***' . substr($to, $at);
    }

    /** A plain-text mail to one address. Throws (RuntimeException) with one sentence when it couldn't go. */
    public static function Send(string $to, string $subject, string $text): void
    {
        $m = Config::Get()['mail'] ?? null;
        if ($m === null)
            throw new \RuntimeException(self::NONE);
        $to = self::CheckAddress($to);
        $from = (string)($m['from'] ?? 'xe-vault@localhost');
        $name = preg_replace('~[\r\n"\\\\]~', '', trim((string)($m['name'] ?? 'xe-vault'))) ?: 'xe-vault';
        $subject = trim(preg_replace('~\s+~', ' ', $subject));
        $domain = substr(strrchr($from, '@') ?: '@localhost', 1);
        $headers = [
            'From: ' . self::Word($name) . " <$from>",
            "To: $to",
            'Subject: ' . self::Word($subject),
            'Date: ' . gmdate('D, d M Y H:i:s +0000', Clock::Now()),
            'Message-ID: <' . bin2hex(random_bytes(12)) . "@$domain>",
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=utf-8',
            'Content-Transfer-Encoding: 8bit',
            'Auto-Submitted: auto-generated',
        ];
        $body = preg_replace('~\r\n?|\n~', "\r\n", rtrim($text)) . "\r\n";
        switch ($m['transport'])
        {
            case 'folder':
                self::ToFolder((string)$m['dir'], $headers, $body);
                return;
            case 'php':
                self::ByPhp($to, $headers, $body, $from);
                return;
            default:
                self::BySmtp($m, $from, $to, $headers, $body);
        }
    }

    /** A header's word, encoded when it isn't plain ASCII (RFC 2047). */
    private static function Word(string $s): string
    {
        return preg_match('~^[\x20-\x7e]*$~', $s) ? $s : '=?UTF-8?B?' . base64_encode($s) . '?=';
    }

    private static function ToFolder(string $dir, array $headers, string $body): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true))
            throw new \RuntimeException('The mail folder can\'t be made.');
        $file = $dir . '/' . str_replace('.', '-', sprintf('%.6F', microtime(true))) . '-' . bin2hex(random_bytes(3)) . '.eml';
        if (@file_put_contents($file, implode("\r\n", $headers) . "\r\n\r\n" . $body) === false)
            throw new \RuntimeException('The mail couldn\'t be written to the mail folder.');
    }

    private static function ByPhp(string $to, array $headers, string $body, string $from): void
    {
        $subject = '';
        $rest = [];
        foreach ($headers as $h)
            if (str_starts_with($h, 'Subject: '))
                $subject = substr($h, 9);
            elseif (!str_starts_with($h, 'To: '))
                $rest[] = $h;
        // The envelope sender too, where the host lets a script say (an address of plain characters only: it goes on a command line).
        $extra = preg_match('~^[A-Za-z0-9._+=-]+@[A-Za-z0-9.-]+$~', $from) ? "-f$from" : '';
        if (!@mail($to, $subject, str_replace("\r\n", "\n", $body), implode("\r\n", $rest), $extra))
            throw new \RuntimeException('The server\'s own mail (PHP\'s mail()) refused the message: check the host\'s mail settings, or use SMTP (php web/bin/xevault mail smtp …).');
    }

    /** The SMTP dialogue: EHLO, TLS (from the start on 465, STARTTLS elsewhere), AUTH LOGIN, the envelope, the message. */
    private static function BySmtp(array $m, string $from, string $to, array $headers, string $body): void
    {
        $host = (string)$m['host'];
        $port = (int)$m['port'];
        $tls = $port === 465;
        $sameMachine = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true]]);
        $fp = @stream_socket_client(($tls ? 'ssl://' : 'tcp://') . "$host:$port", $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
        if ($fp === false)
            throw new \RuntimeException("The mail server $host:$port can't be reached" . ($errstr !== '' ? ' (' . self::Short($errstr) . ')' : '') . '.');
        stream_set_timeout($fp, 20);
        try
        {
            $read = function () use ($fp, $host): array {
                $lines = [];
                do
                {
                    $line = fgets($fp, 4096);
                    if ($line === false)
                        throw new \RuntimeException("The mail server $host stopped answering.");
                    $lines[] = rtrim($line, "\r\n");
                } while (strlen($line) > 3 && $line[3] === '-');
                return [(int)substr($lines[0], 0, 3), implode("\n", $lines)];
            };
            $say = function (string $cmd, array $ok, string $what) use ($fp, $read, $host): string {
                fwrite($fp, "$cmd\r\n");
                [$code, $text] = $read();
                if (!in_array($code, $ok, true))
                    throw new \RuntimeException("The mail server $host refused $what: " . self::Short($text) . '.');
                return $text;
            };
            [$code, $text] = $read();
            if ($code !== 220)
                throw new \RuntimeException("The mail server $host didn't greet: " . self::Short($text) . '.');
            $me = preg_replace('~[^A-Za-z0-9.-]~', '', (string)(gethostname() ?: '')) ?: 'localhost';
            $caps = $say("EHLO $me", [250], 'the greeting');
            if (!$tls)
            {
                if (stripos($caps, 'STARTTLS') !== false)
                {
                    $say('STARTTLS', [220], 'STARTTLS');
                    if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT))
                        throw new \RuntimeException("The mail server $host: TLS couldn't be started (its certificate doesn't match, or the port is wrong).");
                    $caps = $say("EHLO $me", [250], 'the greeting after TLS');
                }
                elseif (!$sameMachine)
                    throw new \RuntimeException("The mail server $host:$port offers no TLS, and the mailbox's password doesn't go over a plain connection: use port 465, or one with STARTTLS.");
            }
            $say('AUTH LOGIN', [334], 'the sign-in');
            $say(base64_encode((string)$m['user']), [334], 'the user name');
            $say(base64_encode((string)$m['pass']), [235], 'the mailbox\'s password (check the user and password in web/config.php)');
            $say("MAIL FROM:<$from>", [250], "the sender $from");
            $say("RCPT TO:<$to>", [250, 251], 'the address');
            $say('DATA', [354], 'the message');
            // A line of the message that starts with a dot gets another (so the message's end, a dot alone, is the only one).
            $data = preg_replace('~^\.~m', '..', implode("\r\n", $headers) . "\r\n\r\n" . $body);
            fwrite($fp, $data . ".\r\n");
            [$code, $text] = $read();
            if ($code !== 250)
                throw new \RuntimeException("The mail server $host didn't take the message: " . self::Short($text) . '.');
            fwrite($fp, "QUIT\r\n");
        }
        finally
        {
            fclose($fp);
        }
    }

    /** A server's words, one line, short, printable. */
    private static function Short(string $text): string
    {
        $line = preg_replace('~[^\x20-\x7e]~', ' ', strtok($text, "\n") ?: '');
        return rtrim(mb_strimwidth(trim($line), 0, 120, '…'), '.');
    }
}
