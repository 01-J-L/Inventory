<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database;
use App\Exceptions\ValidationException;
use App\Services\AuditService;
use App\Services\InventoryService;
use App\Services\PermissionService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\SettingsService;
use App\Services\SupplierService;
use App\Support\Money;
use DateTimeImmutable;
use DomainException;
use RuntimeException;
use Tests\TestCase;
use Tests\TestDatabase;

/**
 * Phase 7: stock-in. The completion requirement: stock goes up by exactly
 * what was received, and only when the whole purchase saves.
 */
final class PurchaseTest extends TestCase
{
    private Database $db;
    private PurchaseService $purchases;
    private ProductService $products;
    private int $actor;
    private int $supplier;
    private int $account;

    public function setUp(): void
    {
        $this->db = TestDatabase::get();
        $this->db->pdo()->beginTransaction();
        SettingsService::clearCache();
        PermissionService::useDatabase($this->db);
        AuditService::useDatabase($this->db);
        $this->purchases = $this->service();
        $this->products = new ProductService($this->db);
        $this->actor = (int) $this->db->insert('users', [
            'role_id' => (int) $this->db->fetchValue("SELECT id FROM roles WHERE code = 'warehouse'"),
            'username' => 'po_wh', 'email' => 'po_wh@example.test', 'full_name' => 'Po Warehouse',
            'password_hash' => password_hash('x-Long-Pass-2026', PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
        $this->supplier = (new SupplierService($this->db))->create(['name' => 'Test Supplier ' . bin2hex(random_bytes(2))], $this->actor);
        $this->account = (int) $this->db->insert('financial_accounts', ['name' => 'Test Cash ' . bin2hex(random_bytes(2)), 'account_type' => 'cash']);
    }

    public function tearDown(): void
    {
        PermissionService::useDatabase(null);
        AuditService::useDatabase(null);
        if ($this->db->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    private function service(?\Closure $beforeCommit = null): PurchaseService
    {
        // Fixed clock: 2026-11-28 10:00 Manila.
        return new PurchaseService($this->db, static fn () => new DateTimeImmutable('2026-11-28 02:00:00 UTC'), $beforeCommit);
    }

    private function product(string $name, array $extra = []): int
    {
        return $this->products->create($extra + ['name' => $name, 'reorder_level' => '5', 'status' => 'draft'], $this->actor);
    }

    private function stock(int $id): int
    {
        return (int) $this->db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$id]);
    }

    private function avg(int $id): string
    {
        return (string) $this->db->fetchValue('SELECT avg_cost FROM products WHERE id = ?', [$id]);
    }

    /** @param list<array{0: int, 1: string|int, 2: string, 3?: string}> $lines */
    private function input(array $lines, array $extra = []): array
    {
        $items = [];
        foreach ($lines as $l) {
            $items[] = ['product_id' => (string) $l[0], 'qty' => (string) $l[1], 'unit_cost' => $l[2], 'discount' => $l[3] ?? ''];
        }
        return $extra + [
            'supplier_id' => (string) $this->supplier,
            'purchase_date' => '2026-11-27',
            'supplier_invoice_no' => 'INV-' . bin2hex(random_bytes(3)),
            'remarks' => '',
            'discount' => '',
            'idempotency_key' => PurchaseService::newFormKey(),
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

    // ------------------------------------------------------------------ saving

    public function testPurchaseIncreasesStockAndRecordsEverything(): void
    {
        $a = $this->product('Stock A');
        $b = $this->product('Stock B');
        $r = $this->purchases->create($this->input([[$a, 50, '100.00'], [$b, '30', '60', '100']]), $this->actor);
        $this->assertFalse($r['duplicate']);

        $this->assertSame(50, $this->stock($a), 'stock A went up by 50');
        $this->assertSame(30, $this->stock($b), 'stock B went up by 30');

        $p = $this->purchases->find($r['id']);
        $this->assertSame('PO-20261128-0001', $p['po_number'], 'numbered by the Manila day of entry');
        $this->assertSame('6700.00', $p['subtotal'], '50×100 + (30×60 − 100)');
        $this->assertSame('6700.00', $p['total']);
        $this->assertSame('unpaid', $p['payment_status']);
        $this->assertSame($this->actor, (int) $p['created_by'], 'recorded by');
        $this->assertSame('Po Warehouse', $p['created_by_name']);

        $items = $this->purchases->items($r['id']);
        $this->assertSame(2, count($items));
        $this->assertSame('1700.00', $items[1]['line_total']);

        $moves = $this->db->fetchAll("SELECT product_id, movement_type, qty_change, unit_cost, created_by FROM inventory_movements WHERE source_type = 'purchase_items' AND source_id IN (?, ?) ORDER BY id",
            [(int) $items[0]['id'], (int) $items[1]['id']]);
        $this->assertSame(['purchase', 'purchase'], array_column($moves, 'movement_type'));
        $this->assertSame(['50', '30'], array_map('strval', array_column($moves, 'qty_change')));
        $this->assertSame('56.6667', $moves[1]['unit_cost'], 'line discount lowers the unit cost: 1700 / 30');
        $this->assertSame($this->actor, (int) $moves[0]['created_by']);
        $this->assertSame('100.0000', $this->avg($a));
        $this->assertSame('56.6667', $this->avg($b));
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'purchase.created' AND entity_id = ?", [$r['id']]));

        // Second purchase the same day takes the next number.
        $r2 = $this->purchases->create($this->input([[$a, 10, '130']]), $this->actor);
        $this->assertSame('PO-20261128-0002', $this->purchases->find($r2['id'])['po_number']);
        $this->assertSame(60, $this->stock($a), 'stock adds up across purchases');
        $this->assertSame('105.0000', $this->avg($a), '(50×100 + 10×130) / 60');
    }

    public function testWholePurchaseDiscountIsSharedIntoTheCost(): void
    {
        $a = $this->product('Disc A');
        $b = $this->product('Disc B');
        // Subtotal 1000 + 3000 = 4000, less 400 (10%) → costs 90 and 270 per unit.
        $r = $this->purchases->create($this->input([[$a, 10, '100'], [$b, 10, '300']], ['discount' => '400']), $this->actor);
        $p = $this->purchases->find($r['id']);
        $this->assertSame(['4000.00', '400.00', '3600.00'], [$p['subtotal'], $p['discount'], $p['total']]);
        $this->assertSame('90.0000', $this->avg($a));
        $this->assertSame('270.0000', $this->avg($b));
        $this->assertSame(90.0, PurchaseService::effectiveUnitCost(100000, 10, 400000, 360000));
    }

    public function testFailureAnywhereRollsBackEverything(): void
    {
        $a = $this->product('Rollback A');
        $before = [
            'purchases' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM purchases'),
            'items' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM purchase_items'),
            'moves' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM inventory_movements'),
            'audit' => (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'purchase.created'"),
        ];
        $failing = $this->service(static function (): void {
            throw new RuntimeException('Simulated failure after all rows were written');
        });
        $this->assertThrows(RuntimeException::class, fn () => $failing->create($this->input([[$a, 25, '80']]), $this->actor));
        $after = [
            'purchases' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM purchases'),
            'items' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM purchase_items'),
            'moves' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM inventory_movements'),
            'audit' => (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'purchase.created'"),
        ];
        $this->assertSame($before, $after, 'no purchase, line, movement or audit row survives');
        $this->assertSame(0, $this->stock($a), 'stock unchanged');
        $this->assertSame('0.0000', $this->avg($a), 'average cost unchanged');
    }

    public function testDoubleSubmitSavesOnce(): void
    {
        $a = $this->product('Twice A');
        $input = $this->input([[$a, 12, '50']]);
        $first = $this->purchases->create($input, $this->actor);
        $second = $this->purchases->create($input, $this->actor);
        $this->assertTrue($second['duplicate'], 'second submit recognised');
        $this->assertSame($first['id'], $second['id'], 'points to the same purchase');
        $this->assertSame(12, $this->stock($a), 'stock added once, not twice');
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM purchases WHERE supplier_id = ?', [$this->supplier]));
    }

    public function testSameSupplierInvoiceCannotBeEnteredTwice(): void
    {
        $a = $this->product('Inv A');
        $this->purchases->create($this->input([[$a, 1, '10']], ['supplier_invoice_no' => 'SI-777']), $this->actor);
        $e = $this->errors(fn () => $this->purchases->create($this->input([[$a, 1, '10']], ['supplier_invoice_no' => 'SI-777']), $this->actor));
        $this->assertContains('already recorded as PO-', $e['supplier_invoice_no']);
        $this->assertSame(1, $this->stock($a));
    }

    public function testValidation(): void
    {
        $a = $this->product('Val A');
        $gone = $this->product('Val Gone');
        $this->products->setStatus($gone, 'inactive', $this->actor);

        $e = $this->errors(fn () => $this->purchases->create($this->input([]), $this->actor));
        $this->assertTrue(isset($e['items']), 'at least one line');

        $e = $this->errors(fn () => $this->purchases->create($this->input([[$a, 0, '10'], [$a, 2, 'abc'], [$gone, 1, '5']]), $this->actor));
        $this->assertTrue(isset($e['items.0.qty']), 'qty ≥ 1');
        $this->assertContains('already listed', $e['items.1.product_id'] ?? '', 'same product twice');
        $this->assertTrue(isset($e['items.1.unit_cost']), 'cost must be an amount');
        $this->assertContains('inactive', $e['items.2.product_id'] ?? '', 'inactive product refused');

        $e = $this->errors(fn () => $this->purchases->create($this->input([[$a, 2, '10', '25']]), $this->actor));
        $this->assertTrue(isset($e['items.0.discount']), 'line discount ≤ line amount');
        $e = $this->errors(fn () => $this->purchases->create($this->input([[$a, 2, '10']], ['discount' => '20.01']), $this->actor));
        $this->assertTrue(isset($e['discount']), 'purchase discount ≤ subtotal');
        $e = $this->errors(fn () => $this->purchases->create($this->input([[$a, 1, '10']], ['purchase_date' => '2026-11-29']), $this->actor));
        $this->assertContains('future', $e['purchase_date']);
        $e = $this->errors(fn () => $this->purchases->create($this->input([[$a, 1, '10']], ['supplier_id' => '999999']), $this->actor));
        $this->assertTrue(isset($e['supplier_id']));
        $e = $this->errors(fn () => $this->purchases->create($this->input([[$a, 1, '10']], ['idempotency_key' => 'x']), $this->actor));
        $this->assertTrue(isset($e['form']), 'missing form key');

        $this->assertSame(0, $this->stock($a), 'nothing saved by any failed attempt');
    }

    public function testBlankRowsAreIgnoredAndFreeGoodsAllowed(): void
    {
        $a = $this->product('Blank A');
        $input = $this->input([[$a, 3, '0']]);
        $input['items'][] = ['product_id' => '', 'qty' => '', 'unit_cost' => '', 'discount' => ''];
        $r = $this->purchases->create($input, $this->actor);
        $p = $this->purchases->find($r['id']);
        $this->assertSame('0.00', $p['total']);
        $this->assertSame('paid', $p['payment_status'], 'nothing to pay');
        $this->assertSame(1, count($this->purchases->items($r['id'])));
        $this->assertSame(3, $this->stock($a));
    }

    public function testRecordsAreImmutable(): void
    {
        $a = $this->product('Frozen A');
        $r = $this->purchases->create($this->input([[$a, 5, '10']]), $this->actor);
        $this->assertThrows(\Throwable::class, fn () => $this->db->execute('UPDATE purchases SET total = 1 WHERE id = ?', [$r['id']]));
        $this->assertThrows(\Throwable::class, fn () => $this->db->execute('UPDATE purchase_items SET qty = 99 WHERE purchase_id = ?', [$r['id']]));
        $this->assertThrows(\Throwable::class, fn () => $this->db->execute('DELETE FROM purchases WHERE id = ?', [$r['id']]));
    }

    // ------------------------------------------------------------------ reversing

    public function testReversalTakesStockBackOutAndRestoresAverage(): void
    {
        $a = $this->product('Rev A');
        $this->purchases->create($this->input([[$a, 10, '100']]), $this->actor);
        $r = $this->purchases->create($this->input([[$a, 30, '120']]), $this->actor);
        $this->assertSame('115.0000', $this->avg($a));

        $this->purchases->reverse($r['id'], 'Entered the wrong invoice', $this->actor);
        $this->assertSame(10, $this->stock($a));
        $this->assertSame('100.0000', $this->avg($a), 'average back to before');
        $p = $this->purchases->find($r['id']);
        $this->assertSame('reversed', $p['status']);
        $this->assertSame('Entered the wrong invoice', $p['reversal_reason']);
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM inventory_movements WHERE movement_type = 'purchase_reversal' AND product_id = ?", [$a]));
        $this->assertThrows(DomainException::class, fn () => $this->purchases->reverse($r['id'], 'Again please', $this->actor), 'only once');
        $e = $this->errors(fn () => $this->purchases->reverse($r['id'], 'no', $this->actor));
        $this->assertTrue(isset($e['reversal_reason']), 'reason required');
        // A reversed invoice number may be entered again correctly.
        $inv = $p['supplier_invoice_no'];
        $this->purchases->create($this->input([[$a, 30, '120']], ['supplier_invoice_no' => $inv]), $this->actor);
        $this->assertSame(40, $this->stock($a));
    }

    public function testReversalRefusedWhenStockIsGone(): void
    {
        $a = $this->product('Sold A');
        $r = $this->purchases->create($this->input([[$a, 10, '50']]), $this->actor);
        (new InventoryService($this->db))->adjust(['product_id' => (string) $a, 'type' => 'adjustment_out', 'qty' => '4', 'reason' => 'Damaged'], $this->actor);
        $ex = $this->assertThrows(DomainException::class, fn () => $this->purchases->reverse($r['id'], 'Wrong supplier', $this->actor));
        $this->assertContains('only 6 left', $ex->getMessage());
        $this->assertSame(6, $this->stock($a), 'nothing changed');
        $this->assertSame('completed', $this->purchases->find($r['id'])['status']);
    }

    public function testAverageAfterRemovalMath(): void
    {
        $this->assertSame(100.0, PurchaseService::averageAfterRemoval(40, 115.0, 30, 120.0));
        $this->assertSame(115.0, PurchaseService::averageAfterRemoval(30, 115.0, 30, 120.0), 'empty: keep last average');
        $this->assertSame(0.0, PurchaseService::averageAfterRemoval(2, 1.0, 1, 50.0), 'never negative');
    }

    // ------------------------------------------------------------------ paying

    private function pay(int $purchaseId, string $amount, array $extra = []): int
    {
        return $this->purchases->recordPayment($purchaseId, $extra + [
            'amount' => $amount, 'financial_account_id' => (string) $this->account, 'payment_method' => 'cash',
            'payment_date' => '2026-11-28', 'reference_no' => '', 'remarks' => '',
        ], $this->actor);
    }

    public function testPaymentsUpdateStatusAndFunds(): void
    {
        $a = $this->product('Pay A');
        $r = $this->purchases->create($this->input([[$a, 10, '100']]), $this->actor);
        $pid = $this->pay($r['id'], '400');
        $p = $this->purchases->find($r['id']);
        $this->assertSame(['400.00', 'partial'], [$p['amount_paid'], $p['payment_status']]);
        $txn = $this->db->fetch("SELECT * FROM funds_transactions WHERE source_type = 'supplier_payments' AND source_id = ?", [$pid]);
        $this->assertSame(['out', '400.00', 'supplier_payment'], [$txn['direction'], $txn['amount'], $txn['txn_type']]);

        $e = $this->errors(fn () => $this->pay($r['id'], '600.01'));
        $this->assertContains('600.00', $e['amount'], 'cannot pay more than owed');
        $this->pay($r['id'], '600', ['payment_method' => 'gcash', 'reference_no' => 'GC-123']);
        $this->assertSame('paid', $this->purchases->find($r['id'])['payment_status']);
        $this->assertThrows(DomainException::class, fn () => $this->pay($r['id'], '1'), 'already fully paid');

        $e = $this->errors(fn () => $this->pay($r['id'], '1', ['payment_method' => 'bank_transfer']));
        $this->assertTrue(isset($e['reference_no']), 'reference needed for bank transfers');
    }

    public function testPaymentDateRules(): void
    {
        $a = $this->product('Date A');
        $r = $this->purchases->create($this->input([[$a, 1, '100']]), $this->actor);
        $e = $this->errors(fn () => $this->pay($r['id'], '10', ['payment_date' => '2026-11-29']));
        $this->assertContains('future', $e['payment_date']);
        $e = $this->errors(fn () => $this->pay($r['id'], '10', ['payment_date' => '2026-11-01']));
        $this->assertContains('before the purchase date', $e['payment_date']);
    }

    public function testPaymentReversalAndPurchaseReversalOrder(): void
    {
        $a = $this->product('Order A');
        $r = $this->purchases->create($this->input([[$a, 5, '100']]), $this->actor);
        $pid = $this->pay($r['id'], '500');
        $this->assertThrows(DomainException::class, fn () => $this->purchases->reverse($r['id'], 'Supplier cancelled', $this->actor), 'payments first');

        $this->purchases->reversePayment($r['id'], $pid, 'Cheque bounced', $this->actor);
        $p = $this->purchases->find($r['id']);
        $this->assertSame(['0.00', 'unpaid'], [$p['amount_paid'], $p['payment_status']]);
        $rev = $this->db->fetch("SELECT * FROM funds_transactions WHERE txn_type = 'reversal' AND source_id = ?", [$pid]);
        $this->assertSame('in', $rev['direction'], 'money back into the account');
        $net = (string) $this->db->fetchValue("SELECT SUM(CASE direction WHEN 'in' THEN amount ELSE -amount END) FROM funds_transactions WHERE financial_account_id = ?", [$this->account]);
        $this->assertSame('0.00', $net, 'account balance back to zero');
        $this->assertThrows(DomainException::class, fn () => $this->purchases->reversePayment($r['id'], $pid, 'Twice', $this->actor));

        $this->purchases->reverse($r['id'], 'Supplier cancelled', $this->actor);
        $this->assertSame(0, $this->stock($a));
        $this->assertThrows(DomainException::class, fn () => $this->pay($r['id'], '1'), 'no payments on a reversed purchase');
    }

    // ------------------------------------------------------------------ lists

    public function testSearchAndSupplierSummary(): void
    {
        $a = $this->product('List A');
        $r1 = $this->purchases->create($this->input([[$a, 2, '100']], ['supplier_invoice_no' => 'FIND-ME-1']), $this->actor);
        $r2 = $this->purchases->create($this->input([[$a, 3, '100']]), $this->actor);
        $this->pay($r1['id'], '200');
        $this->purchases->create($this->input([[$a, 1, '50']]), $this->actor);
        $this->purchases->reverse($r2['id'], 'Wrong qty entered', $this->actor);

        $found = $this->purchases->search(['q' => 'FIND-ME']);
        $this->assertSame(1, $found['total']);
        $all = $this->purchases->search(['supplier' => (string) $this->supplier]);
        $this->assertSame(3, $all['total']);
        $this->assertSame(250.0, (float) $all['totals']['amount'], 'reversed purchases excluded from totals');
        $this->assertSame(50.0, (float) $all['totals']['balance']);
        $this->assertSame(1, $this->purchases->search(['supplier' => (string) $this->supplier, 'payment' => 'unpaid'])['total']);
        $this->assertSame(1, $this->purchases->search(['supplier' => (string) $this->supplier, 'status' => 'reversed'])['total']);

        $s = $this->purchases->supplierSummary($this->supplier);
        $this->assertSame([2, '250.00', '200.00', '50.00'], [$s['purchases'], $s['amount'], $s['paid'], $s['balance']]);
    }

    public function testMoneyHelper(): void
    {
        $this->assertSame(123450, Money::toCents('1,234.50'));
        $this->assertSame(5667, Money::toCents('56.6667'), 'rounds half up from 4 decimals');
        $this->assertSame('0.30', Money::fromCents(Money::toCents('0.1') + Money::toCents('0.2')));
        $this->assertFalse(Money::isValid('-1'));
        $this->assertFalse(Money::isValid('1.234'));
        $this->assertTrue(Money::isValid('1,000.5'));
    }
}
