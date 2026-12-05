<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\SqlFile;
use RuntimeException;
use Throwable;

/**
 * Applies database/migrations/*.sql in file-name order and records each one
 * in schema_migrations, so every migration runs exactly once per database.
 *
 * Note: MySQL commits DDL (CREATE/ALTER) immediately, so a migration that
 * fails half-way cannot be rolled back automatically. The failing statement
 * is reported with its number; fix it, then use --fresh on a development
 * database, or repair by hand in production (always back up first).
 */
final class MigrationService
{
    private string $migrationsDir;

    public function __construct(private Database $db, ?string $migrationsDir = null)
    {
        $this->migrationsDir = $migrationsDir ?? base_path('database/migrations');
    }

    public function ensureTrackingTable(): void
    {
        $this->db->query(self::trackingTableSql());
    }

    public static function trackingTableSql(): string
    {
        return 'CREATE TABLE IF NOT EXISTS schema_migrations (
            migration   VARCHAR(190) NOT NULL,
            applied_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (migration)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT=\'Which migration files have been applied to this database.\'';
    }

    /** @return list<string> migration names (file names without .sql), sorted */
    public function available(): array
    {
        $files = glob($this->migrationsDir . '/*.sql') ?: [];
        $names = array_map(static fn ($f) => basename($f, '.sql'), $files);
        sort($names, SORT_STRING);
        return $names;
    }

    /** @return list<string> */
    public function applied(): array
    {
        $this->ensureTrackingTable();
        return array_column($this->db->fetchAll('SELECT migration FROM schema_migrations ORDER BY migration'), 'migration');
    }

    /** @return list<string> */
    public function pending(): array
    {
        return array_values(array_diff($this->available(), $this->applied()));
    }

    /**
     * @param callable(string): void|null $log
     * @return list<string> names applied in this run
     */
    public function migrate(?callable $log = null): array
    {
        $log ??= static fn (string $m) => null;
        $done = [];
        // Migrations work on every business at once (migration 0012 tags rows
        // explicitly), then the request's business is restored.
        $previous = \App\Core\Business::id();
        \App\Core\Business::unscoped();
        try {
            $done = $this->applyPending($log);
            if ($this->hasBusinessViews()) {
                $this->refreshBusinessViews();
            }
        } finally {
            $previous === null ? \App\Core\Business::unscoped() : \App\Core\Business::use($previous);
        }
        return $done;
    }

    /** True once migration 0012 created the business function and views. */
    public function hasBusinessViews(): bool
    {
        return (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = 'ngc_business'"
        ) > 0;
    }

    /**
     * Recreates the business views. A view's column list is fixed when it is
     * created, so after any ALTER of a <table>_all the view must be rebuilt;
     * migrate() does this every time.
     */
    public function refreshBusinessViews(): void
    {
        foreach (\App\Core\Business::viewStatements() as $sql) {
            $this->db->pdo()->exec($sql);
        }
    }

    /** @param callable(string): void $log @return list<string> */
    private function applyPending(callable $log): array
    {
        $done = [];
        foreach ($this->pending() as $name) {
            $statements = SqlFile::statementsFromFile($this->migrationsDir . '/' . $name . '.sql');
            $log("Applying {$name} (" . count($statements) . ' statements)');

            foreach ($statements as $n => $sql) {
                try {
                    $this->db->pdo()->exec($sql);
                } catch (Throwable $e) {
                    throw new RuntimeException(sprintf(
                        "Migration %s failed at statement %d: %s\n--- statement ---\n%s",
                        $name,
                        $n + 1,
                        Database::safeMessage($e),
                        mb_substr($sql, 0, 600)
                    ), 0, $e);
                }
            }

            $this->db->execute('INSERT INTO schema_migrations (migration) VALUES (?)', [$name]);
            $done[] = $name;
        }

        return $done;
    }

    /**
     * Drops every table and trigger in the current database.
     * Refused unless $confirmDatabaseName equals the connected database name,
     * so it can never run against the wrong database by accident.
     */
    public function dropAll(string $confirmDatabaseName): void
    {
        $current = (string) $this->db->fetchValue('SELECT DATABASE()');
        if ($current === '' || $current !== $confirmDatabaseName) {
            throw new RuntimeException("Refusing to drop tables: confirmation '{$confirmDatabaseName}' does not match connected database '{$current}'.");
        }

        $tables = array_column($this->db->fetchAll(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
        ), 'TABLE_NAME');
        $views = array_column($this->db->fetchAll(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'VIEW'"
        ), 'TABLE_NAME');

        $pdo = $this->db->pdo();
        foreach ($views as $view) {
            $pdo->exec('DROP VIEW IF EXISTS ' . Database::identifier($view));
        }
        $pdo->exec('DROP FUNCTION IF EXISTS ngc_business');
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($tables as $table) {
                $pdo->exec('DROP TABLE IF EXISTS ' . Database::identifier($table)); // drops its triggers too
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /** Runs a seed or data file (same splitting rules as migrations). */
    public function runSqlFile(string $path): int
    {
        $statements = SqlFile::statementsFromFile($path);
        foreach ($statements as $n => $sql) {
            try {
                $this->db->pdo()->exec($sql);
            } catch (Throwable $e) {
                throw new RuntimeException(sprintf(
                    "%s failed at statement %d: %s\n--- statement ---\n%s",
                    basename($path),
                    $n + 1,
                    Database::safeMessage($e),
                    mb_substr($sql, 0, 600)
                ), 0, $e);
            }
        }
        return count($statements);
    }
}
