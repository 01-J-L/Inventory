<?php

declare(strict_types=1);

/*
 * Full database backup (structure, data, triggers) to storage/backups/.
 *
 *   php bin/backup.php
 *
 * Restore into an EMPTY database:
 *   phpMyAdmin -> create database -> Import -> choose the .sql file
 *   or: mysql -u root -p naturganic_pos_restore < storage/backups/<file>.sql
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this script from the command line.');
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\App;
use App\Core\Database;
use App\Services\BackupService;

App::boot();
restore_exception_handler();

try {
    \App\Core\Business::unscoped();   // both businesses
    $file = (new BackupService(Database::instance()))->run(static fn (string $m) => print($m . PHP_EOL));
    echo "Saved: {$file}" . PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . Database::safeMessage($e) . PHP_EOL);
    exit(1);
}
