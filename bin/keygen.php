<?php

declare(strict_types=1);

/*
 * Generates a random APP_KEY and writes it into .env.
 *
 *   php bin/keygen.php            set the key if it is empty
 *   php bin/keygen.php --force    replace an existing key
 *
 * Replacing the key later invalidates any outstanding password-reset links.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this script from the command line.');
}

$root = dirname(__DIR__);
$envFile = $root . '/.env';

if (!is_file($envFile)) {
    if (!copy($root . '/.env.example', $envFile)) {
        fwrite(STDERR, "Could not create .env from .env.example\n");
        exit(1);
    }
    echo "Created .env from .env.example\n";
}

$contents = (string) file_get_contents($envFile);
$force = in_array('--force', $argv, true);

if (preg_match('/^APP_KEY=([0-9a-f]{64})\s*$/m', $contents) && !$force) {
    echo "APP_KEY is already set. Use --force to replace it.\n";
    exit(0);
}

$key = bin2hex(random_bytes(32));

if (preg_match('/^APP_KEY=.*$/m', $contents)) {
    $contents = (string) preg_replace('/^APP_KEY=.*$/m', 'APP_KEY=' . $key, $contents, 1);
} else {
    $contents = rtrim($contents) . PHP_EOL . 'APP_KEY=' . $key . PHP_EOL;
}

if (file_put_contents($envFile, $contents, LOCK_EX) === false) {
    fwrite(STDERR, "Could not write .env\n");
    exit(1);
}

@chmod($envFile, 0600);
echo "APP_KEY written to .env\n";
