<?php

declare(strict_types=1);

/**
 * Application bootstrap.
 *
 * Works with or without Composer's vendor/ directory: when vendor/autoload.php
 * is missing (e.g. a shared host where Composer cannot run), a minimal PSR-4
 * autoloader for the App\ namespace is registered instead. The runtime has no
 * third-party dependencies; Composer is only required for running the tests.
 */

define('KZ_ROOT', dirname(__DIR__));

if (is_file(KZ_ROOT . '/vendor/autoload.php')) {
    require_once KZ_ROOT . '/vendor/autoload.php';
} else {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'App\\';
        if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
            return;
        }
        $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
        $file = KZ_ROOT . '/app/' . $relative . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}

require_once KZ_ROOT . '/app/Support/helpers.php';

mb_internal_encoding('UTF-8');
date_default_timezone_set('UTC');
