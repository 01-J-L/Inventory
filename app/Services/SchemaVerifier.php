<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\SqlFile;

/**
 * Compares the live database with what the migration files define:
 * every table, every column (and its basic type), every trigger, and which
 * migrations are recorded as applied.
 *
 *   php bin/verify-schema.php       (also on the System check page)
 *
 * The expected structure is read from database/migrations/*.sql, so this
 * check can never drift from the schema it verifies. Read-only: it never
 * changes the database.
 */
final class SchemaVerifier
{
    private const TYPES = 'TINYINT|SMALLINT|MEDIUMINT|BIGINT|INT|DECIMAL|VARCHAR|CHAR|TINYTEXT|MEDIUMTEXT|LONGTEXT|TEXT|DATETIME|DATE|TIMESTAMP|ENUM|JSON|BOOLEAN|BLOB|VARBINARY|BINARY';

    /** Types that the server may report differently (MariaDB stores JSON as LONGTEXT, BOOLEAN is TINYINT). */
    private const SAME_TYPE = ['json' => ['json', 'longtext'], 'boolean' => ['tinyint']];

    public function __construct(private Database $db, private ?string $migrationsDir = null)
    {
        $this->migrationsDir ??= base_path('database/migrations');
    }

    /**
     * @return array{tables: array<string, array<string, string>>, triggers: list<string>, migrations: list<string>}
     *         tables: table => [column => base type (lower case)]
     */
    public function expected(): array
    {
        $tables = [];
        $triggers = [];
        $files = glob($this->migrationsDir . '/*.sql') ?: [];
        sort($files, SORT_STRING);
        $migrations = array_map(static fn ($f) => basename($f, '.sql'), $files);
        foreach ($files as $file) {
            foreach (SqlFile::statementsFromFile($file) as $sql) {
                if (preg_match('/^\s*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?\s*\((.*)\)[^)]*$/is', $sql, $m)) {
                    foreach (preg_split('/\R/', $m[2]) as $line) {
                        if (preg_match('/^\s*`?(\w+)`?\s+(' . self::TYPES . ')\b/i', $line, $c)
                            && !in_array(strtoupper($c[1]), ['PRIMARY', 'KEY', 'UNIQUE', 'CONSTRAINT', 'INDEX', 'FOREIGN', 'CHECK'], true)) {
                            $tables[$m[1]][$c[1]] = strtolower($c[2]);
                        }
                    }
                }
                // ALTER TABLE ... ADD COLUMN: a plain ALTER statement, or one built inside a guarded
                // (prepared) statement string, where quotes are doubled ('').
                $alters = preg_match('/^\s*ALTER\s+TABLE\b/i', $sql) ? [$sql] : [];
                if (preg_match_all("/'((?:[^']|'')*ALTER\\s+TABLE(?:[^']|'')*)'/is", $sql, $quoted)) {
                    foreach ($quoted[1] as $q) {
                        $alters[] = str_replace("''", "'", $q);
                    }
                }
                foreach ($alters as $alter) {
                    if (preg_match('/ALTER\s+TABLE\s+`?(\w+)`?/i', $alter, $tm)
                        && preg_match_all('/ADD\s+COLUMN\s+`?(\w+)`?\s+(' . self::TYPES . ')\b/i', $alter, $cols, PREG_SET_ORDER)) {
                        foreach ($cols as $c) {
                            $tables[$tm[1]][$c[1]] = strtolower($c[2]);
                        }
                    }
                }
                if (preg_match('/^\s*CREATE\s+TRIGGER\s+`?(\w+)`?/i', $sql, $t)) {
                    $triggers[] = $t[1];
                }
            }
        }
        $tables['schema_migrations'] = ['migration' => 'varchar', 'applied_at' => 'datetime'];
        ksort($tables);
        return ['tables' => $tables, 'triggers' => array_values(array_unique($triggers)), 'migrations' => $migrations];
    }

    /**
     * @return array{ok: bool, database: string, server: string, pending: list<string>, unknown_applied: list<string>,
     *               missing_tables: list<string>, missing_columns: list<string>, type_mismatches: list<string>,
     *               missing_triggers: list<string>, expected_counts: array{tables: int, columns: int, triggers: int}}
     */
    public function verify(): array
    {
        $exp = $this->expected();
        $actualCols = [];
        foreach ($this->db->fetchAll(
            'SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
        ) as $r) {
            $actualCols[$r['TABLE_NAME']][$r['COLUMN_NAME']] = strtolower((string) $r['DATA_TYPE']);
        }
        $actualTriggers = array_column($this->db->fetchAll(
            'SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()'
        ), 'TRIGGER_NAME');
        $applied = isset($actualCols['schema_migrations'])
            ? array_column($this->db->fetchAll('SELECT migration FROM schema_migrations'), 'migration') : [];

        $missingTables = $missingColumns = $mismatch = [];
        foreach ($exp['tables'] as $table => $cols) {
            if (!isset($actualCols[$table])) {
                $missingTables[] = $table;
                continue;
            }
            foreach ($cols as $col => $type) {
                if (!isset($actualCols[$table][$col])) {
                    $missingColumns[] = "{$table}.{$col}";
                } elseif (!in_array($actualCols[$table][$col], self::SAME_TYPE[$type] ?? [$type], true)) {
                    $mismatch[] = "{$table}.{$col}: expected {$type}, found {$actualCols[$table][$col]}";
                }
            }
        }
        $missingTriggers = array_values(array_diff($exp['triggers'], $actualTriggers));
        $pending = array_values(array_diff($exp['migrations'], $applied));
        $unknown = array_values(array_diff($applied, $exp['migrations']));
        sort($missingTables);

        return [
            'ok' => $missingTables === [] && $missingColumns === [] && $mismatch === [] && $missingTriggers === [] && $pending === [],
            'database' => (string) $this->db->fetchValue('SELECT DATABASE()'),
            'server' => (string) $this->db->fetchValue('SELECT VERSION()'),
            'pending' => $pending,
            'unknown_applied' => $unknown,
            'missing_tables' => $missingTables,
            'missing_columns' => $missingColumns,
            'type_mismatches' => $mismatch,
            'missing_triggers' => $missingTriggers,
            'expected_counts' => ['tables' => count($exp['tables']), 'columns' => array_sum(array_map('count', $exp['tables'])), 'triggers' => count($exp['triggers'])],
        ];
    }
}
