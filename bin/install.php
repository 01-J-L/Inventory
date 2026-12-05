<?php

declare(strict_types=1);

/*
 * First-time setup: creates the first Admin account.
 *
 *   php bin/install.php
 *   php bin/install.php --name="Juan Dela Cruz" --username=jdelacruz --email=juan@example.com --password=Secret123
 *
 * Pressing Enter accepts the defaults: username "admin" and a random one-time
 * password (shown once). The password must be changed at the first sign-in.
 * The password can be changed after signing in (My account > Change password).
 * Runs only while no active Admin exists.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this script from the command line.');
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\App;
use App\Core\Database;
use App\Services\AdminSetupService;
use App\Services\MigrationService;

App::boot();
restore_exception_handler();

$options = getopt('', ['name:', 'username:', 'email:', 'password:']);

$ask = static function (string $label, ?string $given, string $default): string {
    if ($given !== null && $given !== '') {
        return trim($given);
    }
    echo $label . ' [' . $default . ']: ';
    $line = fgets(STDIN);
    $value = $line === false ? '' : trim($line);
    return $value !== '' ? $value : $default;
};

try {
    $db = Database::instance();

    if ((new MigrationService($db))->pending() !== []) {
        fwrite(STDERR, "The database is not ready. Run first:\n  php bin/migrate.php --seed\n");
        exit(1);
    }

    $setup = new AdminSetupService($db);
    if ($setup->activeAdminExists()) {
        echo "An active Admin already exists. Sign in and create other users from User Management.\n";
        exit(0);
    }

    echo "Create the first Admin account for Naturganic Corpo POS\n";
    echo "--------------------------------------------------------\n";
    echo "Press Enter to accept the default shown in brackets.\n\n";
    $name = $ask('Full name', $options['name'] ?? null, 'Administrator');
    $username = $ask('Username (letters, numbers, - and _)', $options['username'] ?? null, 'admin');
    $email = $ask('Email', $options['email'] ?? null, 'admin@naturganic.local');
    // No well-known default password (security audit 2026-12): unless --password= is given,
    // a random one-time password is generated and shown once. Either way the Admin must
    // replace it at the first sign-in (on /adminlogin).
    $password = (string) ($options['password'] ?? '');
    $result = $setup->createFirstAdmin($name, $username, $email, $password !== '' ? $password : null, true);

    echo PHP_EOL;
    echo "Admin account created.\n\n";
    echo "  Full name:  {$name}\n";
    echo "  Username:   {$result['username']}\n";
    echo "  Password:   {$result['password']}\n\n";
    echo "Sign in at /adminlogin with this one-time password. You will be asked to choose your own password straight away.\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, PHP_EOL . 'ERROR: ' . Database::safeMessage($e) . PHP_EOL);
    exit(1);
}
