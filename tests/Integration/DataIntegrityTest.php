<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database;
use App\Services\AuditService;
use App\Services\ExpenseService;
use App\Services\FinanceService;
use App\Services\IntegrityService;
use App\Services\InventoryService;
use App\Services\PermissionService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\SaleService;
use App\Services\SettingsService;
use App\Services\SupplierService;
use DateTimeImmutable;
use DomainException;
use PDOException;
use RuntimeException;
use Tests\TestCase;
use Tests\TestDatabase;

/**
 * Phase 14.4 data integrity, in one place: a small business day run through
 * the real services, then every rule of the brief checked, including what
 * must NOT happen (failed or repeated transactions, edits to history).
 */
final class DataIntegrityTest extends TestCase
{
    private Database $db;
    private int $actor;
    private int $cash;
    private int $supplier;
    private int $tea;
    private \Closure $clock;

    public function setUp(): void
    {
        $this->db = TestDatabase::get();
        $this->db->pdo()->beginTransaction();
        SettingsService::useDatabase($this->db);
        SettingsService::clearCache();
        PermissionService::useDatabase($this->db);
        AuditService::useDatabase($this->db);
        $this->clock = static fn () => new DateTimeImmutable('2026-11-28 02:00:00 UTC');
        $this->actor = $this->db->insert('users', [
            'role_id' => (int) $this->db->fetchValue("SELECT id FROM roles WHERE code = 'owner'"),
            'username' => 'int_owner', 'email' => 'int_owner@example.test', 'full_name' => 'Integrity Owner',
            'password_hash' => password_hash('x-Long-Pass-2026', PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
        $fin = new FinanceService($this->db, $this->clock);
        $this->cash = $fin->createAccount(['name' => 'Int Till', 'account_type' => 'cash'], $this->actor);
        $fin->recordOpeningBalance($this->cash, ['amount' => '5000', 'txn_date' => '2026-11-01'], $this->actor);
        $this->supplier = (new SupplierService($this->db))->create(['name' => 'Int Supplier'], $this->actor);
        $this->tea = (new ProductService($this->db))->create(['name' => 'Int Tea', 'sku' => 'INT-TEA', 'unit' => 'pack', 'cost_price' => '60',
            'selling_price' => '100', 'reorder_level' => '5', 'status' => 'active'], $this->actor);
    }

    public function tearDown(): void
    {
        SettingsService::useDatabase(null);
        PermissionService::useDatabase(null);
        AuditService::useDatabase(null);
        if ($this->db->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    private function stock(): int
    {
        return (int) $this->db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$this->tea]);
    }

    private function ledger(): int
    {
        return (int) $this->db->fetchValue('SELECT COALESCE(SUM(qty_change), 0) FROM inventory_movements WHERE product_id = ?', [$this->tea]);
    }

    private function purchase(int $qty, string $cost, string $paid = ''): array
    {
        return (new PurchaseService($this->db, $this->clock))->create([
            'idempotency_key' => PurchaseService::newFormKey(), 'supplier_id' => (string) $this->supplier, 'purchase_date' => '2026-11-28',
            'supplier_invoice_no' => '', 'discount' => '', 'remarks' => '', 'amount_paid' => $paid, 'payment_method' => 'cash',
            'financial_account_id' => $paid === '' ? '' : (string) $this->cash, 'reference_no' => '',
            'items' => [['product_id' => (string) $this->tea, 'qty' => (string) $qty, 'unit_cost' => $cost, 'discount' => '']],
        ], $this->actor);
    }

    private function cart(int $qty, string $paid, ?string $key = null): array
    {
        return [
            'idempotency_key' => $key ?? SaleService::newFormKey(), 'customer_type' => 'walk_in', 'customer_name' => '', 'distributor_id' => '',
            'order_discount' => '', 'amount_paid' => $paid, 'payment_method' => 'cash', 'financial_account_id' => (string) $this->cash,
            'amount_tendered' => '', 'reference_no' => '', 'remarks' => '',
            'items' => [['product_id' => (string) $this->tea, 'qty' => (string) $qty, 'expected_price' => (string) $this->db->fetchValue('SELECT selling_price FROM products WHERE id = ?', [$this->tea]), 'discount' => '']],
        ];
    }

    private function sales(?\Closure $beforeCommit = null): SaleService
    {
        return new SaleService($this->db, $this->clock, $beforeCommit);
    }

    private function funds(): string
    {
        return number_format((float) $this->db->fetchValue("SELECT SUM(IF(direction = 'in', amount, -amount)) FROM funds_transactions WHERE financial_account_id = ?", [$this->cash]), 2, '.', '');
    }

    public function testPurchasesIncreaseAndSalesDecreaseStockExactly(): void
    {
        $this->purchase(40, '60.00');
        $this->assertSame([40, 40], [$this->stock(), $this->ledger()], 'stock-in adds 40');
        $this->sales()->checkout($this->cart(3, '300'), $this->actor);
        $this->sales()->checkout($this->cart(7, '700'), $this->actor);
        $this->assertSame([30, 30], [$this->stock(), $this->ledger()], 'sales take out 10');
        $this->assertSame([40, -3, -7], array_map('intval', array_column($this->db->fetchAll('SELECT qty_change FROM inventory_movements WHERE product_id = ? ORDER BY id', [$this->tea]), 'qty_change')));
    }

    public function testFailedTransactionsChangeNothing(): void
    {
        $this->purchase(5, '60.00');
        $before = [$this->stock(), $this->ledger(), $this->funds(), (int) $this->db->fetchValue('SELECT COUNT(*) FROM sales_orders')];

        // More than in stock: refused before anything is written.
        $this->assertThrows(\Throwable::class, fn () => $this->sales()->checkout($this->cart(6, '600'), $this->actor), 'not enough stock');
        // A failure at the very end of saving (after stock, payment and audit were written): all rolled back.
        $this->assertThrows(RuntimeException::class, fn () => $this->sales(static function (): void {
            throw new RuntimeException('simulated crash before commit');
        })->checkout($this->cart(2, '200'), $this->actor), 'crash');
        // Invalid payment: refused.
        $this->assertThrows(\Throwable::class, fn () => $this->sales()->checkout($this->cart(1, '-5'), $this->actor), 'negative payment');
        // Stock-in with a bad line: refused.
        $this->assertThrows(\Throwable::class, fn () => $this->purchase(0, '60.00'), 'zero quantity');

        $after = [$this->stock(), $this->ledger(), $this->funds(), (int) $this->db->fetchValue('SELECT COUNT(*) FROM sales_orders')];
        $this->assertSame($before, $after, 'stock, ledger, funds and orders untouched');
    }

    public function testACompletedSaleCannotBeProcessedTwice(): void
    {
        $this->purchase(10, '60.00');
        $key = SaleService::newFormKey();
        $first = $this->sales()->checkout($this->cart(2, '200', $key), $this->actor);
        $again = $this->sales()->checkout($this->cart(2, '200', $key), $this->actor);
        $this->assertSame([$first['id'], true], [$again['id'], $again['duplicate']], 'the same form submitted twice gives the same sale');
        $this->assertSame(8, $this->stock(), 'stock taken once');
        $this->assertSame('5200.00', $this->funds(), 'money received once');

        $this->sales()->void($first['id'], 'Customer returned it', $this->actor);
        $this->assertThrows(DomainException::class, fn () => $this->sales()->void($first['id'], 'Again', $this->actor), 'void twice');
        $this->assertSame([10, '5000.00'], [$this->stock(), $this->funds()], 'void returned stock and money exactly once');
    }

    public function testHistoricalPricesAndCostsNeverChange(): void
    {
        $this->purchase(10, '60.00');
        $sale = $this->sales()->checkout($this->cart(2, '200'), $this->actor)['id'];
        $line = static fn (Database $db, int $id): array => $db->fetch('SELECT unit_price, unit_cost, line_total, line_cost, line_profit FROM sales_order_items WHERE sales_order_id = ?', [$id]);
        $frozen = $line($this->db, $sale);
        $this->assertSame(['100.00', '60.0000', '200.00', '120.00', '80.00'], array_values($frozen));

        // Later: new price, new cost, new stock-in at a higher cost.
        (new ProductService($this->db))->update($this->tea, ['name' => 'Int Tea', 'sku' => 'INT-TEA', 'unit' => 'pack', 'cost_price' => '90',
            'selling_price' => '150', 'reorder_level' => '5', 'status' => 'active'], $this->actor);
        $this->purchase(10, '100.00');
        $this->assertSame($frozen, $line($this->db, $sale), 'the old sale keeps its price, cost and profit');
        $this->assertThrows(PDOException::class, fn () => $this->db->execute('UPDATE sales_order_items SET unit_price = 1 WHERE sales_order_id = ?', [$sale]), 'database refuses edits');
        $this->assertThrows(PDOException::class, fn () => $this->db->execute('UPDATE purchase_items SET unit_cost = 1 WHERE product_id = ?', [$this->tea]));
    }

    public function testRecordsCannotBeChangedOrDeletedBehindTheApplication(): void
    {
        $this->purchase(10, '60.00');
        $sale = $this->sales()->checkout($this->cart(1, '100'), $this->actor)['id'];
        $refused = [
            'UPDATE products SET stock_qty = 999 WHERE id = ?' => [$this->tea],
            'DELETE FROM inventory_movements WHERE product_id = ?' => [$this->tea],
            'UPDATE inventory_movements SET qty_change = 1 WHERE product_id = ?' => [$this->tea],
            'DELETE FROM sales_orders WHERE id = ?' => [$sale],
            'UPDATE sales_orders SET total = 1 WHERE id = ?' => [$sale],
            'DELETE FROM payments WHERE sales_order_id = ?' => [$sale],
            'UPDATE funds_transactions SET amount = 1 WHERE financial_account_id = ?' => [$this->cash],
            'DELETE FROM funds_transactions WHERE financial_account_id = ?' => [$this->cash],
            'DELETE FROM purchases WHERE supplier_id = ?' => [$this->supplier],
            'UPDATE audit_logs SET action = \'x\' WHERE user_id = ?' => [$this->actor],
            'DELETE FROM audit_logs WHERE user_id = ?' => [$this->actor],
            'DELETE FROM users WHERE id = ?' => [$this->actor],
        ];
        foreach ($refused as $sql => $params) {
            $this->assertThrows(PDOException::class, fn () => $this->db->execute($sql, $params), $sql);
        }
        $this->assertTrue((int) $this->db->fetchValue('SELECT COUNT(*) FROM audit_logs WHERE user_id = ?', [$this->actor]) >= 4, 'audit records retained');
    }

    public function testTheWholeDatabaseIsConsistentAfterABusyDay(): void
    {
        $p1 = $this->purchase(50, '60.00');
        (new PurchaseService($this->db, $this->clock))->recordPayment($p1['id'], ['amount' => '1000', 'financial_account_id' => (string) $this->cash,
            'payment_method' => 'cash', 'payment_date' => '2026-11-28', 'reference_no' => '', 'remarks' => ''], $this->actor);
        $p2 = $this->purchase(5, '70.00');
        (new PurchaseService($this->db, $this->clock))->reverse($p2['id'], 'Wrong supplier', $this->actor);
        $s1 = $this->sales()->checkout($this->cart(4, '400'), $this->actor)['id'];
        $this->sales()->checkout($this->cart(2, '200'), $this->actor);
        $this->sales()->void($s1, 'Mistake', $this->actor);
        (new InventoryService($this->db, $this->clock))->adjust(['product_id' => (string) $this->tea, 'type' => 'adjustment_out', 'qty' => '1', 'reason' => 'Damaged pack'], $this->actor);
        $cat = (new ExpenseService($this->db, $this->clock))->createCategory('Int Rent', $this->actor);
        $exp = (new ExpenseService($this->db, $this->clock))->create(['expense_category_id' => (string) $cat, 'financial_account_id' => (string) $this->cash,
            'expense_date' => '2026-11-28', 'description' => 'Stall rent', 'amount' => '500', 'payment_method' => 'cash', 'reference_no' => ''], null, $this->actor);

        $this->assertSame(47, $this->stock(), '50 in, 5 in and reversed, 4 sold and voided, 2 sold, 1 damaged');
        $this->assertSame('3700.00', $this->funds(), '5000 − 1000 supplier + 400 − 400 (void) + 200 − 500 expense');
        $problems = array_values(array_filter((new IntegrityService($this->db))->run(), static fn ($c) => !$c['ok']));
        $this->assertSame([], array_map(static fn ($c) => $c['label'] . ': ' . $c['detail'], $problems), 'every consistency check passes');
        $this->assertTrue($exp > 0);
    }
}
