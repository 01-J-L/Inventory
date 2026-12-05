<?php

declare(strict_types=1);

/*
 * Checks that the database has every table, column and trigger the
 * migrations define, and that every migration is applied. Read-only.
 *
 *   php bin/verify-schema.php
 *
 * WAMP:  C:\wamp64\bin\php\php8.x.x\php.exe bin\verify-schema.php
 * Exit code 0 = up to date, 1 = something is missing (run: php bin/migrate.php).
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this script from the command line.');
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\App;
use App\Core\Database;
use App\Services\SchemaVerifier;

App::boot();
restore_exception_handler();

try {
    $r = (new SchemaVerifier(Database::instance()))->verify();
} catch (Throwable $e) {
    fwrite(STDERR, 'Cannot read the database: ' . Database::safeMessage($e) . "\nCheck DB_* in .env and that MySQL is running.\n");
    exit(1);
}

$c = $r['expected_counts'];
echo "Database {$r['database']} on {$r['server']}\n";
echo "Expected from the migrations: {$c['tables']} tables, {$c['columns']} columns, {$c['triggers']} triggers\n\n";
$sections = [
    'Migrations not applied' => $r['pending'],
    'Missing tables' => $r['missing_tables'],
    'Missing columns' => $r['missing_columns'],
    'Columns with an unexpected type' => $r['type_mismatches'],
    'Missing triggers' => $r['missing_triggers'],
];
foreach ($sections as $title => $items) {
    printf("[%s] %s%s\n", $items === [] ? ' OK ' : 'FAIL', $title, $items === [] ? ': none' : ' (' . count($items) . '):');
    foreach (array_slice($items, 0, 40) as $i) {
        echo "       - {$i}\n";
    }
}
if ($r['unknown_applied'] !== []) {
    echo "[WARN] Recorded as applied but no file found (older or newer code?): " . implode(', ', $r['unknown_applied']) . "\n";
}
echo "\n" . ($r['ok']
    ? "UP TO DATE: the database matches the application.\n"
    : "NOT UP TO DATE. Back up the database, then run: php bin/migrate.php  (safe to run again if interrupted)\n");
exit($r['ok'] ? 0 : 1);
