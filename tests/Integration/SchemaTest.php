<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Config;
use App\Core\Database;
use App\Services\AdminSetupService;
use App\Services\MigrationService;
use App\Services\SeederService;
use PDOException;
use RuntimeException;
use Tests\AssertionFailed;
use Tests\TestCase;
use Tests\TestDatabase;
use Throwable;

/**
 * Phase 2 completion test: relationships, constraints, triggers and seed data.
 *
 * Runs against a separate database whose name must end in "_test"
 * (DB_TEST_DATABASE, default "<DB_DATABASE>_test"). The schema is rebuilt
 * from the migrations once per run; each test then runs inside a
 * transaction that is rolled back, so tests never affect each other.
 */
final class SchemaTest extends TestCase
{
    private Database $db;

    /**
     * Base tables. Since migration 0012 (MAIN / KMB) every business-owned
     * table is stored as <name>_all, and a view with the old name shows the
     * active business only (see VIEWS).
     */
    private const TABLES = [
        'audit_logs_all', 'business_settings', 'businesses', 'distributors_all', 'expense_categories_all', 'expenses_all',
        'financial_accounts_all', 'funds_transactions_all', 'import_batches_all', 'import_rows_all', 'inventory_movements_all',
        'login_attempts', 'number_sequences', 'password_resets', 'payments_all', 'permissions', 'product_categories_all',
        'product_price_history_all', 'products_all', 'purchase_items_all', 'purchases_all', 'role_permissions', 'roles',
        'sales_order_items_all', 'sales_orders_all', 'schema_migrations', 'supplier_payments_all', 'suppliers_all',
        'system_settings', 'user_sessions', 'users',
    ];

    private const VIEWS = [
        'audit_logs', 'distributors', 'expense_categories', 'expenses', 'financial_accounts', 'funds_transactions',
        'import_batches', 'import_rows', 'inventory_movements', 'payments', 'product_categories', 'product_price_history',
        'products', 'purchase_items', 'purchases', 'sales_order_items', 'sales_orders', 'supplier_payments', 'suppliers',
    ];


    public function setUp(): void
    {
        $this->db = TestDatabase::get();
        $this->db->pdo()->beginTransaction();
    }

    public function tearDown(): void
    {
        if (isset($this->db) && $this->db->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    /** Runs $sql and asserts the database refuses it; returns the error text. */
    private function refused(string $sql, array $params = [], string $expect = ''): string
    {
        try {
            $this->db->execute($sql, $params);
        } catch (PDOException $e) {
            if ($expect !== '' && !str_contains($e->getMessage(), $expect)) {
                throw new AssertionFailed("Refused for the wrong reason. Expected '{$expect}', got: " . $e->getMessage());
            }
            return $e->getMessage();
        }
        throw new AssertionFailed('The database accepted a statement it should refuse: ' . preg_replace('/\s+/', ' ', $sql));
    }

    private function adminId(): int
    {
        $id = $this->db->fetchValue("SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE r.code='admin' AND u.is_active=1 LIMIT 1");
        if ($id !== null) {
            return (int) $id;
        }
        return $this->makeUser('admin', 'tadmin');
    }

    private function makeUser(string $role, string $username, int $active = 1): int
    {
        return $this->db->insert('users', [
            'role_id' => (int) $this->db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]),
            'username' => $username,
            'email' => $username . '@example.test',
            'full_name' => 'Test ' . $username,
            'password_hash' => password_hash('x', PASSWORD_DEFAULT),
            'is_active' => $active,
            'deactivated_at' => $active ? null : gmdate('Y-m-d H:i:s'),
        ]);
    }

    private function makeProduct(string $sku, string $status = 'active'): int
    {
        return $this->db->insert('products', [
            'sku' => $sku, 'name' => 'Product ' . $sku, 'unit' => 'piece',
            'cost_price' => '60.00', 'selling_price' => '95.00', 'status' => $status,
        ]);
    }

    private function move(int $productId, string $type, int $qty, ?string $reason = null): int
    {
        return $this->db->insert('inventory_movements', [
            'product_id' => $productId, 'movement_type' => $type, 'qty_change' => $qty,
            'reason' => $reason, 'created_by' => $this->adminId(),
        ]);
    }

    private function stock(int $productId): int
    {
        return (int) $this->db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$productId]);
    }

    private function distributorId(string $name = 'MJ'): int
    {
        return (int) $this->db->fetchValue('SELECT id FROM distributors WHERE name = ?', [$name]);
    }

    private function accountId(): int
    {
        return (int) $this->db->fetchValue("SELECT id FROM financial_accounts WHERE name = 'Cash on Hand'");
    }

    /** @param array<string, mixed> $overrides */
    private function makeOrder(array $overrides = []): int
    {
        return $this->db->insert('sales_orders', $overrides + [
            'order_number' => 'SO-T-' . bin2hex(random_bytes(3)),
            'customer_type' => 'distributor',
            'distributor_id' => $this->distributorId(),
            'order_date' => gmdate('Y-m-d H:i:s'),
            'subtotal' => '190.00', 'order_discount' => '0.00', 'total' => '190.00',
            'amount_paid' => '0.00', 'payment_status' => 'unpaid',
            'created_by' => $this->adminId(),
        ]);
    }

    // ------------------------------------------------------------------
    // structure
    // ------------------------------------------------------------------

    public function testAllTablesExistAsInnoDbUtf8mb4(): void
    {
        $rows = $this->db->fetchAll(
            "SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME"
        );
        $names = array_column($rows, 'TABLE_NAME');
        sort($names, SORT_STRING);
        $this->assertSame(self::TABLES, $names);
        $views = array_column($this->db->fetchAll(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'VIEW' ORDER BY TABLE_NAME"
        ), 'TABLE_NAME');
        sort($views, SORT_STRING);
        $this->assertSame(self::VIEWS, $views, 'one business view per business-owned table');
        foreach ($rows as $r) {
            $this->assertSame('InnoDB', $r['ENGINE'], $r['TABLE_NAME']);
            $this->assertSame('utf8mb4_unicode_ci', $r['TABLE_COLLATION'], $r['TABLE_NAME']);
        }
    }

    public function testEveryReferenceColumnHasAForeignKey(): void
    {
        $columns = $this->db->fetchAll(
            "SELECT c.TABLE_NAME, c.COLUMN_NAME FROM information_schema.COLUMNS c
               JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE'
              WHERE c.TABLE_SCHEMA = DATABASE()
                AND (c.COLUMN_NAME LIKE '%\\_id' OR c.COLUMN_NAME IN ('created_by','updated_by','voided_by','reversed_by','issued_by','reverses_id','completed_by'))
                AND c.COLUMN_NAME NOT IN ('source_id','entity_id')"
        );
        $fks = $this->db->fetchAll(
            "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
              WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL"
        );
        $fkSet = array_flip(array_map(static fn ($r) => $r['TABLE_NAME'] . '.' . $r['COLUMN_NAME'], $fks));
        $missing = [];
        foreach ($columns as $c) {
            $key = $c['TABLE_NAME'] . '.' . $c['COLUMN_NAME'];
            if (!isset($fkSet[$key])) {
                $missing[] = $key;
            }
        }
        $this->assertSame([], $missing, 'reference columns without a foreign key');
        // 48 (0001-0010) + 2 product_price_history (0011) + 23 business links (0012: businesses on 18 tables,
        // users and audit_logs, and business_settings -> businesses, system_settings, users)
        $this->assertSame(73, count($fks), 'foreign key count');
    }

    public function testForeignKeysRestrictDeletesExceptTheRoleMapping(): void
    {
        $rows = $this->db->fetchAll(
            "SELECT TABLE_NAME, CONSTRAINT_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
              WHERE CONSTRAINT_SCHEMA = DATABASE() AND DELETE_RULE <> 'RESTRICT'"
        );
        $this->assertSame(['role_permissions', 'role_permissions'], array_column($rows, 'TABLE_NAME'));
    }

    public function testMigrationsAreRecordedAndRerunIsANoOp(): void
    {
        $this->db->pdo()->rollBack(); // migrate() must run outside a test transaction
        $m = new MigrationService($this->db);
        $this->assertSame([], $m->pending());
        $this->assertSame([], $m->migrate());
        $this->assertSame(12, (int) $this->db->fetchValue('SELECT COUNT(*) FROM schema_migrations'));
        $this->db->pdo()->beginTransaction();
    }

    // ------------------------------------------------------------------
    // relationships and uniqueness
    // ------------------------------------------------------------------

    public function testOrphanRowsAreRejected(): void
    {
        $admin = $this->adminId();
        $this->refused("INSERT INTO users (role_id, username, email, full_name, password_hash) VALUES (99, 'x', 'x@x.test', 'X', 'h')", [], 'foreign key');
        $this->refused("INSERT INTO products (sku, name, category_id) VALUES ('ORPH-1', 'Orphan', 999)", [], 'foreign key');
        $this->refused(
            "INSERT INTO sales_orders (order_number, customer_type, distributor_id, order_date, subtotal, total, payment_status, created_by)
             VALUES ('SO-ORPH', 'distributor', 999999, UTC_TIMESTAMP(), 10, 10, 'unpaid', ?)", [$admin], 'foreign key'
        );
        $this->refused("INSERT INTO inventory_movements (product_id, movement_type, qty_change, created_by) VALUES (999999, 'purchase', 1, ?)", [$admin]);
    }

    public function testReferencedRecordsCannotBeDeleted(): void
    {
        $this->makeOrder();
        $this->db->execute("UPDATE distributors SET status = 'inactive' WHERE name = 'MJ'");
        $this->refused("DELETE FROM distributors WHERE name = 'MJ'", [], 'cannot be deleted');

        // A money account that has a transaction cannot be removed (FK RESTRICT).
        $this->db->insert('funds_transactions', ['financial_account_id' => $this->accountId(), 'txn_date' => '2026-11-28', 'direction' => 'in', 'amount' => '1.00', 'txn_type' => 'capital', 'description' => 'Test', 'created_by' => $this->adminId()]);
        $this->refused("DELETE FROM financial_accounts WHERE name = 'Cash on Hand'", [], 'Deactivate the account');   // trigger from migration 0009 (was a foreign key before)

        // A product used on a sale line cannot be removed either.
        $this->refused("DELETE FROM products WHERE sku = 'NGC-0001'", [], 'cannot be deleted');
    }

    public function testUniqueKeysRejectDuplicates(): void
    {
        $this->makeProduct('DUP-1');
        $this->refused("INSERT INTO products (sku, name) VALUES ('DUP-1', 'Other name')", [], 'Duplicate');
        $this->refused("INSERT INTO products (sku, name) VALUES ('DUP-2', 'WAKOUCHA BLACK TEA')", [], 'Duplicate');
        $this->makeUser('finance', 'dupuser');
        $this->refused("INSERT INTO users (role_id, username, email, full_name, password_hash) SELECT id, 'dupuser', 'new@x.test', 'N', 'h' FROM roles WHERE code='finance'", [], 'Duplicate');
        $this->refused("INSERT INTO users (role_id, username, email, full_name, password_hash) SELECT id, 'newname', 'dupuser@example.test', 'N', 'h' FROM roles WHERE code='finance'", [], 'Duplicate');
        $this->makeOrder(['order_number' => 'SO-DUP', 'idempotency_key' => 'token-1']);
        $this->refused("INSERT INTO sales_orders (order_number, customer_type, distributor_id, order_date, subtotal, total, payment_status, created_by) VALUES ('SO-DUP', 'walk_in', NULL, UTC_TIMESTAMP(), 0, 0, 'paid', ?)", [$this->adminId()], 'Duplicate');
        $this->assertThrows(PDOException::class, fn () => $this->makeOrder(['idempotency_key' => 'token-1']), 'same POS token twice');
    }

    // ------------------------------------------------------------------
    // CHECK constraints: money and business rules
    // ------------------------------------------------------------------

    public function testProductCannotBeSoldUntilPricedAndCannotHaveNegativePrices(): void
    {
        $this->refused("INSERT INTO products (sku, name, status) VALUES ('NP-1', 'No price', 'active')", [], 'chk_products_sellable');
        $this->refused("UPDATE products SET status = 'active' WHERE sku = 'NGC-0001'", [], 'chk_products_sellable');
        $this->refused("INSERT INTO products (sku, name, selling_price) VALUES ('NP-2', 'Negative', -1)", [], 'chk_products_price');
        $this->refused("INSERT INTO products (sku, name) VALUES ('   ', 'Blank sku')", [], 'chk_products_sku');
    }

    public function testDocumentArithmeticIsEnforced(): void
    {
        $p = $this->makeProduct('AR-1');
        $admin = $this->adminId();
        $sup = $this->db->insert('suppliers', ['name' => 'Test Supplier']);
        $po = $this->db->insert('purchases', [
            'po_number' => 'PO-T-1', 'supplier_id' => $sup, 'purchase_date' => '2026-11-28',
            'subtotal' => '6700.00', 'discount' => '0.00', 'total' => '6700.00', 'created_by' => $admin,
        ]);
        // 30 x 60.00 - 100.00 = 1700.00 is accepted; anything else is refused
        $this->db->insert('purchase_items', ['purchase_id' => $po, 'product_id' => $p, 'qty' => 30, 'unit_cost' => '60.00', 'discount' => '100.00', 'line_total' => '1700.00']);
        $p2 = $this->makeProduct('AR-2');
        $this->refused("INSERT INTO purchase_items (purchase_id, product_id, qty, unit_cost, discount, line_total) VALUES (?, ?, 30, 60.00, 100.00, 1800.00)", [$po, $p2], 'chk_purchase_items_total');
        $this->refused("INSERT INTO purchase_items (purchase_id, product_id, qty, unit_cost, discount, line_total) VALUES (?, ?, 1, 60.00, 61.00, -1.00)", [$po, $p2], 'chk_purchase_items_discount');
        $this->refused("INSERT INTO purchase_items (purchase_id, product_id, qty, unit_cost, discount, line_total) VALUES (?, ?, 0, 60.00, 0, 0)", [$po, $p2], 'chk_purchase_items_qty');
        $this->refused("INSERT INTO purchases (po_number, supplier_id, purchase_date, subtotal, discount, total, created_by) VALUES ('PO-T-2', ?, '2026-11-28', 100, 10, 100, ?)", [$sup, $admin], 'chk_purchases_total');
        $this->refused("INSERT INTO purchases (po_number, supplier_id, purchase_date, subtotal, discount, total, amount_paid, payment_status, created_by) VALUES ('PO-T-3', ?, '2026-11-28', 100, 0, 100, 50, 'paid', ?)", [$sup, $admin], 'chk_purchases_payment_status');

        // Sale line: 10 x 95.00 - 50.00 = 900.00; cost ROUND(10 x 56.6667) = 566.67; profit 333.33
        $o = $this->makeOrder(['subtotal' => '900.00', 'total' => '900.00']);
        $this->db->insert('sales_order_items', ['sales_order_id' => $o, 'product_id' => $p, 'qty' => 10, 'unit_price' => '95.00', 'unit_cost' => '56.6667', 'discount' => '50.00', 'line_total' => '900.00', 'line_cost' => '566.67', 'line_profit' => '333.33']);
        $this->refused("INSERT INTO sales_order_items (sales_order_id, product_id, qty, unit_price, unit_cost, discount, line_total, line_cost, line_profit) VALUES (?, ?, 10, 95.00, 56.6667, 50.00, 900.00, 566.67, 400.00)", [$o, $p2], 'chk_sales_order_items_profit');
        $this->refused("INSERT INTO sales_order_items (sales_order_id, product_id, qty, unit_price, unit_cost, discount, line_total, line_cost, line_profit) VALUES (?, ?, 10, 95.00, 56.6667, 50.00, 900.00, 560.00, 340.00)", [$o, $p2], 'chk_sales_order_items_cost');
        $this->assertSame('0.00', (string) $this->db->fetchValue('SELECT balance_due - 900.00 FROM sales_orders WHERE id = ?', [$o]), 'balance_due is computed');
    }

    public function testSalesOrderCustomerAndPaymentRules(): void
    {
        $admin = $this->adminId();
        $this->refused("INSERT INTO sales_orders (order_number, customer_type, distributor_id, order_date, subtotal, total, amount_paid, payment_status, created_by) VALUES ('SO-W1', 'walk_in', NULL, UTC_TIMESTAMP(), 190, 190, 100, 'partial', ?)", [$admin], 'chk_sales_orders_walk_in_paid');
        $this->refused("INSERT INTO sales_orders (order_number, customer_type, distributor_id, order_date, subtotal, total, payment_status, created_by) VALUES ('SO-D1', 'distributor', NULL, UTC_TIMESTAMP(), 190, 190, 'unpaid', ?)", [$admin], 'chk_sales_orders_customer');
        $this->refused("INSERT INTO sales_orders (order_number, customer_type, distributor_id, order_date, subtotal, total, amount_paid, payment_status, created_by) VALUES ('SO-D2', 'distributor', ?, UTC_TIMESTAMP(), 190, 190, 200, 'paid', ?)", [$this->distributorId(), $admin], 'chk_sales_orders_paid');
        $this->refused("INSERT INTO sales_orders (order_number, customer_type, distributor_id, order_date, subtotal, order_discount, total, payment_status, created_by) VALUES ('SO-D3', 'distributor', ?, UTC_TIMESTAMP(), 190, 200, -10, 'unpaid', ?)", [$this->distributorId(), $admin], 'chk_sales_orders_amounts');
        // Credit sale to a distributor is allowed (Q3 default)
        $this->assertTrue($this->makeOrder() > 0);
    }

    public function testVoidingRequiresWhoWhenAndWhyAndCannotBeUndone(): void
    {
        $o = $this->makeOrder();
        $this->refused("UPDATE sales_orders SET status = 'voided' WHERE id = ?", [$o], 'chk_sales_orders_voided');
        $this->db->execute("UPDATE sales_orders SET status = 'voided', voided_by = ?, voided_at = UTC_TIMESTAMP(), void_reason = 'Wrong customer' WHERE id = ?", [$this->adminId(), $o]);
        $this->refused("UPDATE sales_orders SET status = 'completed' WHERE id = ?", [$o], 'cannot be reopened');
    }

    public function testPaymentRules(): void
    {
        $o = $this->makeOrder();
        $acct = $this->accountId();
        $admin = $this->adminId();
        $this->refused("INSERT INTO payments (financial_account_id, payment_date, payment_method, amount, created_by) VALUES (?, UTC_TIMESTAMP(), 'cash', 10, ?)", [$acct, $admin], 'chk_payments_target');
        $this->refused("INSERT INTO payments (sales_order_id, financial_account_id, payment_date, payment_method, amount, created_by) VALUES (?, ?, UTC_TIMESTAMP(), 'gcash', 100, ?)", [$o, $acct, $admin], 'chk_payments_reference');
        $this->refused("INSERT INTO payments (sales_order_id, financial_account_id, payment_date, payment_method, amount, amount_tendered, change_due, created_by) VALUES (?, ?, UTC_TIMESTAMP(), 'cash', 190, 200, 20, ?)", [$o, $acct, $admin], 'chk_payments_cash');
        $this->refused("INSERT INTO payments (sales_order_id, financial_account_id, payment_date, payment_method, amount, created_by) VALUES (?, ?, UTC_TIMESTAMP(), 'cash', 0, ?)", [$o, $acct, $admin], 'chk_payments_amount');
        $this->db->insert('payments', ['sales_order_id' => $o, 'financial_account_id' => $acct, 'payment_date' => gmdate('Y-m-d H:i:s'), 'payment_method' => 'cash', 'amount' => '190.00', 'amount_tendered' => '200.00', 'change_due' => '10.00', 'created_by' => $admin]);
        // Distributor payment on account, no order (workbook: MJ paid 27,715 on 2026-03-05)
        $this->db->insert('payments', ['distributor_id' => $this->distributorId('MJ'), 'financial_account_id' => $acct, 'payment_date' => '2026-03-05 00:00:00', 'payment_method' => 'cash', 'amount' => '27715.00', 'created_by' => $admin]);
    }

    // ------------------------------------------------------------------
    // Inventory ledger triggers
    // ------------------------------------------------------------------

    public function testStockChangesOnlyThroughTheLedger(): void
    {
        $this->refused("INSERT INTO products (sku, name, stock_qty) VALUES ('ST-0', 'Starts with stock', 5)", [], 'start at zero stock');
        $p = $this->makeProduct('ST-1');
        $this->refused('UPDATE products SET stock_qty = 100 WHERE id = ?', [$p], 'only change through an inventory movement');

        $m1 = $this->move($p, 'purchase', 10);
        $this->assertSame(10, $this->stock($p));
        $this->move($p, 'sale', -4);
        $this->assertSame(6, $this->stock($p));
        $this->assertSame(10, (int) $this->db->fetchValue('SELECT balance_after FROM inventory_movements WHERE id = ?', [$m1]));
        $this->assertSame(6, (int) $this->db->fetchValue('SELECT SUM(qty_change) FROM inventory_movements WHERE product_id = ?', [$p]), 'ledger sum');
        // Other product columns can still be edited normally
        $this->db->execute("UPDATE products SET selling_price = 99.00 WHERE id = ?", [$p]);
        $this->assertSame(6, $this->stock($p));
    }

    public function testStockCanNeverGoNegative(): void
    {
        $p = $this->makeProduct('NEG-1');
        $this->move($p, 'purchase', 6);
        $this->refused("INSERT INTO inventory_movements (product_id, movement_type, qty_change, created_by) VALUES (?, 'sale', -7, ?)", [$p, $this->adminId()], 'Insufficient stock');
        $this->assertSame(6, $this->stock($p), 'stock unchanged after the refused sale');
        $this->move($p, 'sale', -6);
        $this->assertSame(0, $this->stock($p));
    }

    public function testMovementSignAndReasonRules(): void
    {
        $p = $this->makeProduct('SG-1');
        $admin = $this->adminId();
        $this->refused("INSERT INTO inventory_movements (product_id, movement_type, qty_change, created_by) VALUES (?, 'sale', 5, ?)", [$p, $admin], 'chk_inventory_movements_sign');
        $this->refused("INSERT INTO inventory_movements (product_id, movement_type, qty_change, created_by) VALUES (?, 'purchase', 0, ?)", [$p, $admin], 'chk_inventory_movements_sign');
        $this->refused("INSERT INTO inventory_movements (product_id, movement_type, qty_change, created_by) VALUES (?, 'adjustment_in', 3, ?)", [$p, $admin], 'chk_inventory_movements_reason');
        $this->move($p, 'opening', 12, 'Physical count 2026-11-28');
        $this->assertSame(12, $this->stock($p));
    }

    // ------------------------------------------------------------------
    // Protection triggers: append-only and no-delete
    // ------------------------------------------------------------------

    public function testLedgersAndAuditTrailAreAppendOnly(): void
    {
        $p = $this->makeProduct('AO-1');
        $m = $this->move($p, 'purchase', 5);
        $this->refused('UPDATE inventory_movements SET qty_change = 500 WHERE id = ?', [$m], 'cannot be changed');
        $this->refused('DELETE FROM inventory_movements WHERE id = ?', [$m], 'cannot be deleted');

        $f = $this->db->insert('funds_transactions', ['financial_account_id' => $this->accountId(), 'txn_date' => '2026-11-28', 'direction' => 'in', 'amount' => '100.00', 'txn_type' => 'capital', 'description' => 'Test', 'created_by' => $this->adminId()]);
        $this->refused('UPDATE funds_transactions SET amount = 1 WHERE id = ?', [$f], 'cannot be changed');
        $this->refused('DELETE FROM funds_transactions WHERE id = ?', [$f], 'cannot be deleted');

        $a = $this->db->insert('audit_logs', ['action' => 'test.event', 'after_json' => '{"x":1}']);
        $this->refused('UPDATE audit_logs SET action = ? WHERE id = ?', ['tampered', $a], 'Audit records cannot be changed');
        $this->refused('DELETE FROM audit_logs WHERE id = ?', [$a], 'Audit records cannot be deleted');
        $this->refused("INSERT INTO audit_logs (action, after_json) VALUES ('bad.json', '{not json')");
    }

    public function testCompletedDocumentsCannotBeRewrittenOrDeleted(): void
    {
        $p = $this->makeProduct('DOC-1');
        $this->move($p, 'purchase', 5);
        $o = $this->makeOrder();
        $i = $this->db->insert('sales_order_items', ['sales_order_id' => $o, 'product_id' => $p, 'qty' => 2, 'unit_price' => '95.00', 'unit_cost' => '60.0000', 'discount' => '0.00', 'line_total' => '190.00', 'line_cost' => '120.00', 'line_profit' => '70.00']);
        $this->refused('UPDATE sales_order_items SET unit_price = 1 WHERE id = ?', [$i], 'cannot be changed');
        $this->refused('DELETE FROM sales_order_items WHERE id = ?', [$i], 'cannot be deleted');
        $this->refused("UPDATE sales_orders SET total = 1, subtotal = 1 WHERE id = ?", [$o], 'cannot be changed');
        $this->refused('DELETE FROM sales_orders WHERE id = ?', [$o], 'Void the sale instead');
        // Allowed: recording payment progress on the header
        $this->db->execute("UPDATE sales_orders SET amount_paid = 100.00, payment_status = 'partial' WHERE id = ?", [$o]);
        $this->assertSame('90.00', (string) $this->db->fetchValue('SELECT balance_due FROM sales_orders WHERE id = ?', [$o]));
    }

    public function testFundsReversalRules(): void
    {
        $admin = $this->adminId();
        $acct = $this->accountId();
        $f = $this->db->insert('funds_transactions', ['financial_account_id' => $acct, 'txn_date' => '2026-11-28', 'direction' => 'out', 'amount' => '500.00', 'txn_type' => 'withdrawal', 'description' => 'Test', 'created_by' => $admin]);
        $this->refused("INSERT INTO funds_transactions (financial_account_id, txn_date, direction, amount, txn_type, description, created_by) VALUES (?, '2026-11-28', 'in', 500, 'reversal', 'No link', ?)", [$acct, $admin], 'chk_funds_transactions_reversal');
        $this->db->insert('funds_transactions', ['financial_account_id' => $acct, 'txn_date' => '2026-11-28', 'direction' => 'in', 'amount' => '500.00', 'txn_type' => 'reversal', 'reverses_id' => $f, 'description' => 'Reverse test', 'created_by' => $admin]);
        $this->refused("INSERT INTO funds_transactions (financial_account_id, txn_date, direction, amount, txn_type, reverses_id, description, created_by) VALUES (?, '2026-11-28', 'in', 500, 'reversal', ?, 'Twice', ?)", [$acct, $f, $admin], 'Duplicate');
    }

    public function testUsersAreNeverDeletedAndTheLastAdminIsProtected(): void
    {
        // The test database has no users; inside this transaction onlyadmin is the only Admin.
        $only = $this->makeUser('admin', 'onlyadmin');
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM users u JOIN roles r ON r.id=u.role_id WHERE r.code='admin' AND u.is_active=1"));
        $this->refused('UPDATE users SET is_active = 0, deactivated_at = UTC_TIMESTAMP() WHERE id = ?', [$only], 'last active Admin');
        $this->refused("UPDATE users SET role_id = (SELECT id FROM roles WHERE code = 'owner') WHERE id = ?", [$only], 'last active Admin');
        $this->refused('DELETE FROM users WHERE id = ?', [$only], 'cannot be deleted');
        $this->refused('UPDATE users SET is_active = 0 WHERE id = ?', [$this->makeUser('finance', 'nodate')], 'chk_users_deactivated');

        $second = $this->makeUser('admin', 'secondadmin');
        $this->db->execute('UPDATE users SET is_active = 0, deactivated_at = UTC_TIMESTAMP() WHERE id = ?', [$only]);
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT is_active FROM users WHERE id = ?', [$only]), 'allowed once another Admin is active');
        $this->assertTrue($second > 0);
        $this->refused("DELETE FROM roles WHERE code = 'warehouse'", [], 'cannot be deleted');
    }

    // ------------------------------------------------------------------
    // Seed data
    // ------------------------------------------------------------------

    public function testPermissionMatrixMatchesConfig(): void
    {
        $config = Config::get('permissions');
        $expected = [];
        foreach ($config['matrix'] as $role => $codes) {
            foreach ($codes === '*' ? array_keys($config['permissions']) : $codes as $code) {
                $expected[] = "{$role}:{$code}";
            }
        }
        sort($expected);
        $actual = array_column($this->db->fetchAll(
            "SELECT CONCAT(r.code, ':', p.code) AS pair FROM role_permissions rp
               JOIN roles r ON r.id = rp.role_id JOIN permissions p ON p.id = rp.permission_id ORDER BY pair"
        ), 'pair');
        sort($actual);
        $this->assertSame($expected, $actual);

        $has = fn (string $role, string $perm): bool => in_array("{$role}:{$perm}", $actual, true);
        // Spot checks straight from the brief's matrix
        $this->assertTrue($has('warehouse', 'items.manage'), 'Warehouse: Register / Edit Items = Yes');
        $this->assertTrue($has('warehouse', 'purchases.manage'), 'Warehouse: Stock-In = Full');
        $this->assertFalse($has('warehouse', 'inventory.adjust'), 'Warehouse: Inventory Summary = Read-Only');
        foreach (['sales.view', 'finance.view', 'distributor_profit.view', 'reports.view', 'users.view'] as $denied) {
            $this->assertFalse($has('warehouse', $denied), "Warehouse must not have {$denied}");
        }
        $this->assertFalse($has('finance', 'items.manage'), 'Finance: Items = Read-Only');
        $this->assertFalse($has('finance', 'purchases.manage'), 'Finance: Stock-In = Read-Only');
        $this->assertTrue($has('finance', 'sales.create'), 'Finance: Sales = Full');
        $this->assertFalse($has('finance', 'distributors.manage'), 'Finance: Distributor profit = Read-Only');
        $this->assertFalse($has('finance', 'users.view'), 'Finance: Users = No');
        $this->assertTrue($has('owner', 'users.view') && $has('owner', 'settings.view'), 'Owner: Users & Settings = Read-Only');
        $this->assertFalse($has('owner', 'users.manage') || $has('owner', 'settings.manage'), 'Owner cannot manage users or settings');
        $this->assertSame(22, (int) $this->db->fetchValue("SELECT COUNT(*) FROM role_permissions rp JOIN roles r ON r.id=rp.role_id WHERE r.code='admin'"), 'Admin has every permission');
    }

    public function testWorkbookMasterDataIsExactAndNothingIsInvented(): void
    {
        $rows = $this->db->fetchAll("SELECT sku, name, status, unit, cost_price, selling_price, category_id, supplier_id, barcode, stock_qty FROM products WHERE sku LIKE 'NGC-%' ORDER BY sku");
        $this->assertSame([
            'WAKOUCHA BLACK TEA', 'BLACK GARLIC CAPSULE', 'FULVATEMAX (1 LITER)', 'FULVATEMAX (500 ML)', 'HUMIVET',
            'BARAKO BOAR ODORANT (100ML)', 'BARAKO BOAR ODORANT (300ML)', 'WAGGIEWASH SHAMPOO', 'V-comb', 'Wuji Fan',
            'BARAKO BOAR ODORANT (30ML)', 'TickFlea Remover', '1L PET Bottles',
        ], array_column($rows, 'name'));
        foreach ($rows as $r) {
            $this->assertSame('draft', $r['status'], $r['name']);
            foreach (['unit', 'cost_price', 'selling_price', 'category_id', 'supplier_id', 'barcode'] as $col) {
                $this->assertSame(null, $r[$col], "{$r['name']}.{$col} must stay empty until supplied");
            }
            $this->assertSame(0, (int) $r['stock_qty']);
        }
        $this->assertSame(['LANCE', 'LHEN', 'MJ', 'NATURGANIC'], array_column($this->db->fetchAll("SELECT name FROM distributors WHERE name NOT LIKE 'SAMPLE%' ORDER BY name"), 'name'));
        $this->assertSame('direct', $this->db->fetchValue("SELECT distributor_type FROM distributors WHERE name = 'NATURGANIC'"));
        $this->assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM suppliers WHERE name NOT LIKE 'SAMPLE%' AND name NOT LIKE 'Test%'"), 'no supplier invented (Q4)');
        $this->assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM inventory_movements m JOIN products p ON p.id = m.product_id WHERE p.sku LIKE 'NGC-%'"), 'no stock invented (Q5)');
        $this->assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM funds_transactions f JOIN financial_accounts a ON a.id = f.financial_account_id WHERE a.name = 'Cash on Hand'"), 'no opening balance invented (Q7)');
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM product_categories') + (int) $this->db->fetchValue('SELECT COUNT(*) FROM expense_categories'), 'no categories invented (Q5, Q9)');
    }

    public function testSettingsAreSeededAndReseedingKeepsAdminChanges(): void
    {
        $get = fn (string $k) => $this->db->fetchValue('SELECT setting_value FROM system_settings WHERE setting_key = ?', [$k]);
        $this->assertSame('PHP', $get('company.currency'));
        $this->assertSame('Asia/Manila', $get('company.timezone'));
        $this->assertSame('10', $get('inventory.default_reorder_level'));
        $this->assertSame('', $get('company.address'), 'address not in workbook, left empty');

        $this->db->execute("UPDATE system_settings SET setting_value = 'Naturganic Corporation' WHERE setting_key = 'company.name'");
        $before = (int) $this->db->fetchValue('SELECT COUNT(*) FROM products');
        (new MigrationService($this->db))->runSqlFile(base_path('database/seeders/02_system_settings.sql'));
        (new MigrationService($this->db))->runSqlFile(base_path('database/seeders/03_workbook_master_data.sql'));
        $this->assertSame('Naturganic Corporation', $get('company.name'), 're-seeding keeps the edited value');
        $this->assertSame($before, (int) $this->db->fetchValue('SELECT COUNT(*) FROM products'), 're-seeding adds no duplicates');
    }

    public function testGeneratedPermissionSeederIsInStepWithConfig(): void
    {
        $this->assertSame(
            SeederService::rolesPermissionsSql(Config::get('permissions')),
            (string) file_get_contents(base_path('database/seeders/01_roles_permissions.sql'))
        );
        $schema = (string) file_get_contents(base_path('database/schema.sql'));
        foreach (glob(base_path('database/migrations/*.sql')) as $file) {
            $this->assertContains(rtrim((string) file_get_contents($file)), $schema, basename($file) . ' is in schema.sql');
        }
    }

    // ------------------------------------------------------------------
    // First Admin setup
    // ------------------------------------------------------------------

    public function testFirstAdminSetupIsSecureAndOneTimeOnly(): void
    {
        $setup = new AdminSetupService($this->db);
        $this->assertFalse($setup->activeAdminExists(), 'a freshly seeded database has no users');

        $e = $this->assertThrows(RuntimeException::class, fn () => $setup->createFirstAdmin('A', 'ab', 'bad'));
        $this->assertContains('Email must be a valid email address', $e->getMessage());

        $result = $setup->createFirstAdmin('Maria Santos', 'msantos', 'Maria@Example.test');
        $row = $this->db->fetch('SELECT * FROM users WHERE id = ?', [$result['id']]);
        $this->assertSame('maria@example.test', $row['email']);
        $this->assertSame(1, (int) $row['must_change_password'], 'must change the one-time password');
        $this->assertTrue(password_verify($result['password'], $row['password_hash']), 'hash verifies');
        $this->assertFalse(str_contains($row['password_hash'], $result['password']), 'password not stored in plain text');

        $audit = $this->db->fetch("SELECT * FROM audit_logs WHERE action = 'user.created' AND entity_id = ?", [$result['id']]);
        $this->assertTrue($audit !== null, 'creation is audited');
        $this->assertFalse(str_contains((string) $audit['after_json'], $result['password']), 'password not in the audit log');

        $this->assertThrows(RuntimeException::class, fn () => $setup->createFirstAdmin('Second', 'second', 'second@example.test'));
    }

    public function testGeneratedPasswordsAreStrongAndUnique(): void
    {
        $seen = [];
        for ($i = 0; $i < 300; $i++) {
            $p = AdminSetupService::generatePassword(16);
            $this->assertSame(16, strlen($p));
            $this->assertTrue((bool) preg_match('/[A-Z]/', $p) && (bool) preg_match('/[a-z]/', $p)
                && (bool) preg_match('/[0-9]/', $p) && (bool) preg_match('/[^A-Za-z0-9]/', $p), "classes in {$p}");
            $this->assertFalse((bool) preg_match('/[0O1lI]/', $p), 'no look-alike characters');
            $seen[$p] = true;
        }
        $this->assertSame(300, count($seen));
    }

    // ------------------------------------------------------------------
    // Sample data
    // ------------------------------------------------------------------

    public function testSampleDataLoadsWithConsistentFigures(): void
    {
        $this->adminId(); // sample data needs an active Admin
        (new MigrationService($this->db))->runSqlFile(base_path('database/seeders/sample_data.sql'));

        $stock = $this->db->fetchAll(
            "SELECT p.sku, p.stock_qty, SUM(m.qty_change) AS ledger FROM products p
               JOIN inventory_movements m ON m.product_id = p.id WHERE p.sku LIKE 'SAMPLE-%' GROUP BY p.id ORDER BY p.sku"
        );
        $this->assertSame([45, 18], array_map(static fn ($r) => (int) $r['stock_qty'], $stock));
        foreach ($stock as $r) {
            $this->assertSame((int) $r['stock_qty'], (int) $r['ledger'], "{$r['sku']} cache equals ledger");
        }

        $so1 = $this->db->fetch("SELECT o.total, o.amount_paid, o.balance_due, SUM(i.line_profit) AS profit FROM sales_orders o JOIN sales_order_items i ON i.sales_order_id = o.id WHERE o.order_number = 'SO-SAMPLE-0001' GROUP BY o.id");
        $this->assertSame(['1650.00', '1000.00', '650.00', '583.33'], array_map('strval', array_values($so1)));

        $cash = $this->db->fetchValue("SELECT SUM(IF(f.direction = 'in', f.amount, -f.amount)) FROM funds_transactions f JOIN financial_accounts a ON a.id = f.financial_account_id WHERE a.name = 'SAMPLE Petty Cash'");
        $this->assertSame('13240.00', (string) $cash);

        $unmarked = (int) $this->db->fetchValue(
            "SELECT (SELECT COUNT(*) FROM products WHERE sku LIKE 'SAMPLE-%' AND name NOT LIKE 'SAMPLE %')
                  + (SELECT COUNT(*) FROM sales_orders WHERE order_number NOT LIKE 'SO-SAMPLE-%')
                  + (SELECT COUNT(*) FROM suppliers WHERE name NOT LIKE 'SAMPLE %')"
        );
        $this->assertSame(0, $unmarked, 'every sample record is labelled SAMPLE');

        $bad = array_filter((new \App\Services\IntegrityService($this->db))->run(), static fn ($c) => !$c['ok']);
        $this->assertSame([], array_map(static fn ($c) => $c['label'] . ': ' . $c['detail'], array_values($bad)), 'sample data passes every consistency check');
    }

    public function testSampleDataIsRefusedInProduction(): void
    {
        $previous = Config::get('app.env');
        Config::set('app.env', 'production');
        try {
            $e = $this->assertThrows(RuntimeException::class, fn () => (new SeederService($this->db))->seedSample());
            $this->assertContains('never loaded', $e->getMessage());
        } finally {
            Config::set('app.env', $previous);
        }
    }
}
