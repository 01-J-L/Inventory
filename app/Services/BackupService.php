<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use RuntimeException;

/**
 * Logical backup of the whole database to one .sql file, in pure PHP (no
 * mysqldump needed, so it works on XAMPP and Laragon out of the box).
 *
 * The file recreates every table, every row and every trigger. Restore it
 * into an EMPTY database (phpMyAdmin Import tab, or the mysql client).
 * Rows are read in one consistent snapshot (REPEATABLE READ transaction),
 * so a backup taken while the shop is selling is still self-consistent.
 *
 * Files go to storage/backups/ (outside the web root, git-ignored).
 */
final class BackupService
{
    public function __construct(private Database $db, private ?string $dir = null)
    {
        $this->dir ??= base_path('storage/backups');
    }

    /** @return string path of the file written */
    public function run(?callable $log = null): string
    {
        $log ??= static fn (string $m) => null;
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0770, true) && !is_dir($this->dir)) {
            throw new RuntimeException("Cannot create the backup folder {$this->dir}.");
        }
        $dbName = (string) $this->db->fetchValue('SELECT DATABASE()');
        $file = $this->dir . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $dbName) . '-' . gmdate('Ymd-His') . 'Z.sql';
        $fh = fopen($file, 'xb');
        if ($fh === false) {
            throw new RuntimeException("Cannot write {$file}.");
        }
        $pdo = $this->db->pdo();
        $w = static function (string $s) use ($fh): void {
            fwrite($fh, $s);
        };

        try {
            $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

            $w("-- Naturganic POS backup of `{$dbName}`, " . gmdate('Y-m-d H:i:s') . " UTC\n");
            $w("-- Restore into an EMPTY database. Contains structure, data and triggers.\n\n");
            $w("SET NAMES utf8mb4;\nSET time_zone = '+00:00';\nSET FOREIGN_KEY_CHECKS = 0;\nSET UNIQUE_CHECKS = 0;\n");
            $w("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO,NO_ENGINE_SUBSTITUTION';\n\n");

            $tables = array_column($this->db->fetchAll(
                "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME"
            ), 'TABLE_NAME');

            $rowsTotal = 0;
            foreach ($tables as $table) {
                $q = Database::identifier($table);
                $create = $this->db->fetch("SHOW CREATE TABLE {$q}");
                $w("-- ---- {$table}\nDROP TABLE IF EXISTS {$q};\n" . ($create['Create Table'] ?? array_values($create ?? [])[1]) . ";\n\n");

                // Generated columns cannot be inserted: list the real columns only.
                $cols = array_column($this->db->fetchAll(
                    "SELECT COLUMN_NAME FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND (EXTRA NOT LIKE '%GENERATED%' AND EXTRA NOT LIKE '%VIRTUAL%' AND EXTRA NOT LIKE '%STORED%')
                      ORDER BY ORDINAL_POSITION", [$table]
                ), 'COLUMN_NAME');
                if ($cols === []) {
                    continue;
                }
                $colList = implode(', ', array_map([Database::class, 'identifier'], $cols));
                $stmt = $pdo->query("SELECT {$colList} FROM {$q}");
                $batch = [];
                $n = 0;
                while (($row = $stmt->fetch(\PDO::FETCH_NUM)) !== false) {
                    $batch[] = '(' . implode(', ', array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $row)) . ')';
                    $n++;
                    if (count($batch) === 200) {
                        $w("INSERT INTO {$q} ({$colList}) VALUES\n" . implode(",\n", $batch) . ";\n");
                        $batch = [];
                    }
                }
                if ($batch !== []) {
                    $w("INSERT INTO {$q} ({$colList}) VALUES\n" . implode(",\n", $batch) . ";\n");
                }
                $w("\n");
                $rowsTotal += $n;
                $log("  {$table}: {$n} rows");
            }

            // Triggers last, so the restore's INSERTs are not blocked by them.
            $triggers = array_column($this->db->fetchAll(
                'SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY EVENT_OBJECT_TABLE, ACTION_TIMING, TRIGGER_NAME'
            ), 'TRIGGER_NAME');
            $w("DELIMITER $$\n");
            foreach ($triggers as $t) {
                $row = $this->db->fetch('SHOW CREATE TRIGGER ' . Database::identifier($t));
                $sql = (string) ($row['SQL Original Statement'] ?? '');
                $sql = (string) preg_replace('/^CREATE\s+DEFINER\s*=\s*\S+\s+TRIGGER/i', 'CREATE TRIGGER', $sql);   // portable across users
                $w("DROP TRIGGER IF EXISTS " . Database::identifier($t) . "$$\n{$sql}$$\n");
            }
            // MAIN / KMB business function and views (migration 0012).
            $hasFn = (int) $this->db->fetchValue("SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = 'ngc_business'") > 0;
            if ($hasFn) {
                $w("DROP FUNCTION IF EXISTS ngc_business$$\nCREATE FUNCTION ngc_business() RETURNS SMALLINT UNSIGNED DETERMINISTIC NO SQL SQL SECURITY INVOKER\nBEGIN\n    RETURN @ngc_business_id;\nEND$$\n");
            }
            $w("DELIMITER ;\n\n");
            if ($hasFn) {
                foreach (\App\Core\Business::viewStatements() as $view) {
                    $w($view . ";\n");
                }
            }
            $w("\nSET FOREIGN_KEY_CHECKS = 1;\nSET UNIQUE_CHECKS = 1;\n-- End of backup: " . count($tables) . " tables, {$rowsTotal} rows, " . count($triggers) . " triggers.\n");
            $pdo->exec('COMMIT');
            $log('Backup written: ' . count($tables) . " tables, {$rowsTotal} rows, " . count($triggers) . ' triggers.');
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            } else {
                try { $pdo->exec('ROLLBACK'); } catch (\Throwable) {}
            }
            fclose($fh);
            @unlink($file);
            throw new RuntimeException('Backup failed: ' . Database::safeMessage($e), 0, $e);
        }
        fclose($fh);
        @chmod($file, 0640);
        return $file;
    }
}
