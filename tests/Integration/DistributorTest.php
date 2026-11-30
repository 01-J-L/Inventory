<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Auth;
use App\Core\Database;
use App\Exceptions\ValidationException;
use App\Services\AuditService;
use App\Services\AuthService;
use App\Services\DistributorService;
use App\Services\InventoryService;
use App\Services\PermissionService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\SaleService;
use App\Services\SettingsService;
use App\Services\SupplierService;
use DateTimeImmutable;
use DomainException;
use Tests\TestCase;
use Tests\TestDatabase;

/**
 * Phase 9 completion test: profit calculations (from the cost frozen at the
 * time of sale) and distributor balances. Role restrictions are covered in
 * RouteGuardTest and the HTTP security check.
 */
final class DistributorTest extends TestCase
{
    private Database $db;
    private DistributorService $dist;
    private SaleService $sales;
    private ProductService $products;
    private int $actor;
    private int $cash;
    private string $clock = '2026-11-28 02:00:00 UTC';

    public function setUp(): void
    {
        $this->db = TestDatabase::get();
        $this->db->pdo()->beginTransaction();
        SettingsService::useDatabase($this->db);
        SettingsService::clearCache();
        PermissionService::useDatabase($this->db);
        AuditService::useDatabase($this->db);
        $clock = fn () => new DateTimeImmutable($this->clock);
        $this->dist = new DistributorService($this->db, $clock);
        $this->sales = new SaleService($this->db, $clock);
        $this->products = new ProductService($this->db);
        $this->actor = $this->db->insert('users', [
            'role_id' => (int) $this->db->fetchValue("SELECT id FROM roles WHERE code = 'owner'"),
            'username' => 'dist_own', 'email' => 'dist_own@example.test', 'full_name' => 'Dist Owner',
            'password_hash' => password_hash('x-Long-Pass-2026', PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
        $this->cash = $this->db->insert('financial_accounts', ['name' => 'Till ' . bin2hex(random_bytes(2)), 'account_type' => 'cash']);
        Auth::useService(new AuthService($this->db));
        $_SESSION = [];
    }

    public function tearDown(): void
    {
        Auth::useService(null);
        $_SESSION = [];
        SettingsService::useDatabase(null);
        SettingsService::clearCache();
        PermissionService::useDatabase(null);
        AuditService::useDatabase(null);
        if ($this->db->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    private function distributor(string $name = 'Dist', array $extra = []): int
    {
        return $this->dist->create($extra + ['name' => $name . ' ' . bin2hex(random_bytes(2)), 'distributor_type' => 'distributor', 'credit_allowed' => '1'], $this->actor);
    }

    private function product(string $price, int $stock, string $cost): int
    {
        $id = $this->products->create(['name' => 'P ' . bin2hex(random_bytes(3)), 'unit' => 'bottle', 'cost_price' => $cost,
            'selling_price' => $price, 'reorder_level' => '1', 'status' => 'active'], $this->actor);
        (new InventoryService($this->db))->adjust(['product_id' => (string) $id, 'type' => 'opening', 'qty' => (string) $stock, 'unit_cost' => $cost, 'reason' => 'Opening'], $this->actor);
        return $id;
    }

    /** @param list<array{0: int, 1: int, 2?: string}> $lines */
    private function sell(int $distributor, array $lines, string $paid = '0', string $orderDiscount = ''): int
    {
        $items = [];
        foreach ($lines as $l) {
            $items[] = ['product_id' => (string) $l[0], 'qty' => (string) $l[1], 'discount' => $l[2] ?? '',
                'expected_price' => (string) $this->db->fetchValue('SELECT selling_price FROM products WHERE id = ?', [$l[0]])];
        }
        return $this->sales->checkout([
            'idempotency_key' => SaleService::newFormKey(), 'customer_type' => 'distributor', 'distributor_id' => (string) $distributor,
            'order_discount' => $orderDiscount, 'amount_paid' => $paid, 'payment_method' => 'cash', 'financial_account_id' => (string) $this->cash,
            'items' => $items,
        ], $this->actor)['id'];
    }

    // ---------------------------------------------------------------- records

    public function testRegisterEditAndDeactivate(): void
    {
        $id = $this->dist->create(['name' => 'Bea Trading', 'distributor_type' => 'distributor', 'contact_person' => 'Bea', 'phone' => '0917 555 0101',
            'email' => 'Bea@Example.test', 'credit_allowed' => '1'], $this->actor);
        $d = $this->dist->find($id);
        $this->assertSame(['Bea Trading', 'bea@example.test', 1, 'active'], [$d['name'], $d['email'], (int) $d['credit_allowed'], $d['status']]);
        $this->assertSame('Dist Owner', $d['created_by_name']);

        try {
            $this->dist->create(['name' => 'bea trading', 'distributor_type' => 'distributor'], $this->actor);
            $this->assertTrue(false, 'duplicate name accepted');
        } catch (ValidationException $e) {
            $this->assertTrue(isset($e->errors()['name']));
        }
        try {
            $this->dist->create(['name' => 'X', 'distributor_type' => 'reseller', 'phone' => 'call me'], $this->actor);
            $this->assertTrue(false, 'invalid input accepted');
        } catch (ValidationException $e) {
            $this->assertTrue(isset($e->errors()['name'], $e->errors()['distributor_type'], $e->errors()['phone']));
        }

        $changed = $this->dist->update($id, ['name' => 'Bea Trading', 'distributor_type' => 'distributor', 'contact_person' => 'Bea', 'phone' => '0917 555 0101',
            'email' => 'bea@example.test'], $this->actor);
        $this->assertSame(['credit_allowed'], $changed, 'unticked checkbox = no credit');
        $log = $this->db->fetch("SELECT before_json, after_json FROM audit_logs WHERE action = 'distributor.updated' AND entity_id = ? ORDER BY id DESC LIMIT 1", [$id]);
        $this->assertSame(['credit_allowed' => 1], json_decode((string) $log['before_json'], true));
        $this->dist->setStatus($id, 'inactive', $this->actor);
        $this->assertSame('inactive', $this->dist->find($id)['status']);
        $this->assertThrows(\Throwable::class, fn () => $this->db->execute('DELETE FROM distributors WHERE id = ?', [$id]), 'never deleted');
    }

    // ---------------------------------------------------------------- profit

    public function testProfitUsesFrozenCostsAndAllDiscounts(): void
    {
        $d = $this->distributor();
        $p = $this->product('100.00', 50, '60.00');
        // 2 × 100 − 10 line discount = 190, less 20 order discount = 170 sales; cost 2 × 60 = 120; profit 50.
        $this->sell($d, [[$p, 2, '10']], '0', '20');
        $s = $this->dist->summary($d);
        $this->assertSame(['170.00', '120.00', '50.00'], [$s['sales'], $s['cost'], $s['profit']]);
        $this->assertSame(29.4, $s['margin'], '50 ÷ 170');
        $this->assertSame(['200.00', '10.00', '20.00'], [$s['gross'], $s['line_discounts'], $s['order_discounts']]);
    }

    public function testHistoricalProfitIsNeverRecalculated(): void
    {
        $d = $this->distributor();
        $p = $this->product('100.00', 10, '60.00');
        $this->sell($d, [[$p, 4]]);
        $before = $this->dist->summary($d);
        $this->assertSame(['400.00', '240.00', '160.00'], [$before['sales'], $before['cost'], $before['profit']]);

        // Costs change afterwards: a dearer stock-in moves the average, and someone edits the product's cost and price.
        $sup = (new SupplierService($this->db))->create(['name' => 'Sup ' . bin2hex(random_bytes(2))], $this->actor);
        (new PurchaseService($this->db, fn () => new DateTimeImmutable($this->clock)))->create([
            'supplier_id' => (string) $sup, 'purchase_date' => '2026-11-28', 'idempotency_key' => PurchaseService::newFormKey(),
            'items' => [['product_id' => (string) $p, 'qty' => '6', 'unit_cost' => '140']],
        ], $this->actor);
        $this->db->execute("UPDATE products SET cost_price = '150.00', selling_price = '200.00' WHERE id = ?", [$p]);
        $this->assertSame('100.0000', (string) $this->db->fetchValue('SELECT avg_cost FROM products WHERE id = ?', [$p]), '(6 × 60 + 6 × 140) / 12');

        $after = $this->dist->summary($d);
        $this->assertSame([$before['sales'], $before['cost'], $before['profit']], [$after['sales'], $after['cost'], $after['profit']], 'the old sale keeps its profit');
        $rows = $this->dist->products($d);
        $this->assertSame(60.0, round((float) $rows[0]['avg_unit_cost'], 4), 'cost per unit as recorded on the day');

        // A new sale uses the new average cost and the new price.
        $this->sell($d, [[$p, 1]]);
        $s = $this->dist->summary($d);
        $this->assertSame(['600.00', '340.00', '260.00'], [$s['sales'], $s['cost'], $s['profit']], '400 + 200; 240 + 100');
    }

    public function testVoidedSalesAreExcluded(): void
    {
        $d = $this->distributor();
        $p = $this->product('50.00', 10, '30.00');
        $this->sell($d, [[$p, 2]]);
        $void = $this->sell($d, [[$p, 3]]);
        $this->sales->void($void, 'Returned by the distributor', $this->actor);
        $s = $this->dist->summary($d);
        $this->assertSame([1, '100.00', '40.00'], [(int) $s['orders'], $s['sales'], $s['profit']]);
        $this->assertSame('100.00', $s['balance'], 'voided sale not owed');
    }

    public function testProductBreakdownAddsUpToTheSummary(): void
    {
        $d = $this->distributor();
        $a = $this->product('100.00', 20, '70.00');
        $b = $this->product('40.00', 20, '25.00');
        $this->sell($d, [[$a, 3], [$b, 5, '10']], '0', '15');
        $this->sell($d, [[$a, 1]]);
        $rows = $this->dist->products($d);
        $byName = array_column($rows, null, 'id');
        $this->assertSame(['400.00', '280.00', '120.00'], [$byName[$a]['sales'], $byName[$a]['cost'], $byName[$a]['profit']]);
        $this->assertSame(['190.00', '125.00', '65.00'], [$byName[$b]['sales'], $byName[$b]['cost'], $byName[$b]['profit']]);
        $this->assertSame(30.0, $byName[$a]['margin']);
        $s = $this->dist->summary($d);
        $sumProfit = array_sum(array_map(static fn ($r) => (float) $r['profit'], $rows)) - (float) $s['order_discounts'];
        $this->assertSame((float) $s['profit'], $sumProfit, 'products − order discounts = summary');
        $this->assertSame('170.00', $s['profit'], '120 + 65 − 15');
    }

    public function testDateRangeUsesManilaDays(): void
    {
        $d = $this->distributor();
        $p = $this->product('10.00', 50, '5.00');
        $this->clock = '2026-11-27 15:30:00 UTC';   // Nov 27 23:30 Manila
        $this->sell($d, [[$p, 1]]);
        $this->clock = '2026-11-27 16:30:00 UTC';   // Nov 28 00:30 Manila
        $this->sell($d, [[$p, 2]]);
        $this->assertSame('10.00', $this->dist->summary($d, '2026-11-27', '2026-11-27')['sales']);
        $this->assertSame('20.00', $this->dist->summary($d, '2026-11-28', '2026-11-28')['sales']);
        $this->assertSame('30.00', $this->dist->summary($d)['sales']);
    }

    // ---------------------------------------------------------------- balances and payments

    public function testPaymentsOnAccountApplyToOldestSalesFirst(): void
    {
        $d = $this->distributor();
        $p = $this->product('100.00', 20, '50.00');
        $o1 = $this->sell($d, [[$p, 3]], '100');   // 300, 200 due
        $o2 = $this->sell($d, [[$p, 2]]);          // 200, all due
        $this->assertSame('400.00', $this->dist->balance($d));

        $r = $this->dist->receivePayment($d, ['amount' => '450', 'payment_method' => 'cash', 'financial_account_id' => (string) $this->cash], $this->actor, $this->sales);
        $this->assertSame(2, count($r['applied']));
        $this->assertSame(['200.00', '200.00'], array_column($r['applied'], 'amount'), 'oldest first');
        $this->assertSame('50.00', $r['on_account'], 'the rest stays as credit');
        $this->assertSame('paid', $this->sales->find($o1)['payment_status']);
        $this->assertSame('paid', $this->sales->find($o2)['payment_status']);
        $this->assertSame('-50.00', $this->dist->balance($d), 'credit on account');
        $s = $this->dist->summary($d);
        $this->assertSame(['50.00', 0], [$s['unapplied'], $s['open_orders']]);
        $funds = (string) $this->db->fetchValue("SELECT SUM(amount) FROM funds_transactions WHERE financial_account_id = ? AND direction = 'in'", [$this->cash]);
        $this->assertSame('550.00', $funds, '100 at the sale + 450 received');
    }

    public function testPaymentOnAccountWithoutApplyingAndReversal(): void
    {
        $d = $this->distributor();
        $p = $this->product('100.00', 20, '50.00');
        $o = $this->sell($d, [[$p, 3]]);
        $this->dist->receivePayment($d, ['amount' => '120', 'payment_method' => 'gcash', 'reference_no' => 'GC-1', 'financial_account_id' => (string) $this->cash, 'apply' => '0'], $this->actor, $this->sales);
        $this->assertSame('unpaid', $this->sales->find($o)['payment_status'], 'not applied to the sale');
        $this->assertSame('180.00', $this->dist->balance($d), 'but the balance counts it (workbook style)');

        $pid = (int) $this->db->fetchValue('SELECT id FROM payments WHERE distributor_id = ? AND sales_order_id IS NULL', [$d]);
        $this->dist->reverseAccountPayment($d, $pid, 'Bounced transfer', $this->actor);
        $this->assertSame('300.00', $this->dist->balance($d));
        $this->assertThrows(DomainException::class, fn () => $this->dist->reverseAccountPayment($d, $pid, 'Bounced again', $this->actor));
        $net = (string) $this->db->fetchValue("SELECT SUM(CASE direction WHEN 'in' THEN amount ELSE -amount END) FROM funds_transactions WHERE source_type = 'payments' AND source_id = ?", [$pid]);
        $this->assertSame('0.00', $net, 'money in and back out');
    }

    public function testPaymentValidation(): void
    {
        $d = $this->distributor();
        $bad = static function (callable $fn): array {
            try {
                $fn();
            } catch (ValidationException $e) {
                return array_keys($e->errors());
            }
            return [];
        };
        $this->assertSame(['amount'], $bad(fn () => $this->dist->receivePayment($d, ['amount' => '0', 'payment_method' => 'cash', 'financial_account_id' => (string) $this->cash], $this->actor, $this->sales)));
        $this->assertSame(['reference_no'], $bad(fn () => $this->dist->receivePayment($d, ['amount' => '5', 'payment_method' => 'cheque', 'financial_account_id' => (string) $this->cash], $this->actor, $this->sales)));
        $this->assertSame(['financial_account_id'], $bad(fn () => $this->dist->receivePayment($d, ['amount' => '5', 'payment_method' => 'cash', 'financial_account_id' => '999'], $this->actor, $this->sales)));
        $this->dist->setStatus($d, 'inactive', $this->actor);
        $this->assertThrows(DomainException::class, fn () => $this->dist->receivePayment($d, ['amount' => '5', 'payment_method' => 'cash', 'financial_account_id' => (string) $this->cash], $this->actor, $this->sales));
    }

    public function testLedgerRunsTheBalance(): void
    {
        $d = $this->distributor();
        $p = $this->product('100.00', 20, '50.00');
        $this->clock = '2026-11-20 02:00:00 UTC';
        $this->sell($d, [[$p, 3]], '100');                                     // +300, −100
        $this->clock = '2026-11-25 02:00:00 UTC';
        $v = $this->sell($d, [[$p, 1]]);                                      // +100 then voided
        $this->sales->void($v, 'Entered by mistake', $this->actor);
        $this->clock = '2026-11-28 02:00:00 UTC';
        $this->dist->receivePayment($d, ['amount' => '50', 'payment_method' => 'cash', 'financial_account_id' => (string) $this->cash, 'apply' => '0'], $this->actor, $this->sales);

        $l = $this->dist->ledger($d);
        $this->assertSame(['0.00', '150.00'], [$l['opening'], $l['closing']], '300 − 100 − 50');
        $this->assertSame(['sale', 'payment', 'sale', 'payment'], array_column($l['rows'], 'kind'));
        $this->assertSame(['300.00', '200.00', '200.00', '150.00'], array_column($l['rows'], 'balance'));
        $this->assertFalse($l['rows'][2]['counts'], 'voided sale listed but not counted');

        $late = $this->dist->ledger($d, '2026-11-25');
        $this->assertSame('200.00', $late['opening'], 'balance carried in from before the range');
        $this->assertSame(2, count($late['rows']));
        $this->assertSame($l['closing'], $late['closing']);
    }

    // ---------------------------------------------------------------- overview and dashboard

    public function testOverviewMatchesTheWholeBusiness(): void
    {
        $a = $this->distributor('Alpha');
        $b = $this->distributor('Beta');
        $p = $this->product('100.00', 50, '60.00');
        $this->sell($a, [[$p, 2]]);
        $this->sell($b, [[$p, 1]], '100');
        $this->sales->checkout(['idempotency_key' => SaleService::newFormKey(), 'customer_type' => 'walk_in', 'payment_method' => 'cash',
            'financial_account_id' => (string) $this->cash, 'items' => [['product_id' => (string) $p, 'qty' => '3', 'expected_price' => '100.00']]], $this->actor);

        $o = $this->dist->overview(['q' => '']);
        $rows = array_column($o['rows'], null, 'id');
        $this->assertSame(['200.00', '80.00', '200.00'], [$rows[$a]['sales'], $rows[$a]['profit'], number_format((float) $rows[$a]['balance'], 2, '.', '')]);
        $this->assertSame(40.0, $rows[$a]['margin']);
        $this->assertSame(['300.00', '120.00'], [$o['walk_in']['sales'], $o['walk_in']['profit']]);
        $all = (string) $this->db->fetchValue("SELECT SUM(total) FROM sales_orders WHERE status = 'completed'");
        $this->assertSame(number_format((float) $all, 2, '.', ''), $o['totals']['sales'], 'distributors + walk-in = every completed sale');
    }
}
