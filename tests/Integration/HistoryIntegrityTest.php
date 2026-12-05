<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database;
use App\Services\AuditService;
use App\Services\InventoryService;
use App\Services\PermissionService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\ReportService;
use App\Services\SaleService;
use App\Services\SettingsService;
use App\Support\Money;
use DateTimeImmutable;
use DomainException;
use Tests\TestCase;
use Tests\TestDatabase;

/**
 * Brief, Phases 4 and 7: historical prices, costs, product details and stock
 * movements never change when the product changes, and every figure is
 * computed from the frozen transaction values.
 *
 * Scenarios follow the brief's own numbers: cost 100 -> 120, price 150 -> 180,
 * stock 100 -> sell 20 -> +10.
 */
final class HistoryIntegrityTest extends TestCase
{
    private Database $db;
    private ProductService $products;
    private InventoryService $inventory;
    private int $admin;
    private int $cashier;
    private int $cash;

    public function setUp(): void
    {
        $this->db = TestDatabase::get();
        $this->db->pdo()->beginTransaction();
        SettingsService::useDatabase($this->db);
        SettingsService::clearCache();
        PermissionService::useDatabase($this->db);
        AuditService::useDatabase($this->db);
        AuditService::forgetActors();
        $this->products = new ProductService($this->db);
        $this->inventory = new InventoryService($this->db);
        $role = fn (string $c): int => (int) $this->db->fetchValue('SELECT id FROM roles WHERE code = ?', [$c]);
        $sfx = bin2hex(random_bytes(3));
        $this->admin = $this->db->insert('users', ['role_id' => $role('admin'), 'username' => "hist_admin_{$sfx}", 'email' => "hist_admin_{$sfx}@example.test",
            'full_name' => 'History Admin', 'password_hash' => password_hash('x-Long-Pass-2026', PASSWORD_BCRYPT, ['cost' => 4])]);
        $this->cashier = $this->db->insert('users', ['role_id' => $role('finance'), 'username' => "hist_cash_{$sfx}", 'email' => "hist_cash_{$sfx}@example.test",
            'full_name' => 'History Cashier', 'password_hash' => password_hash('x-Long-Pass-2026', PASSWORD_BCRYPT, ['cost' => 4])]);
        $this->cash = $this->db->insert('financial_accounts', ['name' => 'Hist Till ' . $sfx, 'account_type' => 'cash']);
    }

    public function tearDown(): void
    {
        SettingsService::useDatabase(null);
        SettingsService::clearCache();
        PermissionService::useDatabase(null);
        AuditService::useDatabase(null);
        if ($this->db->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    private function sales(string $utc = '2026-01-01 02:00:00'): SaleService
    {
        return new SaleService($this->db, static fn () => new DateTimeImmutable($utc . ' UTC'));
    }

    /** Product A of the brief: cost 100, price 150, 100 in stock (opening count at cost 100). */
    private function productA(): int
    {
        $id = $this->products->create(['name' => 'Product A ' . bin2hex(random_bytes(2)), 'unit' => 'bottle', 'cost_price' => '100.00',
            'selling_price' => '150.00', 'reorder_level' => '5', 'status' => 'active'], $this->admin);
        $this->inventory->adjust(['product_id' => (string) $id, 'type' => 'opening', 'qty' => '100', 'unit_cost' => '100', 'reason' => 'Opening count'], $this->admin);
        return $id;
    }

    private function sell(int $productId, int $qty, string $utc = '2026-01-01 02:00:00', ?int $actor = null): int
    {
        $price = (string) $this->db->fetchValue('SELECT selling_price FROM products WHERE id = ?', [$productId]);
        $r = $this->sales($utc)->checkout([
            'idempotency_key' => SaleService::newFormKey(), 'customer_type' => 'walk_in', 'customer_name' => '', 'distributor_id' => '',
            'order_discount' => '', 'amount_paid' => '', 'payment_method' => 'cash', 'financial_account_id' => (string) $this->cash,
            'amount_tendered' => '', 'reference_no' => '', 'remarks' => '',
            'items' => [['product_id' => (string) $productId, 'qty' => (string) $qty, 'expected_price' => $price, 'discount' => '']],
        ], $actor ?? $this->cashier);
        return $r['id'];
    }

    /** @return array<string, mixed> */
    private function line(int $orderId): array
    {
        return $this->db->fetch('SELECT * FROM sales_order_items WHERE sales_order_id = ?', [$orderId]) ?? [];
    }

    private function edit(int $id, array $changes, string $reason = ''): array
    {
        $p = $this->products->find($id);
        $input = array_map(static fn ($v) => $v === null ? '' : (string) $v, array_intersect_key($p, array_flip(ProductService::EDITABLE)));
        return $this->products->update($id, $changes + $input + ['change_reason' => $reason], $this->admin);
    }

    // ------------------------------------------------------------ test case 1

    public function testNormalSaleTotalsStockAndProfit(): void
    {
        $a = $this->productA();
        $order = $this->sell($a, 3);
        $o = $this->db->fetch('SELECT * FROM sales_orders WHERE id = ?', [$order]);
        $this->assertSame('450.00', $o['total']);
        $this->assertSame('450.00', $o['amount_paid']);
        $this->assertSame('0.00', $o['balance_due']);
        $this->assertSame('paid', $o['payment_status']);
        $l = $this->line($order);
        $this->assertSame('300.00', $l['line_cost'], 'COGS = 3 x 100');
        $this->assertSame('150.00', $l['line_profit'], 'profit = 450 - 300');
        $this->assertSame(97, (int) $this->db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$a]));
        $m = $this->db->fetch("SELECT * FROM inventory_movements WHERE source_type = 'sales_order_items' AND source_id = ?", [(int) $l['id']]);
        $this->assertSame(-3, (int) $m['qty_change']);
        $this->assertSame(100, (int) $m['balance_before']);
        $this->assertSame(97, (int) $m['balance_after']);
        $this->assertSame('450.00', (string) $this->db->fetchValue(
            "SELECT SUM(amount) FROM funds_transactions WHERE source_type = 'payments' AND source_id IN (SELECT id FROM payments WHERE sales_order_id = ?)", [$order]
        ), 'payment posted to the money ledger');
    }

    // ------------------------------------------------------------ scenarios 1, 2 / test cases 2, 3

    public function testPriceAndCostChangesNeverRewriteHistory(): void
    {
        $a = $this->productA();
        $first = $this->sell($a, 10, '2026-01-01 02:00:00');
        $before = $this->line($first);

        // January 8: cost 100 -> 120 (with stock received at 120) and price 150 -> 180.
        $this->edit($a, ['cost_price' => '120.00', 'selling_price' => '180.00'], 'Supplier increase');
        $this->assertTrue((int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'product.updated' AND entity_id = ?", [$a]) === 1);
        $po = (new PurchaseService($this->db, static fn () => new DateTimeImmutable('2026-01-08 02:00:00 UTC')))->create([
            'idempotency_key' => PurchaseService::newFormKey(),
            'supplier_id' => (string) $this->db->insert('suppliers', ['name' => 'Sup ' . bin2hex(random_bytes(2))]),
            'purchase_date' => '2026-01-08', 'supplier_invoice_no' => '', 'discount' => '', 'remarks' => '',
            'items' => [['product_id' => (string) $a, 'qty' => '90', 'unit_cost' => '120.00', 'discount' => '']],
        ], $this->admin);
        $this->assertTrue($po['id'] > 0);
        $second = $this->sell($a, 10, '2026-01-08 03:00:00');

        $after = $this->line($first);
        foreach (['unit_price', 'unit_cost', 'line_total', 'line_cost', 'line_profit', 'product_name', 'product_sku'] as $k) {
            $this->assertSame($before[$k], $after[$k], "first sale {$k} unchanged");
        }
        $this->assertSame('150.00', $after['unit_price']);
        $this->assertSame('100.0000', $after['unit_cost']);
        $this->assertSame('500.00', $after['line_profit'], '10 x (150 - 100)');

        $new = $this->line($second);
        $this->assertSame('180.00', $new['unit_price'], 'new sale uses the new price');
        // Average after receiving 90 at 120 onto 90 left at 100: (90x100 + 90x120) / 180 = 110.
        $this->assertSame('110.0000', $new['unit_cost'], 'new sale uses the cost in force (moving average)');
        $this->assertSame('700.00', $new['line_profit'], '10 x (180 - 110)');

        // January report still shows the January 1 sale at its own price and cost.
        $r = new ReportService($this->db, static fn () => new DateTimeImmutable('2026-01-31 02:00:00 UTC'));
        $day1 = $r->run('sales-daily', $r->normalise('sales-daily', ['from' => '2026-01-01', 'to' => '2026-01-01']));
        $this->assertSame('1500.00', $day1['totals']['net']);
        $this->assertSame('1000.00', $day1['totals']['cost']);
        $this->assertSame('500.00', $day1['totals']['profit']);

        // Effective-dated price history: the old and the new price, newest first.
        $hist = $this->products->priceHistory($a);
        $this->assertSame('180.00', $hist[0]['selling_price']);
        $this->assertSame('Supplier increase', $hist[0]['reason']);
        $this->assertSame('150.00', $hist[1]['selling_price']);
        $this->assertThrows(\PDOException::class, fn () => $this->db->execute('UPDATE product_price_history SET selling_price = 1 WHERE product_id = ?', [$a]));
        $this->assertThrows(\PDOException::class, fn () => $this->db->execute('DELETE FROM product_price_history WHERE product_id = ?', [$a]));
    }

    // ------------------------------------------------------------ scenario 4

    public function testRenamingAProductKeepsTheOldNameOnPastReceipts(): void
    {
        $a = $this->productA();
        $order = $this->sell($a, 1);
        $oldName = (string) $this->db->fetchValue('SELECT name FROM products WHERE id = ?', [$a]);
        $oldSku = (string) $this->db->fetchValue('SELECT sku FROM products WHERE id = ?', [$a]);
        $this->edit($a, ['name' => 'Renamed ' . bin2hex(random_bytes(2)), 'sku' => 'RN-' . strtoupper(bin2hex(random_bytes(2))), 'unit' => 'pack']);

        $items = $this->sales()->items($order);
        $this->assertSame($oldName, $items[0]['product_name'], 'receipt keeps the name it was sold under');
        $this->assertSame($oldSku, $items[0]['sku']);
        $this->assertSame('bottle', $items[0]['unit']);
        $this->assertTrue($items[0]['current_product_name'] !== $oldName, 'current name available for display');
        $this->assertThrows(\PDOException::class, fn () => $this->db->execute("UPDATE sales_order_items SET product_name = 'x' WHERE sales_order_id = ?", [$order]));
    }

    public function testDirectInsertWithoutSnapshotStillGetsOne(): void
    {
        $a = $this->productA();
        $order = $this->sell($a, 1);
        $this->assertSame(
            (string) $this->db->fetchValue('SELECT name FROM products WHERE id = ?', [$a]),
            (string) $this->db->fetchValue('SELECT product_name FROM sales_order_items WHERE sales_order_id = ?', [$order])
        );
        $po = $this->db->insert('purchases', ['po_number' => 'PO-T-' . bin2hex(random_bytes(3)), 'supplier_id' => $this->db->insert('suppliers', ['name' => 'S ' . bin2hex(random_bytes(2))]),
            'purchase_date' => '2026-01-02', 'subtotal' => '100.00', 'discount' => '0.00', 'total' => '100.00', 'created_by' => $this->admin]);
        $this->db->insert('purchase_items', ['purchase_id' => $po, 'product_id' => $a, 'qty' => 1, 'unit_cost' => '100.00', 'discount' => '0.00', 'line_total' => '100.00']);
        $this->assertTrue((string) $this->db->fetchValue('SELECT product_sku FROM purchase_items WHERE purchase_id = ?', [$po]) !== '', 'trigger filled the snapshot');
    }

    // ------------------------------------------------------------ scenario 3 / test case 4

    public function testAdjustmentHistoryAndPhysicalCount(): void
    {
        $a = $this->productA();            // +100
        $this->sell($a, 20);               // -20
        $this->inventory->adjust(['product_id' => (string) $a, 'type' => 'adjustment_in', 'qty' => '10', 'reason' => 'Found in back room'], $this->admin);
        $this->assertSame(90, (int) $this->db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$a]));

        // Brief scenario 3: the Administrator sets the quantity to 150 after a count.
        $mid = $this->inventory->adjust(['product_id' => (string) $a, 'type' => 'count', 'qty' => '150', 'reason' => 'Year-end count'], $this->admin);
        $m = $this->db->fetch('SELECT * FROM inventory_movements WHERE id = ?', [$mid]);
        $this->assertSame('adjustment_in', $m['movement_type']);
        $this->assertSame(90, (int) $m['balance_before'], 'quantity before');
        $this->assertSame(150, (int) $m['balance_after'], 'quantity after');
        $this->assertSame(60, (int) $m['qty_change'], 'difference');
        $this->assertContains('expected 90, counted 150, variance -60', (string) $m['reason']);
        $this->assertContains('Year-end count', (string) $m['reason']);
        $this->assertSame($this->admin, (int) $m['created_by'], 'who');
        $this->assertTrue($m['created_at'] !== null, 'when');
        $count = $this->db->fetch("SELECT * FROM audit_logs WHERE action = 'inventory.counted' AND entity_id = ? ORDER BY id DESC LIMIT 1", [$a]);
        $this->assertSame('admin', $count['actor_role'], 'role at the time of the action');

        $this->assertThrows(DomainException::class, fn () => $this->inventory->adjust(['product_id' => (string) $a, 'type' => 'count', 'qty' => '150', 'reason' => 'Recount'], $this->admin),
            'a count that matches records nothing');

        // Full history: opening, sale, adjustment, count — each with running balance; ledger = stock.
        $moves = $this->db->fetchAll('SELECT movement_type, qty_change, balance_before, balance_after FROM inventory_movements WHERE product_id = ? ORDER BY id', [$a]);
        $this->assertSame(['opening', 'sale', 'adjustment_in', 'adjustment_in'], array_column($moves, 'movement_type'));
        $this->assertSame([0, 100, 80, 90], array_map('intval', array_column($moves, 'balance_before')));
        $this->assertSame((int) $this->db->fetchValue('SELECT SUM(qty_change) FROM inventory_movements WHERE product_id = ?', [$a]),
            (int) $this->db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$a]), 'stock reconciles with the ledger');
        $this->assertThrows(\PDOException::class, fn () => $this->db->execute('UPDATE inventory_movements SET qty_change = 1 WHERE product_id = ?', [$a]));
    }

    // ------------------------------------------------------------ test case 5

    public function testVoidReversesStockAndMoneyAndStaysAuditable(): void
    {
        $a = $this->productA();
        $order = $this->sell($a, 5);
        $this->assertSame(95, (int) $this->db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$a]));
        $this->sales('2026-01-02 02:00:00')->void($order, 'Customer returned the items', $this->admin);

        $this->assertSame(100, (int) $this->db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$a]), 'stock returned');
        $o = $this->db->fetch('SELECT * FROM sales_orders WHERE id = ?', [$order]);
        $this->assertSame('voided', $o['status']);
        $this->assertSame('750.00', $o['total'], 'original amounts kept for audit');
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM sales_order_items WHERE sales_order_id = ?', [$order]), 'lines kept');
        $net = (string) $this->db->fetchValue(
            "SELECT SUM(IF(direction = 'in', amount, -amount)) FROM funds_transactions WHERE source_type = 'payments' AND source_id IN (SELECT id FROM payments WHERE sales_order_id = ?)", [$order]
        );
        $this->assertSame('0.00', $net, 'payment reversed in the money ledger');

        $r = new ReportService($this->db, static fn () => new DateTimeImmutable('2026-01-31 02:00:00 UTC'));
        $jan = $r->run('sales-daily', $r->normalise('sales-daily', ['from' => '2026-01-01', 'to' => '2026-01-02']));
        $this->assertSame('0.00', $jan['totals']['net'], 'voided sale excluded from sales');
        $this->assertSame(1, $jan['totals']['voided'], 'and counted as voided');
        $this->assertThrows(DomainException::class, fn () => $this->sales()->void($order, 'Second void attempt', $this->admin), 'no double void');
        $this->assertThrows(\PDOException::class, fn () => $this->db->execute('DELETE FROM sales_orders WHERE id = ?', [$order]));
    }

    // ------------------------------------------------------------ Phase 3: dashboard = report

    public function testOwnerDashboardFiguresEqualTheReports(): void
    {
        $a = $this->productA();
        $this->sell($a, 4, '2026-01-05 02:00:00');
        $clock = static fn () => new DateTimeImmutable('2026-01-05 08:00:00 UTC');
        $d = (new \App\Services\OwnerDashboardService($this->db, $clock))->build();
        $r = new ReportService($this->db, $clock);
        $fs = $r->run('financial-summary', $r->normalise('financial-summary', ['from' => '2026-01-01', 'to' => '2026-01-05']));
        $this->assertSame($fs['cards'][0][1], $d['periods']['month']['net_sales']);
        $this->assertSame($fs['cards'][1][1], $d['periods']['month']['gross_profit']);
        $this->assertSame($fs['cards'][3][1], $d['periods']['month']['net_profit']);
        $this->assertSame('600.00', $d['periods']['today']['net_sales']);
        $this->assertSame('400.00', $d['periods']['today']['cogs']);
        $this->assertSame('200.00', $d['periods']['today']['gross_profit']);
        $val = $r->run('inventory-valuation', $r->normalise('inventory-valuation', ['status' => 'all']));
        $this->assertSame($val['totals']['cost_value'], $d['position']['inventory'], 'inventory value matches the valuation report');
    }

    // ------------------------------------------------------------ money helpers

    public function testIntegerCostArithmetic(): void
    {
        $this->assertSame(1234567, Money::toUnits4('123.4567'));
        $this->assertSame(1234568, Money::toUnits4('123.45675'));
        $this->assertSame('123.4567', Money::fromUnits4(1234567));
        $this->assertSame(3, Money::divRound(5, 2));
        $this->assertSame(-3, Money::divRound(-5, 2));
        $this->assertSame(3704, Money::lineCostCents(3, 123456), 'ROUND(3 x 12.3456, 2) = 37.04');
        // 1/3 split that float rounding gets wrong at 4 decimals: (1 x 0.1 + 2 x 0.2) / 3 = 0.1667
        $this->assertSame('0.1667', number_format(InventoryService::weightedAverage(1, '0.1', 2, '0.2'), 4, '.', ''));
    }
}
