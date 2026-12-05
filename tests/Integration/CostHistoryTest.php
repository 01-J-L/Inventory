<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database;
use App\Exceptions\ValidationException;
use App\Services\AuditService;
use App\Services\FinanceService;
use App\Services\PermissionService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\ReportService;
use App\Services\SaleService;
use App\Services\SettingsService;
use App\Services\SupplierService;
use App\Support\Cost;
use DateTimeImmutable;
use PDOException;
use Tests\TestCase;
use Tests\TestDatabase;

/**
 * Phase 3 of the 0011 brief: historical cost protection.
 *
 * Costing method (confirmed with the business): moving weighted average.
 * A sale freezes the average cost of the stock it takes; the product's cost
 * price is the default for future purchases (and for stock with no cost yet).
 * A manual cost edit never rewrites the cost of stock already held.
 */
final class CostHistoryTest extends TestCase
{
    private Database $db;
    private int $actor;
    private int $cash;
    private int $supplier;
    private ProductService $products;
    private string $now = '2026-11-02 02:00:00 UTC';

    public function setUp(): void
    {
        $this->db = TestDatabase::get();
        $this->db->pdo()->beginTransaction();
        SettingsService::useDatabase($this->db);
        SettingsService::clearCache();
        PermissionService::useDatabase($this->db);
        AuditService::useDatabase($this->db);
        $this->actor = $this->db->insert('users', [
            'business_id' => 1,
            'role_id' => (int) $this->db->fetchValue("SELECT id FROM roles WHERE code = 'owner'"),
            'username' => 'cost_owner', 'email' => 'cost_owner@example.test', 'full_name' => 'Cost Owner',
            'password_hash' => password_hash('x-Long-Pass-2026', PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
        $fin = new FinanceService($this->db, $this->clock());
        $this->cash = $fin->createAccount(['name' => 'Cost Till', 'account_type' => 'cash'], $this->actor);
        $this->supplier = (new SupplierService($this->db))->create(['name' => 'Cost Supplier'], $this->actor);
        $this->products = new ProductService($this->db);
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

    private function clock(): \Closure
    {
        return fn () => new DateTimeImmutable($this->now);
    }

    private function product(string $cost = '100.00', string $price = '150.00'): int
    {
        return $this->products->create(['name' => 'Cost Tea ' . bin2hex(random_bytes(2)), 'unit' => 'pack', 'cost_price' => $cost,
            'selling_price' => $price, 'reorder_level' => '1', 'status' => 'active'], $this->actor);
    }

    private function purchase(int $product, int $qty, string $cost): int
    {
        return (new PurchaseService($this->db, $this->clock()))->create([
            'idempotency_key' => PurchaseService::newFormKey(), 'supplier_id' => (string) $this->supplier, 'purchase_date' => substr($this->now, 0, 10),
            'supplier_invoice_no' => '', 'discount' => '', 'remarks' => '', 'amount_paid' => '', 'payment_method' => 'cash',
            'financial_account_id' => '', 'reference_no' => '',
            'items' => [['product_id' => (string) $product, 'qty' => (string) $qty, 'unit_cost' => $cost, 'discount' => '']],
        ], $this->actor)['id'];
    }

    private function sell(int $product, int $qty): int
    {
        $price = (string) $this->db->fetchValue('SELECT selling_price FROM products WHERE id = ?', [$product]);
        return (new SaleService($this->db, $this->clock()))->checkout([
            'idempotency_key' => SaleService::newFormKey(), 'customer_type' => 'walk_in', 'customer_name' => '', 'distributor_id' => '',
            'order_discount' => '', 'amount_paid' => '', 'payment_method' => 'cash', 'financial_account_id' => (string) $this->cash,
            'amount_tendered' => '', 'reference_no' => '', 'remarks' => '',
            'items' => [['product_id' => (string) $product, 'qty' => (string) $qty, 'expected_price' => $price, 'discount' => '']],
        ], $this->actor)['id'];
    }

    /** @return array<string, string> */
    private function line(int $sale): array
    {
        return $this->db->fetch('SELECT unit_price, unit_cost, line_total, line_cost, line_profit FROM sales_order_items WHERE sales_order_id = ?', [$sale]);
    }

    /** @param array<string, string> $over */
    private function edit(int $id, array $over): array
    {
        $p = $this->db->fetch('SELECT * FROM products WHERE id = ?', [$id]);
        $input = ['name' => $p['name'], 'sku' => $p['sku'], 'unit' => $p['unit'], 'cost_price' => (string) $p['cost_price'],
            'selling_price' => (string) $p['selling_price'], 'distributor_price' => (string) ($p['distributor_price'] ?? ''),
            'reorder_level' => (string) $p['reorder_level'], 'status' => $p['status']];
        return $this->products->update($id, $over + $input, $this->actor);
    }

    private function report(string $slug, string $from, string $to): array
    {
        $r = new ReportService($this->db, $this->clock());
        return $r->run($slug, $r->normalise($slug, ['from' => $from, 'to' => $to]));
    }

    /**
     * The brief's exact scenario (steps 1-14). Stock bought at ₱100 is sold
     * out, the cost price changes to ₱120, stock is bought at the new ₱120
     * default, and the new sale carries ₱120 while everything before keeps
     * ₱100.
     */
    public function testBriefScenarioOldSalesKeepOldCostNewSaleUsesNewCost(): void
    {
        // 1-2. Product with ₱100 cost; buy inventory.
        $p = $this->product('100.00', '150.00');
        $this->purchase($p, 10, '100.00');
        // 3-5. Two sales: receipt data and profit recorded.
        $s1 = $this->sell($p, 4);
        $s2 = $this->sell($p, 6);
        $old1 = $this->line($s1);
        $old2 = $this->line($s2);
        $this->assertSame(['150.00', '100.0000', '600.00', '400.00', '200.00'], array_values($old1), 'sale 001 at ₱100 cost');
        $this->assertSame(['150.00', '100.0000', '900.00', '600.00', '300.00'], array_values($old2), 'sale 002 at ₱100 cost');
        $oldReport = $this->report('gross-profit', '2026-11-02', '2026-11-02');
        $oldReceipt = [(new SaleService($this->db))->find($s1), (new SaleService($this->db))->items($s1), (new SaleService($this->db))->payments($s1)];

        // 6. Cost changes to ₱120 (with reason and confirmation).
        $this->now = '2026-11-03 02:00:00 UTC';
        $changed = $this->edit($p, ['cost_price' => '120.00', 'price_change_reason' => 'Supplier price increase', 'confirm_cost_change' => '1']);
        $this->assertSame(['cost_price'], $changed);
        // New stock at the new default cost.
        $this->purchase($p, 10, (string) $this->db->fetchValue('SELECT cost_price FROM products WHERE id = ?', [$p]));

        // 7-8. The new sale uses ₱120.
        $s3 = $this->sell($p, 5);
        $this->assertSame(['150.00', '120.0000', '750.00', '600.00', '150.00'], array_values($this->line($s3)), 'sale 003 at ₱120 cost');

        // 9-11. Old sales, profit and receipts unchanged.
        $this->assertSame($old1, $this->line($s1), 'sale 001 still ₱100');
        $this->assertSame($old2, $this->line($s2), 'sale 002 still ₱100');
        $this->assertSame($oldReceipt, [(new SaleService($this->db))->find($s1), (new SaleService($this->db))->items($s1), (new SaleService($this->db))->payments($s1)], 'old receipt identical');

        // 12. The old period's report is unchanged.
        $again = $this->report('gross-profit', '2026-11-02', '2026-11-02');
        $this->assertSame($oldReport['rows'], $again['rows'], 'old report rows identical');
        $this->assertSame($oldReport['cards'], $again['cards'], 'old report totals identical');

        // 13. A report covering both days includes the new sale correctly.
        $both = $this->report('gross-profit', '2026-11-02', '2026-11-03');
        $cards = array_column($both['cards'], 1, 0);
        $this->assertSame(['2250.00', '1600.00', '650.00'], [(string) $cards['Net sales'], (string) $cards['Cost of goods sold'], (string) $cards['Gross profit']]);

        // 14. Inventory valued at what the remaining stock cost (5 × ₱120), not rewritten.
        $this->assertSame(['5', '120.0000'], array_map('strval', array_values($this->db->fetch('SELECT stock_qty, avg_cost FROM products WHERE id = ?', [$p]))));
        $val = $this->report('inventory-valuation', '2026-11-03', '2026-11-03');
        $row = array_values(array_filter($val['rows'], static fn ($r) => (int) ($r['qty'] ?? 0) === 5 && str_starts_with((string) $r['name'], 'Cost Tea')))[0];
        $this->assertSame('600.00', number_format((float) $row['cost_value'], 2, '.', ''));
        // Purchase lines keep their own frozen unit costs.
        $this->assertSame(['100.00', '120.00'], array_column($this->db->fetchAll('SELECT unit_cost FROM purchase_items WHERE product_id = ? ORDER BY id', [$p]), 'unit_cost'));
    }

    /** A manual cost edit never rewrites the cost of stock on hand (average-cost method preserved). */
    public function testManualCostChangeDoesNotRewriteTheCostOfStockOnHand(): void
    {
        $p = $this->product('100.00');
        $this->purchase($p, 10, '100.00');
        $this->edit($p, ['cost_price' => '120.00', 'price_change_reason' => 'Supplier quote for next order', 'confirm_cost_change' => '1']);

        $this->assertSame('100.0000', (string) $this->db->fetchValue('SELECT avg_cost FROM products WHERE id = ?', [$p]), 'average cost untouched');
        $s = $this->sell($p, 2);
        $this->assertSame('100.0000', $this->line($s)['unit_cost'], 'stock bought at ₱100 is sold at its ₱100 cost');
        $h = $this->db->fetch("SELECT old_value, new_value, reason, source, avg_cost_at_change, stock_at_change, changed_by FROM product_cost_history WHERE product_id = ? AND price_type = 'cost_price' ORDER BY id DESC LIMIT 1", [$p]);
        $this->assertSame(['100.00', '120.00', 'Supplier quote for next order', 'manual', '100.0000', 10, $this->actor],
            [$h['old_value'], $h['new_value'], $h['reason'], $h['source'], $h['avg_cost_at_change'], (int) $h['stock_at_change'], (int) $h['changed_by']]);

        // A real purchase at ₱120 then moves the average as the costing method says: (8×100 + 8×120) ÷ 16 = 110.
        $this->purchase($p, 8, '120.00');
        $this->assertSame('110.0000', (string) $this->db->fetchValue('SELECT avg_cost FROM products WHERE id = ?', [$p]));
        $this->assertSame('110.0000', $this->line($this->sell($p, 1))['unit_cost']);
    }

    public function testCostChangeNeedsAReasonAndConfirmationAndChangesNothingOtherwise(): void
    {
        $p = $this->product('100.00');
        $before = $this->db->fetch('SELECT * FROM products WHERE id = ?', [$p]);
        $rows = (int) $this->db->fetchValue('SELECT COUNT(*) FROM product_cost_history WHERE product_id = ?', [$p]);

        $e = $this->assertThrows(ValidationException::class, fn () => $this->edit($p, ['cost_price' => '120.00']));
        $this->assertTrue(isset($e->errors()['price_change_reason'], $e->errors()['confirm_cost_change']), 'both required');
        $e = $this->assertThrows(ValidationException::class, fn () => $this->edit($p, ['cost_price' => '120.00', 'price_change_reason' => 'Supplier increase']));
        $this->assertSame(['confirm_cost_change'], array_keys($e->errors()), 'confirmation still required');

        $this->assertSame($before, $this->db->fetch('SELECT * FROM products WHERE id = ?', [$p]), 'product unchanged');
        $this->assertSame($rows, (int) $this->db->fetchValue('SELECT COUNT(*) FROM product_cost_history WHERE product_id = ?', [$p]), 'no history row');

        // Selling price alone needs no confirmation; it is still recorded.
        $this->assertSame(['selling_price'], $this->edit($p, ['selling_price' => '165.00']));
        $h = $this->db->fetch("SELECT old_value, new_value, reason FROM product_cost_history WHERE product_id = ? AND price_type = 'selling_price' ORDER BY id DESC LIMIT 1", [$p]);
        $this->assertSame(['150.00', '165.00', 'Price updated (no reason given)'], array_values($h));
        // Changing the selling price never changes the cost price (and vice versa).
        $this->assertSame('100.00', (string) $this->db->fetchValue('SELECT cost_price FROM products WHERE id = ?', [$p]));
        $this->edit($p, ['cost_price' => '130.00', 'price_change_reason' => 'New supplier', 'confirm_cost_change' => '1']);
        $this->assertSame('165.00', (string) $this->db->fetchValue('SELECT selling_price FROM products WHERE id = ?', [$p]), 'selling price not auto-changed');
    }

    public function testHistoryRecordsCreationImportAndIsAppendOnly(): void
    {
        $p = $this->product('80.00', '120.00');
        $created = $this->db->fetchAll('SELECT price_type, old_value, new_value, source FROM product_cost_history WHERE product_id = ? ORDER BY price_type', [$p]);
        $this->assertSame([['cost_price', null, '80.00', 'created'], ['selling_price', null, '120.00', 'created']], array_map('array_values', $created));

        $row = $this->db->fetch('SELECT * FROM products WHERE id = ?', [$p]);
        $this->products->update($p, ['name' => $row['name'], 'sku' => $row['sku'], 'unit' => 'pack', 'cost_price' => '85.00', 'selling_price' => '120.00',
            'distributor_price' => '100.00', 'reorder_level' => '1', 'status' => 'active'], $this->actor, 'import', 'Excel import #7 (prices.xlsx)');
        $imp = $this->db->fetchAll("SELECT price_type, new_value, source, reason FROM product_cost_history WHERE product_id = ? AND source = 'import' ORDER BY price_type", [$p]);
        $this->assertSame([['cost_price', '85.00', 'import', 'Excel import #7 (prices.xlsx)'], ['distributor_price', '100.00', 'import', 'Excel import #7 (prices.xlsx)']], array_map('array_values', $imp));

        $page = $this->products->costHistory(['product' => (string) $p, 'type' => 'cost_price']);
        $this->assertSame(2, $page['total']);
        $this->assertSame(['85.00', '80.00'], array_column($page['data'], 'new_value'), 'newest first');
        $this->assertSame('Cost Owner', $page['data'][0]['changed_by_name']);

        $this->assertThrows(PDOException::class, fn () => $this->db->execute('UPDATE product_cost_history SET new_value = 1 WHERE product_id = ?', [$p]));
        $this->assertThrows(PDOException::class, fn () => $this->db->execute('DELETE FROM product_cost_history WHERE product_id = ?', [$p]));
    }

    /** 0012: a price typed directly into the database (phpMyAdmin) is recorded too; the app's own edit only once. */
    public function testDirectDatabasePriceChangesAreRecordedAndAppChangesOnlyOnce(): void
    {
        $p = $this->product('100.00', '150.00');
        $count = fn (): int => (int) $this->db->fetchValue('SELECT COUNT(*) FROM product_cost_history WHERE product_id = ?', [$p]);
        $this->purchase($p, 5, '100.00');
        $before = $count();
        $this->db->execute('UPDATE products SET cost_price = 104.00, selling_price = 155.00 WHERE id = ?', [$p]);
        $rows = $this->db->fetchAll("SELECT price_type, old_value, new_value, source, changed_by FROM product_cost_history WHERE product_id = ? AND source = 'database' ORDER BY price_type", [$p]);
        $this->assertSame([['cost_price', '100.00', '104.00', 'database', null], ['selling_price', '150.00', '155.00', 'database', null]], array_map('array_values', $rows));
        $this->assertSame($before + 2, $count());
        $this->assertSame('100.0000', (string) $this->db->fetchValue('SELECT avg_cost FROM products WHERE id = ?', [$p]), 'still never rewrites the stock cost');

        $this->edit($p, ['cost_price' => '110.00', 'price_change_reason' => 'Supplier increase', 'confirm_cost_change' => '1']);
        $this->assertSame($before + 3, $count(), 'one row for an application edit, not two');
        $this->assertSame(['manual', 'Supplier increase'], array_values($this->db->fetch('SELECT source, reason FROM product_cost_history WHERE product_id = ? ORDER BY id DESC LIMIT 1', [$p])));
        $this->assertSame(null, $this->db->fetchValue('SELECT @ngc_price_change_logged'), 'the marker is cleared after the edit');
        // Stock movements update products too (stock, average cost) but never record a price change.
        $this->purchase($p, 3, '110.00');
        $this->assertSame($before + 3, $count());
    }

    public function testExactCostArithmetic(): void
    {
        // 2 units at 10 and 1 at 20 → 13.3333..., and 1 at 10 + 2 at 20 → 16.6666... rounds half-up to 16.6667.
        $this->assertSame(133333, Cost::weightedAverage(2, 100000, 1, 200000));
        $this->assertSame(166667, Cost::weightedAverage(1, 100000, 2, 200000));
        $this->assertSame(500000, Cost::weightedAverage(3, 333333, 1, 1000000), '49.999975 → 50.0000');
        $this->assertSame('16.6667', Cost::fromUnits(166667));
        $this->assertSame(['0.1000', '0.3000'], [Cost::fromUnits(Cost::toUnits('0.1')), Cost::fromUnits(Cost::toUnits('0.1') + Cost::toUnits('0.2'))]);
        $this->assertSame(3333, Cost::lineCostCents(3, 111105), 'ROUND(3 × 11.1105, 2) = 33.33 (33.3315)');
        $this->assertSame(56667, Cost::toUnits('5.66666'), 'half-up on the 5th decimal');
        // Order discount ₱100 on a ₱1,000 order, line ₱400 for 3 units: (400 − 40) ÷ 3 = 120.0000
        $this->assertSame(1200000, Cost::netUnitCost(40000, 3, 10000, 100000));
        $this->assertThrows(\InvalidArgumentException::class, fn () => Cost::toUnits('1e5'));
    }
}
