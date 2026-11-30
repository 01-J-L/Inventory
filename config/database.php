<?php

declare(strict_types=1);

/*
 * MySQL / MariaDB connection. Credentials live only in .env (never in Git).
 */
return [
    'host' => env('DB_HOST', '127.0.0.1'),
    'port' => (int) env('DB_PORT', 3306),
    'database' => env('DB_DATABASE', 'naturganic_pos'),
    'username' => env('DB_USERNAME', 'root'),
    'password' => (string) env('DB_PASSWORD', ''),

    // Optional Unix socket (Linux servers). Leave empty on XAMPP/Laragon.
    'socket' => (string) env('DB_SOCKET', ''),

    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',

    // Seconds to wait for the server before giving up.
    'timeout' => 5,
];
