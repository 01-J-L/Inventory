<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database;
use App\Exceptions\ValidationException;
use App\Services\AuditService;
use App\Services\DistributorSaleService;
use App\Services\DistributorService;
use App\Services\FinanceService;
use App\Services\InventoryService;
use App\Services\PermissionService;
use App\Services\ProductService;
use App\Services\SaleService;
use App\Services\SettingsService;
use DateTimeImmutable;
use DomainException;
use PDOException;
use Tests\TestCase;
use Tests\TestDatabase;

/**
 * Phase 2 of the 0011 brief: Naturganic → distributor sales, and the
 * distributor's own (downstream) sales, kept strictly apart.
 */
final class DistributorDownstreamTest extends TestCase
{
    private Database $db;
    private int $actor;
    private int $cash;
    private DistributorService $dist;
    private SaleService $sales;
    private DistributorSaleService $down;
    private ProductService $products;
    private string $now = '2026-11-20 02:00:00 UTC';

    public function setUp(): void
    {
        $this->db = TestDatabase::get();
        $this->db->pdo()->beginTransaction();
        SettingsService::useDatabase($this->db);
        SettingsService::clearCache();
        PermissionService::useDatabase($this->db);
        AuditService::useDatabase($this->db);
        $clock = fn () => new DateTimeImmutable($this->now);
        $this->actor = $this->db->insert('users', [
            'business_id' => 1,
            'role_id' => (int) $this->db->fetchValue("SELECT id FROM roles WHERE code = 'finance'"),
            'username' => 'down_fin', 'email' => 'down_fin@example.test', 'full_name' => 'Down Finance',
            'password_hash' => password_hash('x-Long-Pass-2026', PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
        $this->cash = (new FinanceService($this->db, $clock))->createAccount(['name' => 'Down Till', 'account_type' => 'cash'], $this->actor);
        $this->dist = new DistributorService($this->db, $clock);
        $this->sales = new SaleService($this->db, $clock);
        $this->down = new DistributorSaleService($this->db, $clock);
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

    private function distributor(string $type = 'distributor'): int
    {
        return $this->dist->create(['name' => 'Down ' . bin2hex(random_bytes(3)), 'distributor_type' => $type, 'credit_allowed' => '1'], $this->actor);
    }

    private function product(string $price = '150.00', ?string $dprice = null, int $stock = 100, string $cost = '100.00'): int
    {
        $id = $this->products->create(['name' => 'Down P ' . bin2hex(random_bytes(3)), 'unit' => 'bottle', 'cost_price' => $cost,
            'selling_price' => $price, 'distributor_price' => $dprice ?? '', 'reorder_level' => '1', 'status' => 'active'], $this->actor);
        (new InventoryService($this->db))->adjust(['product_id' => (string) $id, 'type' => 'opening', 'qty' => (string) $stock, 'unit_cost' => $cost, 'reason' => 'Opening'], $this->actor);
        return $id;
    }

    /** Naturganic sells to a customer. @param list<array{0:int,1:int,2?:string}> $lines */
    private function sell(?int $distributor, array $lines, string $paid = '', string $orderDiscount = ''): int
    {
        $d = $distributor ? $this->db->fetch('SELECT * FROM distributors WHERE id = ?', [$distributor]) : null;
        $items = [];
        foreach ($lines as $l) {
            $p = $this->db->fetch('SELECT * FROM products WHERE id = ?', [$l[0]]);
            $items[] = ['product_id' => (string) $l[0], 'qty' => (string) $l[1], 'discount' => $l[2] ?? '',
                'expected_price' => \App\Support\Money::fromCents(SaleService::unitPriceCents($p, $d))];
        }
        return $this->sales->checkout([
            'idempotency_key' => SaleService::newFormKey(), 'customer_type' => $distributor ? 'distributor' : 'walk_in',
            'distributor_id' => (string) ($distributor ?? ''), 'customer_name' => '', 'order_discount' => $orderDiscount,
            'amount_paid' => $paid, 'payment_method' => 'cash', 'financial_account_id' => (string) $this->cash,
            'amount_tendered' => '', 'reference_no' => '', 'remarks' => '', 'items' => $items,
        ], $this->actor)['id'];
    }

    /** Distributor sells to its own customer. @param list<array{0:int,1:int,2:string,3?:string}> $lines */
    private function downSale(int $distributor, array $lines, string $paid = '', string $discount = '', ?string $key = null): array
    {
        $items = array_map(static fn ($l) => ['product_id' => (string) $l[0], 'qty' => (string) $l[1], 'unit_price' => $l[2], 'discount' => $l[3] ?? ''], $lines);
        return $this->down->record([
            'idempotency_key' => $key ?? SaleService::newFormKey(), 'distributor_id' => (string) $distributor, 'customer_name' => 'Aling Nena',
            'customer_contact' => '0917 000 0000', 'seller_name' => 'Lance (distributor)', 'items' => $items, 'discount' => $discount,
            'amount_paid' => $paid, 'payment_method' => 'cash', 'reference_no' => '', 'remarks' => '',
        ], $this->actor);
    }

    private function held(int $d, int $p): array
    {
        $r = $this->db->fetch('SELECT qty, avg_cost FROM distributor_inventory WHERE distributor_id = ? AND product_id = ?', [$d, $p]);
        return $r === null ? [0, '0.0000'] : [(int) $r['qty'], (string) $r['avg_cost']];
    }

    /** @return array<string, string|int> Naturganic-side totals that downstream sales must never touch */
    private function naturganicSnapshot(): array
    {
        return [
            'orders' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM sales_orders'),
            'revenue' => (string) $this->db->fetchValue("SELECT COALESCE(SUM(total), 0) FROM sales_orders WHERE status = 'completed'"),
            'payments' => (string) $this->db->fetchValue("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'posted'"),
            'funds' => (string) $this->db->fetchValue("SELECT COALESCE(SUM(IF(direction = 'in', amount, -amount)), 0) FROM funds_transactions"),
            'stock' => (int) $this->db->fetchValue('SELECT COALESCE(SUM(stock_qty), 0) FROM products'),
            'moves' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM inventory_movements'),
        ];
    }

    // ------------------------------------------------------------------ A. Naturganic → distributor

    public function testSaleToDistributorMovesStockIntoTheDistributorsInventoryOnce(): void
    {
        $d = $this->distributor();
        $a = $this->product('150.00', '120.00');
        $b = $this->product('95.00');
        // a: 10 × 120 (distributor price) = 1,200; b: 10 × 95 − 50 = 900; subtotal 2,100, order discount 210 (10%).
        $so = $this->sell($d, [[$a, 10], [$b, 10, '50.00']], '1000.00', '210.00');
        $o = $this->db->fetch('SELECT subtotal, total, amount_paid, payment_status FROM sales_orders WHERE id = ?', [$so]);
        $this->assertSame(['2100.00', '1890.00', '1000.00', 'partial'], array_values($o));
        $this->assertSame('120.00', (string) $this->db->fetchValue('SELECT unit_price FROM sales_order_items WHERE sales_order_id = ? AND product_id = ?', [$so, $a]), 'distributor price applied');

        // Naturganic stock deducted once; distributor holds the units at the net price it paid.
        $this->assertSame(90, (int) $this->db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$a]));
        $this->assertSame([10, '108.0000'], $this->held($d, $a), '1,200 − 120 share of the discount = 1,080 ÷ 10');
        $this->assertSame([10, '81.0000'], $this->held($d, $b), '900 − 90 = 810 ÷ 10');
        $this->assertSame(2, (int) $this->db->fetchValue("SELECT COUNT(*) FROM distributor_inventory_movements m JOIN sales_order_items i ON i.id = m.source_id AND m.source_type = 'sales_order_items' WHERE i.sales_order_id = ? AND m.movement_type = 'transfer_in'", [$so]), 'traceable to the sale lines');
        // Distributor owes Naturganic the rest.
        $this->assertSame('890.00', $this->dist->balance($d));
    }

    public function testDistributorPriceOnlyForRegisteredDistributors(): void
    {
        $p = $this->product('150.00', '120.00');
        $walk = $this->sell(null, [[$p, 1]]);
        $direct = $this->sell($this->distributor('direct'), [[$p, 1]]);
        $this->assertSame('150.00', (string) $this->db->fetchValue('SELECT unit_price FROM sales_order_items WHERE sales_order_id = ?', [$walk]), 'walk-in pays retail');
        $this->assertSame('150.00', (string) $this->db->fetchValue('SELECT unit_price FROM sales_order_items WHERE sales_order_id = ?', [$direct]), 'direct channel pays retail');
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM distributor_inventory_movements m JOIN sales_order_items i ON i.id = m.source_id WHERE i.sales_order_id = ?', [$direct]), 'direct channel holds no distributor stock');

        // A cart priced at retail for a registered distributor is refused (price changed).
        $d = $this->distributor();
        $e = $this->assertThrows(ValidationException::class, fn () => $this->sales->checkout([
            'idempotency_key' => SaleService::newFormKey(), 'customer_type' => 'distributor', 'distributor_id' => (string) $d, 'amount_paid' => '0',
            'items' => [['product_id' => (string) $p, 'qty' => '1', 'expected_price' => '150.00']],
        ], $this->actor));
        $this->assertContains('changed to', implode(' ', array_merge(...array_values($e->errors()))));
    }

    // ------------------------------------------------------------------ B. Distributor → its customers

    public function testDownstreamSaleIsSeparateFromNaturganicRevenueStockAndCash(): void
    {
        $d = $this->distributor();
        $p = $this->product('150.00', '110.00');
        $this->sell($d, [[$p, 20]], '2200.00');
        $owedBefore = $this->dist->balance($d);
        $before = $this->naturganicSnapshot();

        // 5 × 150 − 30 line discount = 720, order discount 20 → 700; cost 5 × 110 = 550; profit 150. 300 collected now.
        $r = $this->downSale($d, [[$p, 5, '150.00', '30.00']], '300.00', '20.00');
        $s = $this->down->find($r['id']);
        $this->assertSame(['720.00', '20.00', '700.00', '550.00', '150.00', '300.00', '400.00', 'partial', 'Lance (distributor)', $this->actor],
            [$s['subtotal'], $s['discount'], $s['total'], $s['cost_total'], $s['gross_profit'], $s['amount_paid'], $s['balance_due'], $s['payment_status'], $s['seller_name'], (int) $s['encoded_by']]);
        $this->assertTrue((bool) preg_match('/^DS-20261120-\d{4}$/', (string) $s['sale_number']), 'own DS- numbering');
        $line = $this->down->items($r['id'])[0];
        $this->assertSame(['150.00', '110.0000', '720.00', '550.00', '170.00'], [$line['unit_price'], $line['unit_cost'], $line['line_total'], $line['line_cost'], $line['line_profit']]);

        // Only the distributor's stock moved; nothing on Naturganic's side changed.
        $this->assertSame([15, '110.0000'], $this->held($d, $p));
        $this->assertSame($before, $this->naturganicSnapshot(), 'no Naturganic revenue, payment, cash, stock or movement');
        $this->assertSame($owedBefore, $this->dist->balance($d), 'customer collections are not payments to Naturganic');

        // Collect the rest, reverse a collection, collect again.
        $pid = $this->down->recordPayment($r['id'], ['amount_paid' => '400.00', 'payment_method' => 'gcash', 'reference_no' => 'GC-1'], $this->actor);
        $this->assertSame(['700.00', 'paid'], array_values($this->db->fetch('SELECT amount_paid, payment_status FROM distributor_sales WHERE id = ?', [$r['id']])));
        $this->assertThrows(ValidationException::class, fn () => $this->down->recordPayment($r['id'], ['amount_paid' => '1.00', 'payment_method' => 'cash'], $this->actor), 'nothing left to collect');
        $this->down->reversePayment($r['id'], $pid, 'Bounced transfer', $this->actor);
        $this->assertSame(['300.00', 'partial'], array_values($this->db->fetch('SELECT amount_paid, payment_status FROM distributor_sales WHERE id = ?', [$r['id']])));
        $this->assertThrows(DomainException::class, fn () => $this->down->reversePayment($r['id'], $pid, 'Again', $this->actor), 'reversed once only');
        $this->assertSame($before, $this->naturganicSnapshot(), 'still nothing on the Naturganic side');

        // Totals for the module.
        $t = $this->down->search(['distributor' => (string) $d])['totals'];
        $this->assertSame(['700.00', '550.00', '150.00', '300.00', '400.00'], [$t['revenue'], $t['cost'], $t['profit'], $t['collected'], $t['receivable']]);
    }

    public function testOversellingAndSellingWithoutStockAreRefused(): void
    {
        $d = $this->distributor();
        $p = $this->product();
        $other = $this->product();
        $this->sell($d, [[$p, 3]], '');

        $e = $this->assertThrows(ValidationException::class, fn () => $this->downSale($d, [[$p, 4, '150.00']]));
        $this->assertContains('only 3', implode(' ', $e->errors()['items.0.qty']));
        $e = $this->assertThrows(ValidationException::class, fn () => $this->downSale($d, [[$other, 1, '150.00']]));
        $this->assertContains('has no', implode(' ', $e->errors()['items.0.qty']));
        $e = $this->assertThrows(ValidationException::class, fn () => $this->downSale($this->distributor('direct'), [[$p, 1, '150.00']]));
        $this->assertTrue(isset($e->errors()['distributor_id']), 'direct channel cannot record downstream sales');
        $e = $this->assertThrows(ValidationException::class, fn () => $this->down->record(['idempotency_key' => SaleService::newFormKey(), 'distributor_id' => (string) $d,
            'seller_name' => '', 'items' => [['product_id' => (string) $p, 'qty' => '1', 'unit_price' => 'abc']]], $this->actor));
        $this->assertTrue(isset($e->errors()['seller_name'], $e->errors()['items.0.unit_price']));

        $this->downSale($d, [[$p, 3, '150.00']]);
        $this->assertSame([0, '150.0000'], $this->held($d, $p), 'sold out (its cost is the ₱150 it paid Naturganic)');
        // The database itself refuses negative distributor stock.
        $this->assertThrows(PDOException::class, fn () => $this->db->insert('distributor_inventory_movements', ['business_id' => 1, 'distributor_id' => $d, 'product_id' => $p,
            'movement_type' => 'sale', 'qty_change' => -1, 'source_type' => 'x', 'source_id' => 1, 'created_by' => $this->actor]));
    }

    public function testDuplicateSubmissionReturnsTheSameSale(): void
    {
        $d = $this->distributor();
        $p = $this->product();
        $this->sell($d, [[$p, 5]]);
        $key = SaleService::newFormKey();
        $first = $this->downSale($d, [[$p, 2, '150.00']], '', '', $key);
        $second = $this->downSale($d, [[$p, 2, '150.00']], '', '', $key);
        $this->assertSame([$first['id'], false, true], [$second['id'], $first['duplicate'], $second['duplicate']]);
        $this->assertSame([3, '150.0000'], $this->held($d, $p), 'stock taken once');
    }

    public function testVoidingReturnsStockAndProtectsTheChain(): void
    {
        $d = $this->distributor();
        $p = $this->product();
        $so = $this->sell($d, [[$p, 10]]);
        $ds = $this->downSale($d, [[$p, 4, '150.00']], '600.00')['id'];

        // Naturganic cannot void its sale while the distributor has resold part of it.
        $e = $this->assertThrows(DomainException::class, fn () => $this->sales->void($so, 'Wrong customer', $this->actor));
        $this->assertContains('already resold', $e->getMessage());
        $this->assertSame('completed', (string) $this->db->fetchValue('SELECT status FROM sales_orders WHERE id = ?', [$so]), 'nothing changed');
        $this->assertSame([6, '150.0000'], $this->held($d, $p));

        // Void the downstream sale: stock back to the distributor, collections reversed.
        $this->down->void($ds, 'Customer returned all', $this->actor);
        $s = $this->down->find($ds);
        $this->assertSame(['voided', '0.00', 'unpaid'], [$s['status'], $s['amount_paid'], $s['payment_status']]);
        $this->assertSame('reversed', (string) $this->db->fetchValue('SELECT status FROM distributor_sale_payments WHERE distributor_sale_id = ?', [$ds]));
        $this->assertSame([10, '150.0000'], $this->held($d, $p));
        $this->assertThrows(DomainException::class, fn () => $this->down->void($ds, 'Again', $this->actor));
        $this->assertSame('0.00', $this->down->search(['distributor' => (string) $d])['totals']['revenue'], 'voided sales excluded');

        // Now the Naturganic sale can be voided: stock leaves the distributor and returns to Naturganic.
        $this->sales->void($so, 'Wrong customer', $this->actor);
        $this->assertSame([0, '150.0000'], $this->held($d, $p), 'empty keeps the last average');
        $this->assertSame(100, (int) $this->db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$p]));
        $this->assertSame(['transfer_in', 'sale', 'void_return', 'transfer_reversal'],
            array_column($this->db->fetchAll('SELECT movement_type FROM distributor_inventory_movements WHERE distributor_id = ? ORDER BY id', [$d]), 'movement_type'));
        $this->assertThrows(PDOException::class, fn () => $this->db->execute('UPDATE distributor_sales SET total = 1 WHERE id = ?', [$ds]), 'records immutable');
        $this->assertThrows(PDOException::class, fn () => $this->db->execute('DELETE FROM distributor_sale_items WHERE distributor_sale_id = ?', [$ds]));
    }

    public function testAverageCostAcrossSeveralPurchasesAndAdjustments(): void
    {
        $d = $this->distributor();
        $p = $this->product('150.00', '100.00');
        $this->sell($d, [[$p, 10]]);                      // 10 @ 100
        $this->sell($d, [[$p, 5, '50.00']]);               // 5 @ 90 (500 − 50)
        $this->assertSame([15, '96.6667'], $this->held($d, $p), '(1000 + 450) ÷ 15');
        $id = $this->downSale($d, [[$p, 3, '150.00']])['id'];
        $this->assertSame('96.6667', (string) $this->down->items($id)[0]['unit_cost']);
        $this->assertSame('290.00', (string) $this->down->items($id)[0]['line_cost'], 'ROUND(3 × 96.6667, 2)');

        $this->assertThrows(ValidationException::class, fn () => $this->down->adjust(['distributor_id' => (string) $d, 'product_id' => (string) $p, 'type' => 'adjustment_out', 'qty' => '1', 'reason' => ''], $this->actor));
        $this->down->adjust(['distributor_id' => (string) $d, 'product_id' => (string) $p, 'type' => 'adjustment_out', 'qty' => '2', 'reason' => 'Two bottles broke'], $this->actor);
        $this->assertSame([10, '96.6667'], $this->held($d, $p), 'removal keeps the average');
        $this->assertThrows(DomainException::class, fn () => $this->down->adjust(['distributor_id' => (string) $d, 'product_id' => (string) $this->product(), 'type' => 'adjustment_in', 'qty' => '5', 'reason' => 'Found stock'], $this->actor),
            'stock can only originate from Naturganic');
    }

    public function testDistributorWithStockCannotBecomeTheDirectChannel(): void
    {
        $d = $this->distributor();
        $this->sell($d, [[$this->product(), 1]]);
        $row = $this->dist->find($d);
        $e = $this->assertThrows(ValidationException::class, fn () => $this->dist->update($d, ['name' => $row['name'], 'distributor_type' => 'direct', 'credit_allowed' => '1'], $this->actor));
        $this->assertTrue(isset($e->errors()['distributor_type']));
    }

    // ------------------------------------------------------------------ bug fix: POS balance

    public function testPosBalanceCountsPaymentsOnAccount(): void
    {
        $d = $this->distributor();
        $p = $this->product();
        // Workbook style: a deposit on account first, then a sale on credit.
        $this->dist->receivePayment($d, ['amount' => '27715.00', 'payment_method' => 'cash', 'financial_account_id' => (string) $this->cash, 'apply' => '0'], $this->actor, $this->sales);
        $this->sell($d, [[$p, 10]], '0');
        $opt = array_values(array_filter($this->sales->distributorOptions(), static fn ($o) => (int) $o['id'] === $d))[0];
        $this->assertSame($this->dist->balance($d), number_format((float) $opt['balance'], 2, '.', ''), 'POS and distributor page agree');
        $this->assertSame('-26215.00', $this->dist->balance($d), 'credit, not "owes ₱1,500"');
    }
}
