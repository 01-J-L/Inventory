<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Config;
use App\Core\Database;
use App\Services\MigrationService;
use App\Services\SeederService;
use App\Services\SettingsService;
use RuntimeException;
use Throwable;

/**
 * The separate, disposable test database (DB_TEST_DATABASE, default
 * "<DB_DATABASE>_test"; the name must end in "_test").
 * Rebuilt from the migrations once per test run; tests then work inside a
 * transaction that is rolled back.
 */
final class TestDatabase
{
    private static ?Database $db = null;

    private static ?string $unavailable = null;

    public static function get(): Database
    {
        if (self::$db !== null) {
            return self::$db;
        }
        if (self::$unavailable !== null) {
            throw new SkippedTest(self::$unavailable);
        }

        $config = Config::get('database');
        $name = (string) (env('DB_TEST_DATABASE') ?: $config['database'] . '_test');
        if (!str_ends_with($name, '_test')) {
            throw new RuntimeException("Refusing to rebuild '{$name}': the test database name must end in _test.");
        }

        $db = new Database(['database' => $name] + $config);
        try {
            $db->fetchValue('SELECT 1');
        } catch (Throwable $e) {
            self::$unavailable = "test database '{$name}' not reachable: " . Database::safeMessage($e);
            throw new SkippedTest(self::$unavailable);
        }

        $migrations = new MigrationService($db);
        $migrations->dropAll($name);
        $migrations->migrate();
        (new SeederService($db))->seed();

        SettingsService::useDatabase($db);
        return self::$db = $db;
    }
}
