<?php

declare(strict_types=1);

/*
 * Single public entry point. Apache (or Nginx) sends every request that is
 * not a real file in public/ to this script. Nothing else is web-reachable.
 */

// PHP built-in server (php -S): let it serve real files such as CSS directly.
if (PHP_SAPI === 'cli-server') {
    $file = __DIR__ . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (is_file($file) && !str_ends_with($file, '.php')) {
        return false;
    }
}

require dirname(__DIR__) . '/app/bootstrap.php';

App\Core\App::run();
