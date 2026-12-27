<?php

/*
 * A fake SMTP server for tests/web.php: php tests/smtp-fake.php <port> <log>. It takes one connection on 127.0.0.1:<port>,
 * speaks enough SMTP for Mail::BySmtp (EHLO, AUTH LOGIN with the password "sekret", MAIL, RCPT, DATA, QUIT), and
 * writes the whole dialogue to <log>: C: what the client sent, D: the message's lines, S: its own answers.
 */

[$port, $log] = [(int)$argv[1], $argv[2]];
$server = stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
if ($server === false)
    exit(1);
$out = fopen($log, 'w');
// A connection that only opens and closes (the test checking the port is up) isn't the dialogue: wait for one that speaks.
do
{
    $conn = stream_socket_accept($server, 30);
    if ($conn === false)
        exit(1);
    $spoke = false;
    $say = function (string $s) use ($conn, $out): void {
        fwrite($conn, "$s\r\n");
        fwrite($out, "S: $s\n");
    };
    $say('220 fake ESMTP ready');
    $data = false;
    $auth = 0;
    while (($line = fgets($conn)) !== false)
    {
        $spoke = true;
        $line = rtrim($line, "\r\n");
        fwrite($out, ($data ? 'D: ' : 'C: ') . $line . "\n");
        if ($data)
        {
            if ($line === '.')
            {
                $data = false;
                $say('250 OK queued');
            }
            continue;
        }
        $cmd = strtoupper(substr($line, 0, 4));
        if ($cmd === 'EHLO')
        {
            fwrite($conn, "250-fake\r\n250-AUTH LOGIN PLAIN\r\n250 8BITMIME\r\n");
            fwrite($out, "S: 250 fake, AUTH LOGIN PLAIN, 8BITMIME\n");
        }
        elseif ($cmd === 'AUTH')
        {
            $auth = 1;
            $say('334 VXNlcm5hbWU6');
        }
        elseif ($auth === 1)
        {
            $auth = 2;
            $say('334 UGFzc3dvcmQ6');
        }
        elseif ($auth === 2)
        {
            $auth = 0;
            $say(base64_decode($line) === 'sekret' ? '235 Authentication succeeded' : '535 Authentication credentials invalid');
        }
        elseif ($cmd === 'MAIL' || $cmd === 'RCPT')
            $say('250 OK');
        elseif ($cmd === 'DATA')
        {
            $data = true;
            $say('354 Go ahead');
        }
        elseif ($cmd === 'QUIT')
        {
            $say('221 Bye');
            break;
        }
        else
            $say('500 What?');
        }
    fclose($conn);
} while (!$spoke);
fclose($out);
