<?php

// xe-vault on the web: the server's settings. Copy this file to web/config.php (it's never committed; `php web/bin/xevault
// setup` writes it for you with a fresh pepper) and set the paths for your host.
return [
    // Where accounts, their vaults, sessions and invites are kept. OUTSIDE the web root (not under public_html).
    'data' => '/home/u123456789/xe-vault-data',
    // A random secret of this server's: the sign-in verifiers are keyed with it, so a copied data folder alone can't
    // be used to try passwords against the verifiers. 64 hex characters (`php -r 'echo bin2hex(random_bytes(32));'`).
    'pepper' => '',
    // Who may make an account on the sign-in page: 'invite' (an invite code from `php web/bin/xevault invite`, one
    // account each), 'open' (anyone who finds the page: your own computer, or a server for people you trust), 'off'
    // (nobody, until you say otherwise). `php web/bin/xevault signup <rule>` changes it.
    'signup' => 'invite',
    // The admin is an account (its id is in <data>/admin): `php web/bin/xevault setup` makes it, `xevault admin <name>`
    // names another. true here makes the first account made on the page the admin, while there's none: only for a
    // server on your own computer (xe-developer's Serve), never one strangers can reach.
    'first_admin' => false,
    // The most accounts this server takes, the most each account's vault may hold (bytes), and the most items (files + the passwords).
    'max_accounts' => 100,
    'quota' => 256 * 1024 * 1024,
    'max_items' => 2100,
    // A session ends after this many minutes without a request, and after this many hours whatever happens.
    'session_idle' => 30,
    'session_max' => 12,
    // Live, always true (HTTPS): the cookie is Secure and __Host-, and HSTS is sent. false only for php -S on your own computer.
    'https' => true,
    // How this server sends mail: the codes of the optional second sign-in step (Settings on the page). Leave it out
    // and nobody can turn that on. `php web/bin/xevault mail smtp|php|folder …` writes it (smtp asks the mailbox's
    // password at the terminal). A mailbox's SMTP (Hostinger: a mailbox made on the domain in hPanel, smtp.hostinger.com,
    // 465; TLS from the start on 465, STARTTLS on any other port):
    'mail' => ['transport' => 'smtp', 'host' => 'smtp.hostinger.com', 'port' => 465, 'user' => 'vault@vault.example.com', 'pass' => '', 'from' => 'vault@vault.example.com', 'name' => 'xe-vault'],
    // or the host's own mail(): ['transport' => 'php', 'from' => 'vault@vault.example.com', 'name' => 'xe-vault']
    // or, on your own computer, files in a folder, sent nowhere: ['transport' => 'folder', 'dir' => '/tmp/xe-vault-mail']
];
