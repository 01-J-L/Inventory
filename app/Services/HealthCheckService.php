<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\Env;
use Throwable;

/**
 * Verifies the server can run the system: PHP version and extensions, the
 * .env file, writable storage, Composer packages and a real round-trip to
 * MySQL/MariaDB (connect, write, read back, roll back).
 *
 * Used by the /health page and by "php bin/check.php".
 * Each check returns status pass | warn | fail; any fail means "not ready".
 */
final class HealthCheckService
{
    public const PASS = 'pass';
    public const WARN = 'warn';
    public const FAIL = 'fail';

    private const REQUIRED_EXTENSIONS = ['pdo_mysql', 'mbstring', 'json', 'session', 'fileinfo', 'openssl'];

    /** Needed by PhpSpreadsheet (Excel import/export, Phases 11 and 13). */
    private const SPREADSHEET_EXTENSIONS = ['zip', 'gd', 'xml', 'xmlreader', 'xmlwriter', 'simplexml', 'dom', 'zlib', 'iconv', 'ctype'];

    public function __construct(private ?Database $db = null)
    {
    }

    /**
     * @return array{ready: bool, checks: list<array{group: string, name: string, status: string, detail: string}>}
     */
    public function run(): array
    {
        $checks = [];
        $add = static function (string $group, string $name, string $status, string $detail) use (&$checks): void {
            $checks[] = compact('group', 'name', 'status', 'detail');
        };

        // --- PHP -----------------------------------------------------------
        $add('PHP', 'Version 8.2 or newer',
            PHP_VERSION_ID >= 80200 ? self::PASS : self::FAIL, 'Running PHP ' . PHP_VERSION);

        $missing = array_values(array_filter(self::REQUIRED_EXTENSIONS, static fn ($e) => !extension_loaded($e)));
        $add('PHP', 'Required extensions',
            $missing === [] ? self::PASS : self::FAIL,
            $missing === [] ? implode(', ', self::REQUIRED_EXTENSIONS) : 'Missing: ' . implode(', ', $missing)
                . '. Enable them in php.ini and restart Apache.');

        $missingXls = array_values(array_filter(self::SPREADSHEET_EXTENSIONS, static fn ($e) => !extension_loaded($e)));
        $add('PHP', 'Excel extensions (needed from Phase 11)',
            $missingXls === [] ? self::PASS : self::WARN,
            $missingXls === [] ? 'All present' : 'Missing: ' . implode(', ', $missingXls)
                . '. In XAMPP remove the ";" before extension=' . implode(' / extension=', $missingXls) . ' in php.ini.');

        $add('PHP', 'Display time zone',
            date_default_timezone_get() === Config::get('app.timezone') ? self::PASS : self::FAIL,
            date_default_timezone_get() . ' (now ' . now_local()->format('Y-m-d H:i') . ')');

        // --- Configuration -------------------------------------------------
        $envFile = base_path('.env');
        $add('Configuration', '.env file',
            is_file($envFile) ? self::PASS : (Env::has('DB_DATABASE') ? self::PASS : self::FAIL),
            is_file($envFile) ? 'Found' : (Env::has('DB_DATABASE') ? 'Using server environment variables' : 'Missing: copy .env.example to .env'));

        $key = (string) Config::get('app.key', '');
        $add('Configuration', 'APP_KEY',
            preg_match('/^[0-9a-f]{64}$/', $key) ? self::PASS : self::WARN,
            preg_match('/^[0-9a-f]{64}$/', $key) ? 'Set' : 'Not set. Run: php bin/keygen.php (required before Phase 3)');

        $production = Config::get('app.env') === 'production';
        $debug = (bool) Config::get('app.debug');
        $add('Configuration', 'Debug mode',
            ($production && $debug) ? self::FAIL : self::PASS,
            ($debug ? 'On' : 'Off') . ' (APP_ENV=' . Config::get('app.env') . ')'
                . (($production && $debug) ? '. APP_DEBUG must be false in production.' : ''));

        if ($production) {
            $secure = (bool) Config::get('app.force_https') && (bool) Config::get('session.secure');
            $add('Configuration', 'HTTPS enforced',
                $secure ? self::PASS : self::WARN,
                $secure ? 'APP_FORCE_HTTPS and SESSION_SECURE are on' : 'Set APP_FORCE_HTTPS=true and SESSION_SECURE=true');
        }

        // --- Storage -------------------------------------------------------
        foreach (['logs', 'sessions', 'private_uploads', 'exports', 'cache'] as $dir) {
            $path = storage_path($dir);
            $ok = is_dir($path) && is_writable($path);
            $add('Storage', "storage/{$dir} writable",
                $ok ? self::PASS : self::FAIL,
                $ok ? 'Writable' : 'Create the folder and give the web server write permission');
        }

        $publicLeak = is_dir(base_path('public/uploads'));
        $add('Storage', 'No upload folder inside public/',
            $publicLeak ? self::WARN : self::PASS,
            $publicLeak ? 'public/uploads exists: files there can be downloaded without login' : 'Uploads stay in storage/');

        // --- Composer --------------------------------------------------------
        $vendor = is_file(base_path('vendor/autoload.php'));
        $add('Composer', 'vendor/ installed',
            $vendor ? self::PASS : self::WARN,
            $vendor ? 'Found' : 'Run: composer install (installs PhpSpreadsheet)');

        $xls = class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class);
        $zip = class_exists(\ZipArchive::class);
        $add('Composer', 'PhpSpreadsheet',
            $xls ? self::PASS : ($zip ? self::WARN : self::FAIL),
            $xls ? 'Loaded (used for Excel import and export)'
                : ($zip ? 'Not installed: Excel import and export use the built-in reader and writer. Run composer install to use PhpSpreadsheet.'
                    : 'Not installed and the zip extension is off: Excel import and export cannot work. Enable extension=zip or run composer install.'));

        // --- Database --------------------------------------------------------
        $this->checkDatabase($add);

        $ready = !in_array(self::FAIL, array_column($checks, 'status'), true);
        return ['ready' => $ready, 'checks' => $checks];
    }

    /** Phase 2: schema, seed data and first Admin. @param callable(string, string, string, string): void $add */
    private function checkSchema(Database $db, callable $add): void
    {
        try {
            $hasTracking = (int) $db->fetchValue(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'schema_migrations'"
            ) === 1;
            if (!$hasTracking) {
                $add('Schema', 'Tables created', self::FAIL, 'No tables yet. Run: php bin/migrate.php --seed (or import database/schema.sql and seed.sql in phpMyAdmin)');
                return;
            }
            $pending = (new MigrationService($db))->pending();
            $add('Schema', 'Migrations up to date',
                $pending === [] ? self::PASS : self::FAIL,
                $pending === [] ? 'All applied' : 'Pending: ' . implode(', ', $pending) . '. Run: php bin/migrate.php');
            if ($pending !== []) {
                return;
            }

            $triggers = (int) $db->fetchValue('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()');
            $add('Schema', 'Integrity triggers', $triggers >= 36 ? self::PASS : self::FAIL,
                "{$triggers} installed" . ($triggers >= 36 ? '' : ' (expected 36). Re-import schema.sql; the DB user may lack the TRIGGER privilege.'));

            $roles = (int) $db->fetchValue('SELECT COUNT(*) FROM roles');
            $grants = (int) $db->fetchValue('SELECT COUNT(*) FROM role_permissions');
            $add('Schema', 'Roles and permissions seeded', ($roles === 4 && $grants > 0) ? self::PASS : self::FAIL,
                "{$roles} roles, {$grants} grants" . ($roles === 4 ? '' : '. Run: php bin/seed.php'));

            $admins = (int) $db->fetchValue(
                "SELECT COUNT(*) FROM users u JOIN roles r ON r.id = u.role_id WHERE r.code = 'admin' AND u.is_active = 1"
            );
            $add('Schema', 'Admin account', $admins > 0 ? self::PASS : self::WARN,
                $admins > 0 ? "{$admins} active Admin(s)" : 'None yet. Run: php bin/install.php');

            $draft = (int) $db->fetchValue("SELECT COUNT(*) FROM products WHERE status = 'draft'");
            $add('Schema', 'Products ready to sell', $draft === 0 ? self::PASS : self::WARN,
                $draft === 0 ? 'All products priced' : "{$draft} product(s) still need cost, price and unit (Q5)");

            // Phase 14: stored totals agree with the records they summarise.
            foreach ((new IntegrityService($db))->run() as $c) {
                $add('Data consistency', $c['label'], $c['ok'] ? self::PASS : self::FAIL, $c['detail']);
            }
        } catch (Throwable $e) {
            $add('Schema', 'Schema check', self::FAIL, Database::safeMessage($e));
        }
    }

    /** @param callable(string, string, string, string): void $add */
    private function checkDatabase(callable $add): void
    {
        try {
            $db = $this->db ?? Database::instance();
            $info = $db->serverInfo();
        } catch (Throwable $e) {
            $add('Database', 'Connection', self::FAIL, Database::safeMessage($e->getPrevious() ?? $e)
                . '. Check that MySQL is started and the DB_* values in .env are correct.');
            return;
        }

        $add('Database', 'Connection', self::PASS,
            ($info['is_mariadb'] ? 'MariaDB ' : 'MySQL ') . $info['version'] . ', database "' . $info['db'] . '"');

        $version = (string) $info['version'];
        preg_match('/^(\d+)\.(\d+)\.(\d+)/', $version, $m);
        $v = sprintf('%03d%03d%03d', (int) ($m[1] ?? 0), (int) ($m[2] ?? 0), (int) ($m[3] ?? 0));
        if ($info['is_mariadb']) {
            $status = $v >= '010004000' ? self::PASS : self::FAIL;
            $detail = $status === self::PASS ? 'Supported' : 'Requires MariaDB 10.4 or newer';
        } elseif ($v >= '008000016') {
            [$status, $detail] = [self::PASS, 'Supported'];
        } elseif ($v >= '005007000') {
            [$status, $detail] = [self::WARN, 'Runs, but MySQL before 8.0.16 does not enforce CHECK constraints. Upgrade recommended.'];
        } else {
            [$status, $detail] = [self::FAIL, 'Requires MySQL 8.0.16+ or MariaDB 10.4+'];
        }
        $add('Database', 'Server version', $status, $detail);

        $add('Database', 'InnoDB engine', $info['innodb'] ? self::PASS : self::FAIL,
            $info['innodb'] ? 'Available (transactions, foreign keys, row locks)' : 'InnoDB is required');

        $add('Database', 'Character set',
            $info['charset'] === 'utf8mb4' ? self::PASS : self::FAIL,
            $info['charset'] . ' / ' . $info['collation']);

        $add('Database', 'Session time zone',
            in_array($info['tz'], ['+00:00', 'UTC'], true) ? self::PASS : self::FAIL, (string) $info['tz'] . ' (all timestamps stored in UTC)');

        $drift = abs(strtotime((string) $info['utc_now'] . ' UTC') - time());
        $add('Database', 'Clock agreement (PHP vs DB)',
            $drift <= 60 ? self::PASS : self::WARN, "Difference: {$drift} s");

        $this->checkSchema($db, $add);

        // Round trip: temporary table, Unicode write and read, then a rollback.
        try {
            $db->query('CREATE TEMPORARY TABLE _ngc_health (id INT AUTO_INCREMENT PRIMARY KEY, label VARCHAR(50) NOT NULL, amount DECIMAL(14,2) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $sample = '₱ Peña 🌿';
            $id = $db->insert('_ngc_health', ['label' => $sample, 'amount' => '377278.58']);
            $row = $db->fetch('SELECT label, amount FROM _ngc_health WHERE id = ?', [$id]);
            $unicodeOk = ($row['label'] ?? null) === $sample && (string) ($row['amount'] ?? '') === '377278.58';
            $add('Database', 'Write and read back (₱, ñ, emoji, decimals)',
                $unicodeOk ? self::PASS : self::FAIL, $unicodeOk ? 'Exact match' : 'Value changed on the way back');

            try {
                $db->transaction(function (Database $tx): void {
                    $tx->insert('_ngc_health', ['label' => 'rollback-test', 'amount' => '1.00']);
                    throw new \RuntimeException('forced rollback');
                });
            } catch (\RuntimeException) {
                // expected
            }
            $left = (int) $db->fetchValue("SELECT COUNT(*) FROM _ngc_health WHERE label = 'rollback-test'");
            $add('Database', 'Transaction rollback', $left === 0 ? self::PASS : self::FAIL,
                $left === 0 ? 'A failed transaction left no data behind' : 'Rolled-back row is still present');

            $db->query('DROP TEMPORARY TABLE IF EXISTS _ngc_health');
        } catch (Throwable $e) {
            $add('Database', 'Write test', self::WARN,
                'Could not create a temporary table: ' . Database::safeMessage($e)
                . '. Grant the DB user CREATE TEMPORARY TABLES, or check privileges.');
        }
    }
}
