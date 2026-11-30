<?php

declare(strict_types=1);

/*
 * Shared bootstrap for the web front controller, the CLI tools in bin/ and
 * the test runner. Loads the autoloader and helpers; does not handle a request.
 */

if (PHP_VERSION_ID < 80200) {
    http_response_code(500);
    exit('Naturganic POS requires PHP 8.2 or newer. This server runs PHP ' . PHP_VERSION . '.');
}

define('BASE_PATH', dirname(__DIR__));

$composerAutoload = BASE_PATH . '/vendor/autoload.php';

if (is_file($composerAutoload)) {
    // Composer maps App\ -> app/ and loads app/Helpers/functions.php (see composer.json).
    require $composerAutoload;
} else {
    // Fallback so the app still boots before "composer install" has been run.
    // Excel import/export (PhpSpreadsheet) needs Composer and reports that clearly.
    spl_autoload_register(static function (string $class): void {
        if (!str_starts_with($class, 'App\\')) {
            return;
        }
        $file = BASE_PATH . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    });
    require BASE_PATH . '/app/Helpers/functions.php';
}
