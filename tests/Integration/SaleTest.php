<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database;
use App\Exceptions\ValidationException;
use App\Services\AuditService;
use App\Services\InventoryService;
use App\Services\PermissionService;
use App\Services\ProductService;
use App\Services\SaleService;
use App\Services\SettingsService;
use DateTimeImmutable;
use DomainException;
use RuntimeException;
use Tests\TestCase;
use Tests\TestDatabase;

/**
 * Phase 8 completion test: the whole sale, failed payments, insufficient
 * stock, duplicate requests and rollback.
 */
final class SaleTest extends TestCase
{
    private Database $db;
    private SaleService $sales;
    private ProductService $products;
    private int $actor;
    private int $cash;
    private int $ewallet;
    private int $distributor;
    private int $noCredit;

    public function setUp(): void
    {
        $this->db = TestDatabase::get();
        $this->db->pdo()->beginTransaction();
        SettingsService::useDatabase($this->db);
        SettingsService::clearCache();
        PermissionService::useDatabase($this->db);
        AuditService::useDatabase($this->db);
        $this->sales = $this->service();
        $this->products = new ProductService($this->db);
        $this->actor = $this->db->insert('users', [
            'role_id' => (int) $this->db->fetchValue("SELECT id FROM roles WHERE code = 'finance'"),
            'username' => 'pos_fin', 'email' => 'pos_fin@example.test', 'full_name' => 'Pos Cashier',
            'password_hash' => password_hash('x-Long-Pass-2026', PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
        $this->cash = $this->db->insert('financial_accounts', ['name' => 'Till ' . bin2hex(random_bytes(2)), 'account_type' => 'cash']);
        $this->ewallet = $this->db->insert('financial_accounts', ['name' => 'GCash ' . bin2hex(random_bytes(2)), 'account_type' => 'ewallet']);
        $this->distributor = $this->db->insert('distributors', ['name' => 'Dist ' . bin2hex(random_bytes(2)), 'credit_allowed' => 1]);
        $this->noCredit = $this->db->insert('distributors', ['name' => 'Cash Only ' . bin2hex(random_bytes(2)), 'credit_allowed' => 0]);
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

    private function service(?\Closure $beforeCommit = null): SaleService
    {
        // Fixed clock: 2026-11-28 10:00 Manila.
        return new SaleService($this->db, static fn () => new DateTimeImmutable('2026-11-28 02:00:00 UTC'), $beforeCommit);
    }

    /** Active product with stock received at the given cost. */
    private function product(string $name, string $price, int $stock, string $cost = '60.00'): int
    {
        $id = $this->products->create(['name' => $name . ' ' . bin2hex(random_bytes(2)), 'unit' => 'bottle', 'cost_price' => $cost,
            'selling_price' => $price, 'reorder_level' => '2', 'status' => 'active'], $this->actor);
        if ($stock > 0) {
            (new InventoryService($this->db))->adjust(['product_id' => (string) $id, 'type' => 'opening', 'qty' => (string) $stock,
                'unit_cost' => $cost, 'reason' => 'Opening count'], $this->actor);
        }
        return $id;
    }

    private function stock(int $id): int
    {
        return (int) $this->db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$id]);
    }

    private function price(int $id): string
    {
        return (string) $this->db->fetchValue('SELECT selling_price FROM products WHERE id = ?', [$id]);
    }

    /** @param list<array{0: int, 1: int|string, 2?: string}> $lines */
    private function cart(array $lines, array $extra = []): array
    {
        $items = [];
        foreach ($lines as $l) {
            $items[] = ['product_id' => (string) $l[0], 'qty' => (string) $l[1], 'expected_price' => $this->price($l[0]), 'discount' => $l[2] ?? ''];
        }
        return $extra + [
            'idempotency_key' => SaleService::newFormKey(),
            'customer_type' => 'walk_in', 'customer_name' => '', 'distributor_id' => '',
            'order_discount' => '', 'amount_paid' => '', 'payment_method' => 'cash',
            'financial_account_id' => (string) $this->cash, 'amount_tendered' => '', 'reference_no' => '', 'remarks' => '',
            'items' => $items,
        ];
    }

    /** @return array<string, string> */
    private function errors(callable $fn): array
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            return array_map(static fn ($m) => implode(' ', (array) $m), $e->errors());
        }
        $this->assertTrue(false, 'expected a ValidationException');
        return [];
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        return [
            'orders' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM sales_orders'),
            'items' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM sales_order_items'),
            'payments' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM payments'),
            'funds' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM funds_transactions'),
            'moves' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM inventory_movements'),
            'audit' => (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action LIKE 'sale%'"),
        ];
    }

    // ---------------------------------------------------------------- the whole sale

    public function testWalkInCashSaleDoesEverything(): void
    {
        $a = $this->product('Tea', '150.00', 20, '100.00');
        $b = $this->product('Soap', '95.00', 10, '60.00');
        $r = $this->sales->checkout($this->cart([[$a, 3], [$b, 2, '10']], ['amount_tendered' => '1000', 'customer_name' => 'Ana']), $this->actor);
        $this->assertFalse($r['duplicate']);

        $o = $this->sales->find($r['id']);
        $this->assertSame('SO-20261128-0001', $o['order_number'], 'unique number for the Manila day');
        $this->assertSame(['630.00', '0.00', '630.00', '630.00', 'paid', 'completed'],
            [$o['subtotal'], $o['order_discount'], $o['total'], $o['amount_paid'], $o['payment_status'], $o['status']], '3×150 + (2×95 − 10)');
        $this->assertSame('Ana', $o['customer_name']);
        $this->assertSame('Pos Cashier', $o['cashier']);

        $this->assertSame(17, $this->stock($a), 'stock deducted: 20 − 3');
        $this->assertSame(8, $this->stock($b), 'stock deducted: 10 − 2');

        $items = $this->sales->items($r['id']);
        $this->assertSame(['150.00', '100.0000', '450.00', '300.00', '150.00'],
            [$items[0]['unit_price'], $items[0]['unit_cost'], $items[0]['line_total'], $items[0]['line_cost'], $items[0]['line_profit']], 'price and cost frozen, profit computed');
        $this->assertSame(['180.00', '120.00', '60.00'], [$items[1]['line_total'], $items[1]['line_cost'], $items[1]['line_profit']]);

        $pay = $this->sales->payments($r['id']);
        $this->assertSame(1, count($pay));
        $this->assertSame(['630.00', '1000.00', '370.00', 'cash'], [$pay[0]['amount'], $pay[0]['amount_tendered'], $pay[0]['change_due'], $pay[0]['payment_method']], 'change calculated');
        $f = $this->db->fetch("SELECT direction, amount, txn_type FROM funds_transactions WHERE source_type = 'payments' AND source_id = ?", [(int) $pay[0]['id']]);
        $this->assertSame(['in', '630.00', 'sale_payment'], [$f['direction'], $f['amount'], $f['txn_type']], 'money into the till');

        $moves = $this->db->fetchAll("SELECT movement_type, qty_change FROM inventory_movements WHERE source_type = 'sales_order_items' AND source_id IN (?, ?)",
            [(int) $items[0]['id'], (int) $items[1]['id']]);
        $this->assertSame(['sale', 'sale'], array_column($moves, 'movement_type'));
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'sale.completed' AND entity_id = ?", [$r['id']]));

        $r2 = $this->sales->checkout($this->cart([[$a, 1]]), $this->actor);
        $this->assertSame('SO-20261128-0002', $this->sales->find($r2['id'])['order_number']);
    }

    public function testDiscountsAndLimits(): void
    {
        $a = $this->product('Disc', '200.00', 10);
        $r = $this->sales->checkout($this->cart([[$a, 2, '40']], ['order_discount' => '60']), $this->actor);
        $o = $this->sales->find($r['id']);
        $this->assertSame(['360.00', '60.00', '300.00'], [$o['subtotal'], $o['order_discount'], $o['total']], '2×200 − 40 = 360, less 60');

        $e = $this->errors(fn () => $this->sales->checkout($this->cart([[$a, 1, '201']]), $this->actor));
        $this->assertTrue(isset($e['items.0.discount']), 'line discount ≤ line amount');
        $e = $this->errors(fn () => $this->sales->checkout($this->cart([[$a, 1]], ['order_discount' => '200.01']), $this->actor));
        $this->assertTrue(isset($e['order_discount']));

        $this->db->execute("UPDATE system_settings SET setting_value = '10' WHERE setting_key = 'sales.max_line_discount_pct'");
        SettingsService::clearCache();
        $e = $this->errors(fn () => $this->sales->checkout($this->cart([[$a, 1, '20.01']]), $this->actor));
        $this->assertContains('10%', $e['items.0.discount'], 'discount cap from settings');
        $this->sales->checkout($this->cart([[$a, 1, '20.00']]), $this->actor);
        $this->assertSame(7, $this->stock($a));
    }

    // ---------------------------------------------------------------- failed payments

    public function testFailedPaymentsSaveNothing(): void
    {
        $a = $this->product('Pay', '100.00', 10);
        $before = $this->counts();

        $e = $this->errors(fn () => $this->sales->checkout($this->cart([[$a, 2]], ['amount_paid' => '150']), $this->actor));
        $this->assertContains('paid in full', $e['amount_paid'], 'walk-in must pay in full');
        $e = $this->errors(fn () => $this->sales->checkout($this->cart([[$a, 2]], ['amount_tendered' => '199.99']), $this->actor));
        $this->assertContains('less than', $e['amount_tendered'], 'not enough cash handed over');
        $e = $this->errors(fn () => $this->sales->checkout($this->cart([[$a, 2]], ['payment_method' => 'gcash', 'financial_account_id' => (string) $this->ewallet]), $this->actor));
        $this->assertContains('reference', $e['reference_no'], 'GCash needs a reference');
        $e = $this->errors(fn () => $this->sales->checkout($this->cart([[$a, 2]], ['payment_method' => 'crypto']), $this->actor));
        $this->assertTrue(isset($e['payment_method']), 'unknown method');
        $e = $this->errors(fn () => $this->sales->checkout($this->cart([[$a, 2]], ['financial_account_id' => '999']), $this->actor));
        $this->assertTrue(isset($e['financial_account_id']), 'account must exist and be active');
        $e = $this->errors(fn () => $this->sales->checkout($this->cart([[$a, 2]], ['amount_paid' => '250']), $this->actor));
        $this->assertContains('more than', $e['amount_paid'], 'cannot apply more than the total');

        $this->db->execute("UPDATE system_settings SET setting_value = '[\"cash\"]' WHERE setting_key = 'sales.payment_methods'");
        SettingsService::clearCache();
        $e = $this->errors(fn () => $this->sales->checkout($this->cart([[$a, 2]], ['payment_method' => 'gcash', 'reference_no' => 'GC1']), $this->actor));
        $this->assertTrue(isset($e['payment_method']), 'method switched off in settings');

        $this->assertSame($before, $this->counts(), 'no order, line, payment, funds entry, movement or audit row');
        $this->assertSame(10, $this->stock($a), 'stock untouched');
    }

    public function testDistributorCreditRules(): void
    {
        $a = $this->product('Cred', '100.00', 10);
        $r = $this->sales->checkout($this->cart([[$a, 5]], ['customer_type' => 'distributor', 'distributor_id' => (string) $this->distributor, 'amount_paid' => '200']), $this->actor);
        $o = $this->sales->find($r['id']);
        $this->assertSame(['500.00', '200.00', '300.00', 'partial'], [$o['total'], $o['amount_paid'], $o['balance_due'], $o['payment_status']]);

        $r = $this->sales->checkout($this->cart([[$a, 1]], ['customer_type' => 'distributor', 'distributor_id' => (string) $this->distributor, 'amount_paid' => '0']), $this->actor);
        $this->assertSame('unpaid', $this->sales->find($r['id'])['payment_status'], 'fully on credit');
        $this->assertSame(0, count($this->sales->payments($r['id'])), 'no payment row for ₱0');

        $e = $this->errors(fn () => $this->sales->checkout($this->cart([[$a, 1]], ['customer_type' => 'distributor', 'distributor_id' => (string) $this->noCredit, 'amount_paid' => '50']), $this->actor));
        $this->assertContains('credit is not allowed', $e['amount_paid']);
        $this->db->execute("UPDATE system_settings SET setting_value = '0' WHERE setting_key = 'sales.allow_credit'");
        SettingsService::clearCache();
        $e = $this->errors(fn () => $this->sales->checkout($this->cart([[$a, 1]], ['customer_type' => 'distributor', 'distributor_id' => (string) $this->distributor, 'amount_paid' => '0']), $this->actor));
        $this->assertTrue(isset($e['amount_paid']), 'credit switched off for everyone');
        $e = $this->errors(fn () => $this->sales->checkout($this->cart([[$a, 1]], ['customer_type' => 'distributor', 'distributor_id' => '']), $this->actor));
        $this->assertTrue(isset($e['distributor_id']));
    }

    // ---------------------------------------------------------------- stock and prices

    public function testInsufficientStockIsRefused(): void
    {
        $a = $this->product('Low', '50.00', 3);
        $e = $this->errors(fn () => $this->sales->checkout($this->cart([[$a, 4]]), $this->actor));
        $this->assertContains('Only 3', $e['items.0.qty']);
        $this->assertSame(3, $this->stock($a));
        // Last line of defence: the database itself refuses negative stock.
        $this->assertThrows(\Throwable::class, fn () => $this->db->insert('inventory_movements', [
            'product_id' => $a, 'movement_type' => 'sale', 'qty_change' => -4, 'created_by' => $this->actor,
        ]));
        $this->sales->checkout($this->cart([[$a, 3]]), $this->actor);
        $this->assertSame(0, $this->stock($a), 'selling the last units is fine');
    }

    public function testPricesAreValidated(): void
    {
        $a = $this->product('Price', '120.00', 5);
        $cart = $this->cart([[$a, 1]]);
        $this->db->execute("UPDATE products SET selling_price = '130.00' WHERE id = ?", [$a]);
        $e = $this->errors(fn () => $this->sales->checkout($cart, $this->actor));
        $this->assertContains('changed to ₱130.00', $e['items.0.product_id'], 'stale cart price refused');

        $draft = $this->products->create(['name' => 'Draft ' . bin2hex(random_bytes(2)), 'reorder_level' => '1', 'status' => 'draft'], $this->actor);
        $e = $this->errors(fn () => $this->sales->checkout($this->cart([[$a, 1]], ['items' => [['product_id' => (string) $draft, 'qty' => '1', 'expected_price' => '0', 'discount' => '']]]), $this->actor));
        $this->assertContains('not available for sale', $e['items.0.product_id'], 'draft products cannot be sold');

        $e = $this->errors(fn () => $this->sales->checkout($this->cart([]), $this->actor));
        $this->assertContains('empty', $e['items']);
        $e = $this->errors(fn () => $this->sales->checkout($this->cart([[$a, 1], [$a, 1]]), $this->actor));
        $this->assertContains('twice', $e['items.1.product_id']);
    }

    // ---------------------------------------------------------------- duplicates and rollback

    public function testDuplicateRequestSellsOnce(): void
    {
        $a = $this->product('Dup', '80.00', 10);
        $cart = $this->cart([[$a, 4]]);
        $first = $this->sales->checkout($cart, $this->actor);
        $second = $this->sales->checkout($cart, $this->actor);
        $this->assertTrue($second['duplicate']);
        $this->assertSame($first['id'], $second['id']);
        $this->assertSame(6, $this->stock($a), 'stock deducted once');
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM payments WHERE sales_order_id = ?', [$first['id']]), 'paid once');
    }

    public function testFailureAnywhereRollsBackTheWholeSale(): void
    {
        $a = $this->product('Roll', '100.00', 10, '70.00');
        $before = $this->counts();
        $failing = $this->service(static function (): void {
            throw new RuntimeException('Simulated failure after the sale, payment and stock rows were written');
        });
        $this->assertThrows(RuntimeException::class, fn () => $failing->checkout($this->cart([[$a, 4]], ['amount_tendered' => '500']), $this->actor));
        $this->assertSame($before, $this->counts(), 'nothing survives');
        $this->assertSame(10, $this->stock($a), 'stock restored');
        $this->assertSame('70.0000', (string) $this->db->fetchValue('SELECT avg_cost FROM products WHERE id = ?', [$a]));
    }

    // ---------------------------------------------------------------- void

    public function testVoidReturnsStockAndReversesPayments(): void
    {
        $a = $this->product('Void', '150.00', 10, '100.00');
        $r = $this->sales->checkout($this->cart([[$a, 4]], ['customer_type' => 'distributor', 'distributor_id' => (string) $this->distributor, 'amount_paid' => '200']), $this->actor);
        $this->sales->recordPayment($r['id'], ['amount_paid' => '100', 'payment_method' => 'cash', 'financial_account_id' => (string) $this->cash], $this->actor);
        $this->assertSame(6, $this->stock($a));

        $e = $this->errors(fn () => $this->sales->void($r['id'], 'no', $this->actor));
        $this->assertTrue(isset($e['void_reason']), 'reason required');
        $this->sales->void($r['id'], 'Customer returned everything', $this->actor);

        $o = $this->sales->find($r['id']);
        $this->assertSame(['voided', 'Customer returned everything'], [$o['status'], $o['void_reason']]);
        $this->assertSame(10, $this->stock($a), 'stock returned');
        $this->assertSame('100.0000', (string) $this->db->fetchValue('SELECT avg_cost FROM products WHERE id = ?', [$a]), 'returned at the frozen cost');
        $this->assertSame(['reversed', 'reversed'], array_column($this->sales->payments($r['id']), 'status'), 'both payments reversed');
        $net = (string) $this->db->fetchValue("SELECT COALESCE(SUM(CASE direction WHEN 'in' THEN amount ELSE -amount END), 0) FROM funds_transactions WHERE financial_account_id = ?", [$this->cash]);
        $this->assertSame('0.00', $net, 'till back to zero');
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'sale.voided' AND entity_id = ?", [$r['id']]));
        $this->assertThrows(DomainException::class, fn () => $this->sales->void($r['id'], 'Again please', $this->actor), 'only once');
        $this->assertThrows(DomainException::class, fn () => $this->sales->recordPayment($r['id'], ['amount_paid' => '1', 'payment_method' => 'cash', 'financial_account_id' => (string) $this->cash], $this->actor));
    }

    public function testCompletedSalesCannotBeEditedOrDeleted(): void
    {
        $a = $this->product('Frozen', '10.00', 5);
        $r = $this->sales->checkout($this->cart([[$a, 1]]), $this->actor);
        $this->assertThrows(\Throwable::class, fn () => $this->db->execute('UPDATE sales_orders SET total = 1 WHERE id = ?', [$r['id']]));
        $this->assertThrows(\Throwable::class, fn () => $this->db->execute('DELETE FROM sales_orders WHERE id = ?', [$r['id']]));
        $this->assertThrows(\Throwable::class, fn () => $this->db->execute('DELETE FROM sales_order_items WHERE sales_order_id = ?', [$r['id']]));
        $this->assertThrows(\Throwable::class, fn () => $this->db->execute('UPDATE payments SET amount = 1 WHERE sales_order_id = ?', [$r['id']]));
    }

    // ---------------------------------------------------------------- later payments

    public function testLaterPaymentsOnDistributorBalance(): void
    {
        $a = $this->product('Later', '100.00', 10);
        $r = $this->sales->checkout($this->cart([[$a, 5]], ['customer_type' => 'distributor', 'distributor_id' => (string) $this->distributor, 'amount_paid' => '0']), $this->actor);
        $e = $this->errors(fn () => $this->sales->recordPayment($r['id'], ['amount_paid' => '500.01', 'payment_method' => 'cash', 'financial_account_id' => (string) $this->cash], $this->actor));
        $this->assertTrue(isset($e['amount_paid']), 'not more than the balance');
        $p1 = $this->sales->recordPayment($r['id'], ['amount_paid' => '300', 'payment_method' => 'gcash', 'reference_no' => 'GC-778', 'financial_account_id' => (string) $this->ewallet], $this->actor);
        $this->assertSame('partial', $this->sales->find($r['id'])['payment_status']);
        $this->sales->recordPayment($r['id'], ['amount_paid' => '200', 'payment_method' => 'cash', 'amount_tendered' => '500', 'financial_account_id' => (string) $this->cash], $this->actor);
        $this->assertSame('paid', $this->sales->find($r['id'])['payment_status']);
        $this->assertThrows(DomainException::class, fn () => $this->sales->recordPayment($r['id'], ['amount_paid' => '1', 'payment_method' => 'cash', 'financial_account_id' => (string) $this->cash], $this->actor));

        $this->sales->reversePayment($r['id'], $p1, 'Wrong GCash reference', $this->actor);
        $o = $this->sales->find($r['id']);
        $this->assertSame(['200.00', 'partial'], [$o['amount_paid'], $o['payment_status']]);

        $w = $this->sales->checkout($this->cart([[$a, 1]]), $this->actor);
        $pid = (int) $this->sales->payments($w['id'])[0]['id'];
        $this->assertThrows(DomainException::class, fn () => $this->sales->reversePayment($w['id'], $pid, 'Should void instead', $this->actor), 'walk-in stays paid; void it');
    }

    // ---------------------------------------------------------------- history

    public function testHistoryTotalsAndProfit(): void
    {
        $a = $this->product('Hist', '100.00', 20, '60.00');
        $this->sales->checkout($this->cart([[$a, 2]], ['customer_name' => 'Findable Buyer']), $this->actor);             // profit 80
        $r2 = $this->sales->checkout($this->cart([[$a, 3]], ['customer_type' => 'distributor', 'distributor_id' => (string) $this->distributor,
            'amount_paid' => '100', 'order_discount' => '30']), $this->actor);                                               // 300 − 30, profit 120 − 30
        $r3 = $this->sales->checkout($this->cart([[$a, 1]]), $this->actor);
        $this->sales->void($r3['id'], 'Rang up by mistake', $this->actor);

        $all = $this->sales->search(['from' => '2026-11-28', 'to' => '2026-11-28']);
        $this->assertSame(3, $all['total']);
        $this->assertSame(470.0, (float) $all['totals']['sales'], '200 + 270, voided excluded');
        $this->assertSame(300.0, (float) $all['totals']['collected']);
        $this->assertSame(170.0, (float) $all['totals']['receivable']);
        $this->assertSame(170.0, (float) $all['totals']['profit'], '80 + (120 − 30)');
        $this->assertSame(1, $this->sales->search(['q' => 'Findable'])['total']);
        $this->assertSame(1, $this->sales->search(['status' => 'voided', 'from' => '2026-11-28'])['total']);
        $this->assertSame(1, $this->sales->search(['payment' => 'partial', 'distributor' => (string) $this->distributor])['total']);
        $this->assertSame(0, $this->sales->search(['from' => '2026-11-29'])['total'], 'Manila date filter');
        $this->assertSame((int) $r2['id'], (int) $this->sales->search(['customer' => 'distributor', 'from' => '2026-11-28'])['data'][0]['id']);
    }

    public function testAllowedMethodsFollowSettings(): void
    {
        $this->assertSame(['cash', 'gcash', 'bank_transfer', 'cheque'], array_keys(SaleService::allowedMethods()));
        $this->db->execute("UPDATE system_settings SET setting_value = '[\"cash\",\"gcash\"]' WHERE setting_key = 'sales.payment_methods'");
        SettingsService::clearCache();
        $this->assertSame(['cash', 'gcash'], array_keys(SaleService::allowedMethods()));
    }
}
