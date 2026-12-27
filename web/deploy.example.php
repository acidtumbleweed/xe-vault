<?php
// web/bin/deploy's settings: where the live site is. `php web/bin/deploy --setup` writes web/deploy.php (git-ignored)
// by asking, looking at the server for the answers; or copy this there and fill it in. Nothing secret: SSH uses your
// key, and the server's secrets (the pepper, the vaults) stay in web/config.php and the data folder there.
return [
    'ssh'    => 'u123456789@123.45.67.89',                           // hPanel → Advanced → SSH Access: username@IP
    'port'   => 65002,                                               // Hostinger's SSH port
    'dir'    => '/home/u123456789/xe-vault',                         // the app: a git clone outside every web root
    'data'   => '/home/u123456789/xe-vault-data',                    // every vault, encrypted: outside the web root and the app
    'public' => '/home/u123456789/domains/vault.example.com/public_html', // the domain's web root: a pointer index.php goes there
    'url'    => 'https://vault.example.com',                         // checked from your computer after each deploy
    'php'    => '/opt/alt/php83/usr/bin/php -d extension=sodium',    // a PHP 8.2+ command on the server, loading sodium
    'branch' => 'main',                                              // what goes live: origin/<branch>
];
