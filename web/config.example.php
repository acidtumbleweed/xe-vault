<?php

// xe-vault on the web: the server's settings. Copy this file to web/config.php (it's never committed; `php web/bin/xevault
// setup` writes it for you with a fresh pepper) and set the paths for your host.
return [
    // Where accounts, their vaults, sessions and invites are kept. OUTSIDE the web root (not under public_html).
    'data' => '/home/u123456789/xe-vault-data',
    // A random secret of this server's: the sign-in verifiers are keyed with it, so a copied data folder alone can't
    // be used to try passwords against the verifiers. 64 hex characters (`php -r 'echo bin2hex(random_bytes(32));'`).
    'pepper' => '',
    // The most each account's vault may hold (bytes), and the most items (files + the passwords).
    'quota' => 256 * 1024 * 1024,
    'max_items' => 2100,
    // A session ends after this many minutes without a request, and after this many hours whatever happens.
    'session_idle' => 30,
    'session_max' => 12,
    // Live, always true (HTTPS): the cookie is Secure and __Host-, and HSTS is sent. false only for php -S on your own computer.
    'https' => true,
];
