<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use RuntimeException;

/**
 * Loads the seed files in database/seeders:
 *
 *   01_roles_permissions.sql   generated from config/permissions.php
 *   02_system_settings.sql     default settings
 *   03_workbook_master_data.sql  the 13 products and 4 distributors from the workbook
 *   sample_data.sql            development only; never in production
 *
 * Every numbered seeder is idempotent, so running it again is safe.
 */
final class SeederService
{
    private string $dir;

    public function __construct(private Database $db, ?string $seedersDir = null)
    {
        $this->dir = $seedersDir ?? base_path('database/seeders');
    }

    /** @return list<string> file names of the numbered seeders, in order */
    public function seedFiles(): array
    {
        $files = array_map('basename', glob($this->dir . '/[0-9][0-9]_*.sql') ?: []);
        sort($files, SORT_STRING);
        return $files;
    }

    /**
     * @param callable(string): void|null $log
     * @return list<string> files run
     */
    public function seed(?callable $log = null): array
    {
        $log ??= static fn (string $m) => null;
        $runner = new MigrationService($this->db);

        if ((new MigrationService($this->db))->pending() !== []) {
            throw new RuntimeException('Run the migrations first: php bin/migrate.php');
        }

        // Keep the generated permission seeder in step with config/permissions.php.
        $generated = self::rolesPermissionsSql(Config::get('permissions', []));
        $target = $this->dir . '/01_roles_permissions.sql';
        if (!is_file($target) || file_get_contents($target) !== $generated) {
            throw new RuntimeException(
                '01_roles_permissions.sql is out of date with config/permissions.php. Run: php bin/build-schema.php'
            );
        }

        $done = [];
        // The workbook's products, distributors and account belong to MAIN.
        $previous = \App\Core\Business::id();
        \App\Core\Business::use(\App\Core\Business::MAIN);
        try {
            $done = $this->seedAll($runner, $log);
        } finally {
            $previous === null ? \App\Core\Business::unscoped() : \App\Core\Business::use($previous);
        }
        return $done;
    }

    /** @param callable(string): void $log @return list<string> */
    private function seedAll(MigrationService $runner, callable $log): array
    {
        $done = [];
        foreach ($this->seedFiles() as $file) {
            if ($file === '01_roles_permissions.sql') {
                $change = $this->syncPermissions();
                $log("Seeded {$file}" . ($change['granted'] !== [] || $change['revoked'] !== []
                    ? ' (permissions changed: ' . count($change['granted']) . ' granted, ' . count($change['revoked']) . ' revoked, recorded in the audit trail)' : ''));
            } else {
                $count = $runner->runSqlFile($this->dir . '/' . $file);
                $log("Seeded {$file} ({$count} statements)");
            }
            $done[] = $file;
        }
        return $done;
    }

    public function seedSample(?callable $log = null): void
    {
        $log ??= static fn (string $m) => null;
        if (Config::get('app.env') === 'production') {
            throw new RuntimeException('Sample data is never loaded when APP_ENV=production.');
        }
        $adminCount = (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM users u JOIN roles r ON r.id = u.role_id WHERE r.code = 'admin' AND u.is_active = 1"
        );
        if ($adminCount === 0) {
            throw new RuntimeException('Create the first Admin before loading sample data: php bin/install.php');
        }
        if ((int) $this->db->fetchValue("SELECT COUNT(*) FROM products WHERE sku LIKE 'SAMPLE-%'") > 0) {
            throw new RuntimeException('Sample data is already loaded in this database.');
        }

        $count = (new MigrationService($this->db))->runSqlFile($this->dir . '/sample_data.sql');
        $log("Loaded sample_data.sql ({$count} statements). All sample records are named SAMPLE.");
    }

    /**
     * Builds the roles/permissions seeder from the permission matrix.
     *
     * @param array{roles: array<string, array{name: string, description: string}>,
     *              permissions: array<string, array{0: string, 1: string}>,
     *              matrix: array<string, list<string>|string>} $config
     */
    public static function rolesPermissionsSql(array $config): string
    {
        $q = static fn (string $s): string => "'" . str_replace(["\\", "'"], ["\\\\", "''"], $s) . "'";

        $roles = $config['roles'] ?? [];
        $perms = $config['permissions'] ?? [];
        $matrix = $config['matrix'] ?? [];
        if ($roles === [] || $perms === [] || $matrix === []) {
            throw new RuntimeException('config/permissions.php is missing roles, permissions or matrix.');
        }

        $pairs = [];
        foreach ($matrix as $role => $codes) {
            if (!isset($roles[$role])) {
                throw new RuntimeException("Matrix names unknown role: {$role}");
            }
            $codes = $codes === '*' ? array_keys($perms) : $codes;
            foreach ($codes as $code) {
                if (!isset($perms[$code])) {
                    throw new RuntimeException("Matrix gives {$role} unknown permission: {$code}");
                }
                $pairs[] = '(' . $q($role) . ', ' . $q($code) . ')';
            }
        }

        $out = [];
        $out[] = '-- =====================================================================';
        $out[] = '-- Seeder 01: roles, permissions and the permission matrix';
        $out[] = '-- GENERATED from config/permissions.php by "php bin/build-schema.php".';
        $out[] = '-- Do not edit by hand: change config/permissions.php and rebuild.';
        $out[] = '-- Safe to run more than once; grants not in the matrix are removed.';
        $out[] = '-- =====================================================================';
        $out[] = '';

        $rows = [];
        foreach ($roles as $code => $r) {
            $rows[] = '(' . $q($code) . ', ' . $q($r['name']) . ', ' . $q($r['description']) . ')';
        }
        $out[] = "INSERT INTO roles (code, name, description) VALUES\n" . implode(",\n", $rows)
            . "\nON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description);";
        $out[] = '';

        $rows = [];
        foreach ($perms as $code => [$module, $description]) {
            $rows[] = '(' . $q($code) . ', ' . $q($module) . ', ' . $q($description) . ')';
        }
        $out[] = "INSERT INTO permissions (code, module, description) VALUES\n" . implode(",\n", $rows)
            . "\nON DUPLICATE KEY UPDATE module = VALUES(module), description = VALUES(description);";
        $out[] = '';

        $tuples = implode(",\n    ", $pairs);
        $out[] = "INSERT INTO role_permissions (role_id, permission_id)\nSELECT r.id, p.id\n  FROM roles r\n  JOIN permissions p\n WHERE (r.code, p.code) IN (\n    {$tuples}\n)\nON DUPLICATE KEY UPDATE role_id = role_permissions.role_id;";
        $out[] = '';
        $out[] = "DELETE rp FROM role_permissions rp\n  JOIN roles r ON r.id = rp.role_id\n  JOIN permissions p ON p.id = rp.permission_id\n WHERE (r.code, p.code) NOT IN (\n    {$tuples}\n);";

        return implode("\n", $out) . "\n";
    }

    /**
     * Brings roles, permissions and grants in line with config/permissions.php
     * (the generated 01 seeder) and records any change in the audit trail
     * (11.2: permission changes). Plain DML only, so it can run inside a
     * caller's transaction.
     *
     * @return array{granted: list<string>, revoked: list<string>}
     */
    public function syncPermissions(): array
    {
        $before = $this->grants();
        foreach (\App\Core\SqlFile::statementsFromFile($this->dir . '/01_roles_permissions.sql') as $sql) {
            $this->db->pdo()->exec($sql);
        }
        $after = $this->grants();
        $granted = array_values(array_diff($after, $before));
        $revoked = array_values(array_diff($before, $after));
        if ($before !== [] && ($granted !== [] || $revoked !== [])) {
            AuditService::log('permissions.changed', 'role_permissions', null, ['revoked' => $revoked], ['granted' => $granted], $this->db, 0);
        }
        return ['granted' => $granted, 'revoked' => $revoked];
    }

    /** Current grants as "role:permission" strings (empty before the first seed). @return list<string> */
    private function grants(): array
    {
        try {
            $rows = $this->db->fetchAll(
                "SELECT CONCAT(r.code, ':', p.code) AS g FROM role_permissions rp JOIN roles r ON r.id = rp.role_id JOIN permissions p ON p.id = rp.permission_id ORDER BY g"
            );
        } catch (\Throwable) {
            return [];
        }
        return array_column($rows, 'g');
    }
}
