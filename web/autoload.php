<?php

/*
 * Composer's autoloader, and the web's classes (web/src, namespace XeVault\Web) even when that autoloader was dumped
 * before they existed: a checkout pulled since, without `composer install` again. Composer's own wins whenever it
 * knows them. The web's front controller, the admin's commands and the web tests load through here.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

if (!class_exists(\XeVault\Web\Config::class))
    spl_autoload_register(function (string $class): void {
        $prefix = 'XeVault\\Web\\';
        if (str_starts_with($class, $prefix) && is_file($file = __DIR__ . '/src/' . strtr(substr($class, strlen($prefix)), '\\', '/') . '.php'))
            require $file;
    });
