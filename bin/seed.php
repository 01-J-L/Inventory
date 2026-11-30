<?php

declare(strict_types=1);

/*
 * Seed data.
 *
 *   php bin/seed.php            roles, permissions, settings and the workbook
 *                               master data (safe to run again)
 *   php bin/seed.php --sample   also load the clearly-marked SAMPLE data
 *                               (development only; needs an Admin first)
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this script from the command line.');
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\App;
use App\Core\Database;
use App\Services\SeederService;

App::boot();
restore_exception_handler();

$say = static function (string $msg): void {
    echo $msg . PHP_EOL;
};

try {
    $seeder = new SeederService(Database::instance());
    $seeder->seed($say);
    if (in_array('--sample', $argv, true)) {
        $seeder->seedSample($say);
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, PHP_EOL . 'ERROR: ' . Database::safeMessage($e) . PHP_EOL);
    exit(1);
}
