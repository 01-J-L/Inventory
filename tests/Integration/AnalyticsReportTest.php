<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database;
use App\Services\AnalyticsService;
use App\Services\AuditService;
use App\Services\DistributorSaleService;
use App\Services\DistributorService;
use App\Services\ExpenseService;
use App\Services\FinanceService;
use App\Services\InventoryService;
use App\Services\PermissionService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\ReportService;
use App\Services\SaleService;
use App\Services\SettingsService;
use App\Services\SupplierService;
use App\Support\Money;
use DateTimeImmutable;
use Tests\TestCase;
use Tests\TestDatabase;

/**
 * Phases 4, 5 and 7 of the 0011 brief: every dashboard figure equals the
 * report it links to, the accounting identities hold across reports, and
 * distributor downstream sales never leak into a Naturganic figure.
 *
 * All activity happens in March 2027 (an otherwise empty month), through the
 * real services, so the expected values can be worked out by hand.
 */
final class AnalyticsReportTest extends TestCase
{
    private Database $db;
    private int $actor;
    private int $cash;
    private string $now = '2027-03-10 02:00:00 UTC';
    private int $tea;
    private int $soap;
    private int $dist;
    private int $direct;
    private int $soDist;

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
            'username' => 'an_owner', 'email' => 'an_owner@example.test', 'full_name' => 'Analytics Owner',
            'password_hash' => password_hash('x-Long-Pass-2027', PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
        $this->cash = (new FinanceService($this->db, $this->clock()))->createAccount(['name' => 'An Till', 'account_type' => 'cash', 'opening_balance' => '0'], $this->actor);
        $this->scenario();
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

    private function sell(?int $distributor, array $lines, string $paid = '', string $orderDiscount = ''): int
    {
        $d = $distributor ? $this->db->fetch('SELECT * FROM distributors WHERE id = ?', [$distributor]) : null;
        $items = [];
        foreach ($lines as $l) {
            $p = $this->db->fetch('SELECT * FROM products WHERE id = ?', [$l[0]]);
            $items[] = ['product_id' => (string) $l[0], 'qty' => (string) $l[1], 'discount' => $l[2] ?? '', 'expected_price' => Money::fromCents(SaleService::unitPriceCents($p, $d))];
        }
        return (new SaleService($this->db, $this->clock()))->checkout([
            'idempotency_key' => SaleService::newFormKey(), 'customer_type' => $distributor ? 'distributor' : 'walk_in', 'distributor_id' => (string) ($distributor ?? ''),
            'customer_name' => '', 'order_discount' => $orderDiscount, 'amount_paid' => $paid, 'payment_method' => 'cash', 'financial_account_id' => (string) $this->cash,
            'amount_tendered' => '', 'reference_no' => '', 'remarks' => '', 'items' => $items,
        ], $this->actor)['id'];
    }

    /**
     * March 2027:
     *  walk-in  : 2 tea × 150                        = 300.00 (cost 2 × 100)
     *  direct   : 1 soap × 80                         =  80.00 (cost 50)
     *  dist.    : 10 tea × 120 − order discount 100   = 1,100.00, paid 400 (cost 1,000)
     *  on account from the distributor: 200
     *  purchase : 5 soap × 50                         = 250.00
     *  expense  : 90.00
     *  downstream: distributor sells 3 tea × 170 = 510.00 (its cost 3 × 110 = 330)
     */
    private function scenario(): void
    {
        $products = new ProductService($this->db);
        $this->tea = $products->create(['name' => 'An Tea', 'unit' => 'pack', 'cost_price' => '100.00', 'selling_price' => '150.00', 'distributor_price' => '120.00',
            'reorder_level' => '1', 'status' => 'active'], $this->actor);
        $this->soap = $products->create(['name' => 'An Soap', 'unit' => 'bar', 'cost_price' => '50.00', 'selling_price' => '80.00', 'reorder_level' => '1', 'status' => 'active'], $this->actor);
        $inv = new InventoryService($this->db, $this->clock());
        $inv->adjust(['product_id' => (string) $this->tea, 'type' => 'opening', 'qty' => '30', 'unit_cost' => '100', 'reason' => 'Opening'], $this->actor);
        $inv->adjust(['product_id' => (string) $this->soap, 'type' => 'opening', 'qty' => '3', 'unit_cost' => '50', 'reason' => 'Opening'], $this->actor);
        $dist = new DistributorService($this->db, $this->clock());
        $this->dist = $dist->create(['name' => 'An Distributor', 'distributor_type' => 'distributor', 'credit_allowed' => '1'], $this->actor);
        $this->direct = $dist->create(['name' => 'An Outlet', 'distributor_type' => 'direct', 'credit_allowed' => '1'], $this->actor);

        $this->sell(null, [[$this->tea, 2]]);
        $this->sell($this->direct, [[$this->soap, 1]]);
        $this->soDist = $this->sell($this->dist, [[$this->tea, 10]], '400.00', '100.00');
        $dist->receivePayment($this->dist, ['amount' => '200.00', 'payment_method' => 'cash', 'financial_account_id' => (string) $this->cash, 'apply' => '0'],
            $this->actor, new SaleService($this->db, $this->clock()));

        $supplier = (new SupplierService($this->db))->create(['name' => 'An Supplier'], $this->actor);
        (new PurchaseService($this->db, $this->clock()))->create([
            'idempotency_key' => PurchaseService::newFormKey(), 'supplier_id' => (string) $supplier, 'purchase_date' => '2027-03-10', 'supplier_invoice_no' => '', 'discount' => '',
            'remarks' => '', 'amount_paid' => '', 'payment_method' => 'cash', 'financial_account_id' => '', 'reference_no' => '',
            'items' => [['product_id' => (string) $this->soap, 'qty' => '5', 'unit_cost' => '50.00', 'discount' => '']],
        ], $this->actor);
        $exp = new ExpenseService($this->db, $this->clock());
        $cat = $exp->createCategory('An Utilities', $this->actor);
        $exp->create(['expense_category_id' => (string) $cat, 'financial_account_id' => (string) $this->cash, 'expense_date' => '2027-03-05', 'description' => 'Power',
            'amount' => '90.00', 'payment_method' => 'cash', 'reference_no' => ''], null, $this->actor);

        (new DistributorSaleService($this->db, $this->clock()))->record([
            'idempotency_key' => SaleService::newFormKey(), 'distributor_id' => (string) $this->dist, 'seller_name' => 'An Seller', 'customer_name' => '',
            'items' => [['product_id' => (string) $this->tea, 'qty' => '3', 'unit_price' => '170.00', 'discount' => '']], 'amount_paid' => '', 'payment_method' => 'cash',
        ], $this->actor);
    }

    private function report(string $slug, array $q = []): array
    {
        $r = new ReportService($this->db, $this->clock());
        return $r->run($slug, $r->normalise($slug, $q + ['from' => '2027-03-01', 'to' => '2027-03-31']));
    }

    private static function card(array $report, string $label): string
    {
        return (string) (array_column($report['cards'], 1, 0)[$label] ?? 'missing');
    }

    public function testChannelsAddUpAndDownstreamIsNeverNaturganicRevenue(): void
    {
        $all = $this->report('sales-monthly');
        $direct = $this->report('sales-monthly', ['channel' => 'direct']);
        $toDist = $this->report('sales-monthly', ['channel' => 'distributor']);
        $this->assertSame(['1480.00', '380.00', '1100.00'], [$all['totals']['net'], $direct['totals']['net'], $toDist['totals']['net']], 'walk-in 300 + direct 80 = 380; distributor 1,100');
        $this->assertSame(['130.00', '100.00'], [$direct['totals']['profit'], $toDist['totals']['profit']], 'direct (300 − 200) + (80 − 50); distributor 1,100 − 1,000');
    }

    public function testCollectionsByChannel(): void
    {
        // Walk-in 300 + direct outlet 80 = 380 collected on the direct channel; 400 + 200 on account from the distributor.
        $this->assertSame('380.00', $this->report('sales-monthly', ['channel' => 'direct'])['totals']['collected']);
        $this->assertSame('600.00', $this->report('sales-monthly', ['channel' => 'distributor'])['totals']['collected']);
        $this->assertSame('980.00', $this->report('sales-monthly')['totals']['collected']);
    }

    public function testSalesListsMatchTheSummaries(): void
    {
        $direct = $this->report('direct-sales');
        $toDist = $this->report('distributor-sales');
        $this->assertSame([2, 1], [count($direct['rows']), count($toDist['rows'])]);
        $this->assertSame(['380.00', '130.00'], [$direct['totals']['net'], $direct['totals']['profit']]);
        $this->assertSame(['1100.00', '100.00', '400.00', '700.00'], [$toDist['totals']['net'], $toDist['totals']['profit'], $toDist['totals']['paid'], $toDist['totals']['balance']]);
        $this->assertSame('Partial', $toDist['rows'][0]['status']);
    }

    public function testProfitReportsAgreeWithEachOther(): void
    {
        $gp = $this->report('gross-profit');
        $pp = $this->report('product-profitability');
        $np = $this->report('net-profit');
        $fs = $this->report('financial-summary');
        $this->assertSame([$gp['totals']['net'], $gp['totals']['cost'], $gp['totals']['profit']], [$pp['totals']['net'], $pp['totals']['cost'], $pp['totals']['profit']]);
        $this->assertSame(['1480.00', '1250.00', '230.00'], [$np['totals']['net'], $np['totals']['cost'], $np['totals']['gross']]);
        $this->assertSame(['90.00', '140.00'], [$np['totals']['expenses'], $np['totals']['profit']], 'gross 230 − expenses 90');
        $this->assertSame($np['totals']['profit'], self::card($fs, 'Net income'));
        $this->assertSame($np['totals']['gross'], $this->report('sales-monthly')['totals']['profit']);
        // Average per unit, tea: (300 + 1,200) ÷ 12 = 125.00 net before the order discount line.
        $tea = array_values(array_filter($pp['rows'], static fn ($r) => str_starts_with((string) $r['item'], 'An Tea')))[0];
        $this->assertSame(['12', '125.00', '100.00'], [(string) $tea['units'], $tea['avg_price'], $tea['avg_cost']]);
    }

    public function testDistributorBalancesPaymentsAndAsOfDate(): void
    {
        $bal = array_column($this->report('distributor-balances')['rows'], 'balance', 'name');
        $this->assertSame('500.00', $bal['An Distributor'], '1,100 − 400 − 200 on account');
        $this->assertSame((new DistributorService($this->db, $this->clock()))->balance($this->dist), $bal['An Distributor'], 'report = distributor page');
        $before = array_column($this->report('distributor-balances', ['to' => '2027-02-28'])['rows'], 'balance', 'name');
        $this->assertSame('0.00', $before['An Distributor'] ?? '0.00', 'nothing owed before the sale');

        $pay = $this->report('distributor-payments', ['distributor' => (string) $this->dist]);
        $this->assertSame(['600.00', 2], [$pay['totals']['amount'], count($pay['rows'])]);
        $this->assertSame(['On account (credit)'], array_values(array_filter(array_column($pay['rows'], 'applied'), static fn ($a) => str_starts_with($a, 'On'))));

        // A payment reversed later does not rewrite the balance as of March 31; today's balance does change.
        $onAccount = (int) $this->db->fetchValue('SELECT id FROM payments WHERE distributor_id = ? AND sales_order_id IS NULL', [$this->dist]);
        $this->now = '2027-04-02 02:00:00 UTC';
        (new DistributorService($this->db, $this->clock()))->reverseAccountPayment($this->dist, $onAccount, 'Cheque bounced', $this->actor);
        $march = array_column($this->report('distributor-balances')['rows'], 'balance', 'name');
        $april = array_column($this->report('distributor-balances', ['from' => '2027-04-01', 'to' => '2027-04-02'])['rows'], 'balance', 'name');
        $this->assertSame(['500.00', '700.00'], [$march['An Distributor'], $april['An Distributor']]);
        $this->now = '2027-03-10 02:00:00 UTC';
    }

    public function testVoidAfterResaleIsRefusedSoBalancesStayConsistent(): void
    {
        $this->assertThrows(\DomainException::class, fn () => (new SaleService($this->db, $this->clock()))->void($this->soDist, 'Wrong distributor', $this->actor));
    }

    public function testDownstreamReportAndKeptApart(): void
    {
        $down = $this->report('downstream-sales', ['distributor' => (string) $this->dist]);
        $this->assertSame(['510.00', '330.00', '180.00'], [self::card($down, 'Distributor revenue'), self::card($down, 'Distributor cost'), self::card($down, 'Distributor gross profit')],
            'its cost is the ₱110 net price it paid (1,200 − 100 discount) ÷ 10');
        $svc = (new DistributorSaleService($this->db, $this->clock()))->search(['distributor' => (string) $this->dist, 'from' => '2027-03-01', 'to' => '2027-03-31'])['totals'];
        $this->assertSame([$svc['revenue'], $svc['profit']], [self::card($down, 'Distributor revenue'), self::card($down, 'Distributor gross profit')]);
        foreach (['detail', 'product'] as $g) {
            $this->assertSame('510.00', self::card($this->report('downstream-sales', ['group' => $g]), 'Distributor revenue'), $g);
        }
        // Not in any Naturganic figure.
        $this->assertSame('1480.00', $this->report('sales-monthly')['totals']['net']);
        $this->assertSame('1480.00', self::card($this->report('financial-summary'), 'Net sales'));
    }

    public function testInventoryValueIsExactAndTheSameInBothReports(): void
    {
        $val = $this->report('inventory-valuation', ['status' => 'all']);
        $fs = $this->report('financial-summary');
        $inv = array_values(array_filter($fs['rows'], static fn ($r) => $r['item'] === 'Inventory at average cost'))[0]['amount'];
        $this->assertSame(self::card($val, 'Value at cost'), $inv);
        // 63.3333 × 3 = 189.9999 → 190.00 per product, never a float artefact.
        $p = (new ProductService($this->db))->create(['name' => 'An Odd', 'unit' => 'pc', 'cost_price' => '60.00', 'selling_price' => '90.00', 'reorder_level' => '0', 'status' => 'active'], $this->actor);
        $inv2 = new InventoryService($this->db, $this->clock());
        $inv2->adjust(['product_id' => (string) $p, 'type' => 'opening', 'qty' => '2', 'unit_cost' => '60', 'reason' => 'First count'], $this->actor);
        $inv2->adjust(['product_id' => (string) $p, 'type' => 'adjustment_in', 'qty' => '1', 'unit_cost' => '70', 'reason' => 'Found one'], $this->actor);
        $this->assertSame('63.3333', (string) $this->db->fetchValue('SELECT avg_cost FROM products WHERE id = ?', [$p]));
        $row = array_values(array_filter($this->report('inventory-valuation', ['product' => (string) $p])['rows'], static fn ($r) => (int) $r['qty'] === 3))[0];
        $this->assertSame(['63.33', '190.00'], [$row['avg_cost'], $row['cost_value']]);
    }

    public function testDashboardFiguresComeFromTheReports(): void
    {
        $a = new AnalyticsService($this->db, $this->clock());
        $d = $a->build($a->filters(['from' => '2027-03-01', 'to' => '2027-03-31']));
        $k = array_map(static fn ($x) => (string) $x[1], $d['kpis']);
        $this->assertSame('1480.00', $k['total_sales']);
        $this->assertSame(Money::toCents($k['total_sales']), Money::toCents($k['direct_sales']) + Money::toCents($k['distributor_sales']), 'direct + distributors = total');
        $this->assertSame(['510.00', '250.00', '230.00', '90.00', '140.00', '980.00'],
            [$k['downstream_sales'], $k['purchases'], $k['gross_profit'], $k['expenses'], $k['net_profit'], $k['collections']]);
        $this->assertSame(self::card($this->report('distributor-balances'), 'Owed to Main'), $k['receivables']);
        $this->assertSame(self::card($this->report('inventory-valuation', ['status' => 'all']), 'Value at cost'), $k['inventory_value']);

        $sum = static fn (array $chart, int $i = 0): int => (int) round(array_sum($chart['datasets'][$i]['values']) * 100);
        $c = $d['charts'];
        $this->assertSame(148000, $sum($c['monthly']), 'monthly chart = total sales');
        $this->assertSame(148000, $sum($c['channels'], 0) + $sum($c['channels'], 1), 'channel chart adds up');
        $this->assertSame([23000, 9000], [$sum($c['profit_vs_expenses'], 0), $sum($c['profit_vs_expenses'], 1)]);
        $this->assertSame(14000, $sum($c['net_profit']));
        $this->assertSame([25000, 148000], [$sum($c['purchases_vs_sales'], 0), $sum($c['purchases_vs_sales'], 1)]);
        $this->assertSame(51000, $sum($c['downstream']), 'downstream chart = downstream report');
        $this->assertSame(9000, $sum($c['expenses_by_category']));
        foreach ($c as $key => $chart) {
            foreach ($chart['datasets'] as $ds) {
                $this->assertSame(count($chart['labels']), count($ds['values']), "{$key}: one value per label");
            }
            $this->assertTrue(ReportService::exists($chart['report'][0]), "{$key} links to a real report");
        }
        // A distributor filter narrows the distributor figures only.
        $f = $a->build($a->filters(['from' => '2027-03-01', 'to' => '2027-03-31', 'distributor' => (string) $this->dist]));
        $this->assertSame(['1100.00', '510.00', '500.00'], [(string) $f['kpis']['total_sales'][1], (string) $f['kpis']['downstream_sales'][1], (string) $f['kpis']['receivables'][1]]);
    }

    public function testCostHistoryReport(): void
    {
        $this->now = '2027-03-12 02:00:00 UTC';
        $row = $this->db->fetch('SELECT * FROM products WHERE id = ?', [$this->tea]);
        (new ProductService($this->db))->update($this->tea, ['name' => $row['name'], 'sku' => $row['sku'], 'unit' => 'pack', 'cost_price' => '110.00', 'selling_price' => '150.00',
            'distributor_price' => '120.00', 'reorder_level' => '1', 'status' => 'active', 'price_change_reason' => 'Supplier increase', 'confirm_cost_change' => '1'], $this->actor);
        $r = new ReportService($this->db);   // history rows are stamped with the real time
        $today = (new DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('Y-m-d');
        $rep = $r->run('cost-history', $r->normalise('cost-history', ['from' => $today, 'to' => $today, 'product' => (string) $this->tea, 'price' => 'cost_price', 'source' => 'manual']));
        $this->assertSame(1, count($rep['rows']));
        $this->assertSame(['100.00', '110.00', '10.00', 10.0, 'Supplier increase'], [$rep['rows'][0]['old'], $rep['rows'][0]['new'], $rep['rows'][0]['change'], $rep['rows'][0]['change_pct'], $rep['rows'][0]['reason']]);
    }
}
