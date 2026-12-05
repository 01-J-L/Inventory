<?php

declare(strict_types=1);

/*
 * Database migrations.
 *
 *   php bin/migrate.php                 apply pending migrations
 *   php bin/migrate.php --status        list applied and pending migrations
 *   php bin/migrate.php --seed          migrate, then run the seeders
 *   php bin/migrate.php --fresh --yes   DROP ALL TABLES, migrate and seed again
 *                                       (refused when APP_ENV=production)
 *   php bin/migrate.php --no-backup     skip the automatic backup (NOT recommended)
 *
 * Before applying migrations to a database that already holds data, a full
 * backup is written to storage/backups/ (bin/backup.php). If the backup
 * fails, nothing is migrated.
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this script from the command line.');
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\App;
use App\Core\Config;
use App\Core\Database;
use App\Services\MigrationService;
use App\Services\SeederService;

App::boot();
restore_exception_handler();

$args = array_slice($argv, 1);
$has = static fn (string $flag): bool => in_array($flag, $args, true);
$say = static function (string $msg): void {
    echo $msg . PHP_EOL;
};

try {
    $db = Database::instance();
    $migrations = new MigrationService($db);
    $dbName = (string) $db->fetchValue('SELECT DATABASE()');
    $say("Database: {$dbName}");

    if ($has('--status')) {
        $applied = $migrations->applied();
        foreach ($migrations->available() as $name) {
            $say((in_array($name, $applied, true) ? '  [applied] ' : '  [pending] ') . $name);
        }
        exit(0);
    }

    if ($has('--fresh')) {
        if (Config::get('app.env') === 'production') {
            fwrite(STDERR, "--fresh is refused when APP_ENV=production.\n");
            exit(1);
        }
        if (!$has('--yes')) {
            fwrite(STDERR, "--fresh deletes every table and all data in '{$dbName}'. Add --yes to confirm.\n");
            exit(1);
        }
        $migrations->dropAll($dbName);
        $say("Dropped all tables in {$dbName}.");
    }

    $pending = $migrations->pending();
    $hasData = (int) $db->fetchValue(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'"
    ) > 0 && (int) $db->fetchValue('SELECT COUNT(*) FROM users') > 0;
    if ($pending !== [] && $hasData && !$has('--no-backup') && !$has('--fresh')) {
        $say('Backing up before applying ' . count($pending) . ' migration(s)...');
        $file = (new \App\Services\BackupService($db))->run($say);
        $say("Backup saved: {$file}");
    }

    $applied = $migrations->migrate($say);
    $say($applied === [] ? 'Nothing to migrate: the schema is up to date.' : 'Applied ' . count($applied) . ' migration(s).');

    if ($has('--seed') || $has('--fresh')) {
        (new SeederService($db))->seed($say);
    }

    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, PHP_EOL . 'ERROR: ' . Database::safeMessage($e) . PHP_EOL);
    exit(1);
}
