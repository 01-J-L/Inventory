<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Config;
use App\Core\Database;
use App\Core\SqlFile;
use App\Services\MigrationService;
use App\Services\SchemaVerifier;
use App\Support\SchemaGuard;
use RuntimeException;
use Tests\TestCase;
use Tests\TestDatabase;

/**
 * Database update safety (reported errors: "Unknown column 'p.distributor_price'",
 * "Table 'product_cost_history' doesn't exist", "Table 'distributor_sales' doesn't exist").
 *
 * Root cause: new code on a database where migration 0011 had not run. These
 * tests pin the fixes: the verifier names exactly what is missing, an
 * interrupted migration completes on the next run without duplicating data,
 * and missing-structure errors are recognised so the app can explain them.
 *
 * Uses a scratch database "<test db>_scratch_test" that it creates and drops.
 */
final class SchemaSafetyTest extends TestCase
{
    private ?Database $scratch = null;
    private string $scratchName = '';
    private string $dir = '';

    public function setUp(): void
    {
        TestDatabase::get();   // skips when no test database is configured
        $this->dir = base_path('database/migrations');
    }

    public function tearDown(): void
    {
        if ($this->scratch !== null) {
            $this->root()->pdo()->exec('DROP DATABASE IF EXISTS ' . Database::identifier($this->scratchName));
            $this->scratch = null;
        }
    }

    private function root(): Database
    {
        return new Database(['database' => ''] + (array) Config::get('database'));
    }

    private function scratchDb(): Database
    {
        $base = (string) (env('DB_TEST_DATABASE') ?: Config::get('database.database') . '_test');
        $this->scratchName = preg_replace('/_test$/', '', $base) . '_scratch_test';
        $root = $this->root();
        $root->pdo()->exec('DROP DATABASE IF EXISTS ' . Database::identifier($this->scratchName));
        $root->pdo()->exec('CREATE DATABASE ' . Database::identifier($this->scratchName) . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        return $this->scratch = new Database(['database' => $this->scratchName] + (array) Config::get('database'));
    }

    /** A directory with migrations 0001..$upto only (a database "before the update"). */
    private function migrationsUpTo(string $upto): string
    {
        $tmp = sys_get_temp_dir() . '/ngc_mig_' . $upto . '_' . getmypid();
        @mkdir($tmp);
        array_map('unlink', glob($tmp . '/*.sql') ?: []);
        foreach (glob($this->dir . '/*.sql') ?: [] as $f) {
            if (strcmp(basename($f), $upto) < 0) {   // "0010_x" < "0011" < "0011_x"
                copy($f, $tmp . '/' . basename($f));
            }
        }
        return $tmp;
    }

    public function testVerifierFindsTheTestDatabaseComplete(): void
    {
        $r = (new SchemaVerifier(TestDatabase::get()))->verify();
        $this->assertTrue($r['ok'], json_encode($r));
        // 0013 added businesses + business_settings, 39 columns (business_id on 25 tables, the two new tables) and 25 triggers.
        // 0014: businesses.description, .logo.
        $this->assertSame(['tables' => 36, 'columns' => 418, 'triggers' => 77], $r['expected_counts']);
    }

    public function testVerifierNamesWhatTheReportedErrorsWereMissing(): void
    {
        $db = $this->scratchDb();
        (new MigrationService($db, $this->migrationsUpTo('0011')))->migrate();
        $r = (new SchemaVerifier($db))->verify();
        $this->assertFalse($r['ok']);
        $pending = ['0011_cost_history_and_distributor_sales', '0012_record_direct_price_changes', '0013_businesses', '0014_main_business_and_access', '0015_retire_draft_workspace'];
        $this->assertSame($pending, $r['pending']);
        // The three reported errors: products.distributor_price, product_cost_history, distributor_sales.
        $this->assertTrue(in_array('products.distributor_price', $r['missing_columns'], true));
        $this->assertSame(['business_settings', 'businesses', 'distributor_inventory', 'distributor_inventory_movements', 'distributor_sale_items',
            'distributor_sale_payments', 'distributor_sales', 'product_cost_history'], $r['missing_tables']);
        $this->assertTrue(in_array('products.business_id', $r['missing_columns'], true) && in_array('users.business_id', $r['missing_columns'], true));
        $this->assertSame(41, count($r['missing_triggers']), '15 from 0011 + 1 from 0012 + 25 from 0013');
        $this->assertSame($pending, (new MigrationService($db))->pending(), 'the guard sees the pending update');
    }

    public function testInterruptedMigrationCompletesOnTheNextRunWithoutDuplicates(): void
    {
        $db = $this->scratchDb();
        (new MigrationService($db, $this->migrationsUpTo('0011')))->migrate();
        // Some history to back-fill: a product created through the audit trail.
        $admin = $db->insert('roles', ['code' => 'admin', 'name' => 'Admin']);
        $user = $db->insert('users', ['role_id' => $admin, 'username' => 'mig', 'email' => 'mig@x.test', 'full_name' => 'Mig', 'password_hash' => 'x']);
        $p = $db->insert('products', ['sku' => 'MIG-1', 'name' => 'Mig Tea', 'unit' => 'pack', 'cost_price' => '10.00', 'selling_price' => '15.00', 'status' => 'active', 'created_by' => $user, 'updated_by' => $user]);
        $db->insert('audit_logs', ['user_id' => $user, 'action' => 'product.created', 'entity_type' => 'products', 'entity_id' => $p,
            'after_json' => json_encode(['cost_price' => '10.00', 'selling_price' => '15.00'])]);

        // MySQL/MariaDB commit each CREATE/ALTER at once: stop half-way through 0011, as a crash would.
        $statements = SqlFile::statementsFromFile($this->dir . '/0011_cost_history_and_distributor_sales.sql');
        foreach (array_slice($statements, 0, 20) as $sql) {
            $db->pdo()->exec($sql);
        }
        $this->assertSame(['0011_cost_history_and_distributor_sales', '0012_record_direct_price_changes', '0013_businesses', '0014_main_business_and_access', '0015_retire_draft_workspace'],
            (new MigrationService($db))->pending(), 'not recorded: it did not finish');

        // The next run (of the release before 0013) completes 0011 and 0012 ...
        $upTo12 = $this->migrationsUpTo('0013');
        (new MigrationService($db, $upTo12))->migrate();
        $rows = (int) $db->fetchValue('SELECT COUNT(*) FROM product_cost_history');
        $this->assertSame(2, $rows, 'cost and selling price recovered once each');
        // ... and even a full second run of the same files adds nothing.
        $db->execute("DELETE FROM schema_migrations WHERE migration LIKE '0011%' OR migration LIKE '0012%'");
        (new MigrationService($db, $upTo12))->migrate();
        $this->assertSame($rows, (int) $db->fetchValue('SELECT COUNT(*) FROM product_cost_history'));

        // 0013 (businesses), interrupted half-way like 0011 above, then completed; then run again in full.
        $statements = SqlFile::statementsFromFile($this->dir . '/0013_businesses.sql');
        foreach (array_slice($statements, 0, 120) as $sql) {
            $db->pdo()->exec($sql);
        }
        (new MigrationService($db))->migrate();
        $this->assertTrue((new SchemaVerifier($db))->verify()['ok'], 'the next run completes 0013');
        $db->execute("DELETE FROM schema_migrations WHERE migration LIKE '0013%' OR migration LIKE '0014%' OR migration LIKE '0015%'");
        (new MigrationService($db))->migrate();
        $this->assertTrue((new SchemaVerifier($db))->verify()['ok']);
        $this->assertSame($rows, (int) $db->fetchValue('SELECT COUNT(*) FROM product_cost_history WHERE business_id = 1'), 'history kept, in MAIN');
        $this->assertSame([['1', 'MAIN'], ['2', 'KMB']], array_map(static fn ($r) => [(string) $r['id'], $r['code']], $db->fetchAll('SELECT id, code FROM businesses ORDER BY id')),
            'each business once; the original business (id 1) is MAIN');
        $this->assertSame('1', (string) $db->fetchValue('SELECT business_id FROM users WHERE id = ?', [$user]), 'the account keeps its one business');
        $this->assertSame(1, (int) $db->fetchValue("SELECT COUNT(*) FROM financial_accounts WHERE business_id = 2"), 'KMB cash account created once');
        $this->assertSame('1', (string) $db->fetchValue('SELECT business_id FROM products WHERE id = ?', [$p]), 'existing product is MAIN\'s');
        $e = $this->assertThrows(\Throwable::class, fn () => $db->execute("UPDATE businesses SET code = 'X' WHERE id = 1"));
        $this->assertContains('cannot be changed', $e->getMessage(), 'the rename put the code-change trigger back');
    }

    public function testMigration0014RefusesToActivateOnInconsistentData(): void
    {
        $db = $this->scratchDb();
        (new MigrationService($db, $this->migrationsUpTo('0014')))->migrate();
        $role = $db->insert('roles', ['code' => 'admin', 'name' => 'Admin']);
        $user = $db->insert('users', ['business_id' => 1, 'role_id' => $role, 'username' => 'v', 'email' => 'v@x.test', 'full_name' => 'V', 'password_hash' => 'x']);
        $p = $db->insert('products', ['business_id' => 1, 'sku' => 'V-1', 'name' => 'Verify Tea', 'created_by' => $user, 'updated_by' => $user]);
        // Damage: stock that no ledger line explains (only possible by going around the application).
        $db->execute('SET @ngc_ledger_write = 1');
        $db->execute('UPDATE products SET stock_qty = 7 WHERE id = ?', [$p]);
        $db->execute('SET @ngc_ledger_write = NULL');

        $e = $this->assertThrows(\Throwable::class, fn () => (new MigrationService($db))->migrate());
        $this->assertContains('stock differs from its stock ledger', $e->getMessage());
        $this->assertSame(['0014_main_business_and_access', '0015_retire_draft_workspace'], (new MigrationService($db))->pending(), 'not recorded: the application keeps asking for the update');

        // Fixed through the ledger, the next run completes and is recorded.
        $db->execute('SET @ngc_ledger_write = 1');
        $db->execute('UPDATE products SET stock_qty = 0 WHERE id = ?', [$p]);
        $db->execute('SET @ngc_ledger_write = NULL');
        (new MigrationService($db))->migrate();
        $this->assertSame([], (new MigrationService($db))->pending());
        $this->assertTrue((new SchemaVerifier($db))->verify()['ok']);
    }

    public function testMissingStructureErrorsAreRecognisedAndOthersAreNot(): void
    {
        $db = TestDatabase::get();
        $caught = [];
        foreach (['SELECT * FROM no_such_table_xyz', 'SELECT no_such_column FROM products', 'SELECT 1 FROM products WHERE'] as $sql) {
            try {
                $db->fetchAll($sql);
            } catch (\Throwable $e) {
                $caught[] = $e;
            }
        }
        $this->assertSame(3, count($caught));
        $this->assertTrue(SchemaGuard::isMissingStructure($caught[0]), 'missing table');
        $this->assertTrue(SchemaGuard::isMissingStructure($caught[1]), 'missing column');
        $this->assertTrue(SchemaGuard::isMissingStructure(new RuntimeException('wrapped', 0, $caught[0])), 'found inside a wrapping exception');
        $this->assertTrue(!SchemaGuard::isMissingStructure($caught[2]), 'a syntax error is a bug, not an old database');
    }

    /**
     * 0015: a database that ran the unreleased three-workspace draft of 0014
     * (the draft file itself is tests/fixtures/draft_0014_three_workspaces.sql).
     */
    public function testMigration0015ConvertsTheThreeWorkspaceDraftOrRefusesWhenItsExtraWorkspaceIsUsed(): void
    {
        $draft = dirname(__DIR__) . '/fixtures/draft_0014_three_workspaces.sql';
        foreach ([false, true] as $used) {
            $db = $this->scratchDb();
            (new MigrationService($db, $this->migrationsUpTo('0014')))->migrate();
            $role = $db->insert('roles', ['code' => 'admin', 'name' => 'Admin']);
            $user = $db->insert('users', ['business_id' => 1, 'role_id' => $role, 'username' => 'd', 'email' => 'd@x.test', 'full_name' => 'D', 'password_hash' => 'x']);
            $p = $db->insert('products', ['business_id' => 1, 'sku' => 'D-1', 'name' => 'Draft Tea', 'created_by' => $user, 'updated_by' => $user]);
            (new MigrationService($db))->runSqlFile($draft);
            $db->execute("INSERT INTO schema_migrations (migration) VALUES ('0014_main_business_and_access')");
            $this->assertSame(['KMB', 'MAIN', 'NATURGANIC'], array_column($db->fetchAll('SELECT code FROM businesses ORDER BY code'), 'code'), 'the draft state');
            $draftMain = (int) $db->fetchValue("SELECT id FROM businesses WHERE code = 'MAIN'");
            if ($used) {
                $db->insert('products', ['business_id' => $draftMain, 'sku' => 'M-1', 'name' => 'Draft Main Tea', 'created_by' => $user, 'updated_by' => $user]);
                $e = $this->assertThrows(\Throwable::class, fn () => (new MigrationService($db))->migrate());
                $this->assertContains('already has records or accounts. Nothing was changed.', $e->getMessage());
                $this->assertSame(['0015_retire_draft_workspace'], (new MigrationService($db))->pending(), 'not recorded');
                $this->assertSame(['KMB', 'MAIN', 'NATURGANIC'], array_column($db->fetchAll('SELECT code FROM businesses ORDER BY code'), 'code'), 'nothing changed');
                $e = $this->assertThrows(\Throwable::class, fn () => $db->execute("UPDATE businesses SET code = 'X' WHERE id = 1"));
                $this->assertContains('cannot be changed', $e->getMessage(), 'the code-change trigger was never removed');
                continue;
            }
            (new MigrationService($db))->migrate();
            $this->assertSame([], (new MigrationService($db))->pending());
            $this->assertSame([['1', 'MAIN', '1'], ['2', 'KMB', '1'], [(string) $draftMain, 'MAIN_UNUSED', '0']],
                array_map(static fn ($r) => [(string) $r['id'], $r['code'], (string) $r['is_active']], $db->fetchAll('SELECT id, code, is_active FROM businesses ORDER BY id')),
                'the original business is MAIN; the draft workspace is retired, not deleted');
            $this->assertSame('1', (string) $db->fetchValue('SELECT business_id FROM products WHERE id = ?', [$p]), 'records stay where they were');
            $this->assertSame(0, (int) $db->fetchValue("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_businesses'"));
            $this->assertTrue((new SchemaVerifier($db))->verify()['ok']);
            (new MigrationService($db))->runSqlFile($this->dir . '/0015_retire_draft_workspace.sql');
            $this->assertSame(3, (int) $db->fetchValue('SELECT COUNT(*) FROM businesses'), 'running 0015 again changes nothing');
        }
    }
}
