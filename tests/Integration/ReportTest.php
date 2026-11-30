<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Services\AccountService;
use App\Services\AuditService;
use App\Services\AuthService;
use App\Services\ExpenseService;
use App\Services\FinanceService;
use App\Services\InventoryService;
use App\Services\PermissionService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\ReportService;
use App\Services\SaleService;
use App\Services\SeederService;
use App\Services\SettingsService;
use App\Services\SupplierService;
use DateTimeImmutable;
use Tests\TestCase;
use Tests\TestDatabase;

/**
 * Phase 11 completion test: reports are accurate (against figures worked out
 * by hand from a known set of transactions) and audit logs are generated.
 *
 * Fixture (Manila dates, Nov 2026):
 *   Nov 1   opening balance, cash ₱10,000
 *   Nov 20  opening stock: TEA 50 @ ₱60, SOAP 40 @ ₱30
 *   Nov 21  stock-in TEA 10 @ ₱80 = ₱800 (TEA average → ₱63.3333); ₱300 paid
 *   Nov 26  walk-in: TEA 3 + SOAP 2 = ₱400 (cost 190.00 + 60.00)
 *   Nov 26  distributor: TEA 5, line discount ₱20, order discount ₱30 = ₱450, ₱100 paid (cost 316.67)
 *   Nov 27  walk-in SOAP 4 = ₱200, then voided
 *   Nov 27  SOAP 1 removed (damaged); expenses Rent ₱1,500 and Utilities ₱500
 */
final class ReportTest extends TestCase
{
    private Database $db;
    private ReportService $reports;
    private int $actor;
    private int $cash;
    private int $tea;
    private int $soap;
    private int $herbs;
    private int $pets;
    private int $dist;
    private string $clock = '2026-11-20 02:00:00 UTC';

    public function setUp(): void
    {
        $this->db = TestDatabase::get();
        $this->db->pdo()->beginTransaction();
        SettingsService::useDatabase($this->db);
        SettingsService::clearCache();
        PermissionService::useDatabase($this->db);
        AuditService::useDatabase($this->db);
        $clock = fn () => new DateTimeImmutable($this->clock);
        $this->reports = new ReportService($this->db, fn () => new DateTimeImmutable('2026-11-28 02:00:00 UTC'));
        $this->actor = $this->db->insert('users', [
            'role_id' => (int) $this->db->fetchValue("SELECT id FROM roles WHERE code = 'owner'"),
            'username' => 'rep_owner', 'email' => 'rep_owner@example.test', 'full_name' => 'Rep Owner',
            'password_hash' => password_hash('Halaman-2026-ok', PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
        $fin = new FinanceService($this->db, $clock);
        $this->cash = $fin->createAccount(['name' => 'Rep Till', 'account_type' => 'cash'], $this->actor);
        $fin->recordOpeningBalance($this->cash, ['amount' => '10000', 'txn_date' => '2026-11-01'], $this->actor);

        $this->herbs = $this->db->insert('product_categories', ['name' => 'Rep Herbs']);
        $this->pets = $this->db->insert('product_categories', ['name' => 'Rep Pets']);
        $ps = new ProductService($this->db);
        $this->tea = $ps->create(['name' => 'Rep Tea', 'sku' => 'REP-TEA', 'unit' => 'pack', 'cost_price' => '60', 'selling_price' => '100', 'reorder_level' => '5',
            'status' => 'active', 'category_id' => (string) $this->herbs], $this->actor);
        $this->soap = $ps->create(['name' => 'Rep Soap', 'sku' => 'REP-SOAP', 'unit' => 'bar', 'cost_price' => '30', 'selling_price' => '50', 'reorder_level' => '5',
            'status' => 'active', 'category_id' => (string) $this->pets], $this->actor);

        $inv = new InventoryService($this->db, $clock);
        $inv->adjust(['product_id' => (string) $this->tea, 'type' => 'opening', 'qty' => '50', 'unit_cost' => '60', 'reason' => 'Opening count'], $this->actor);
        $inv->adjust(['product_id' => (string) $this->soap, 'type' => 'opening', 'qty' => '40', 'unit_cost' => '30', 'reason' => 'Opening count'], $this->actor);

        $this->clock = '2026-11-21 02:00:00 UTC';
        $sup = (new SupplierService($this->db))->create(['name' => 'Rep Supplier'], $this->actor);
        $purchases = new PurchaseService($this->db, $clock);
        $po = $purchases->create(['supplier_id' => (string) $sup, 'purchase_date' => '2026-11-21', 'idempotency_key' => PurchaseService::newFormKey(),
            'supplier_invoice_no' => 'REP-1', 'items' => [['product_id' => (string) $this->tea, 'qty' => '10', 'unit_cost' => '80']]], $this->actor);
        $purchases->recordPayment($po['id'], ['amount' => '300', 'financial_account_id' => (string) $this->cash, 'payment_method' => 'cash', 'payment_date' => '2026-11-21'], $this->actor);

        $this->dist = $this->db->insert('distributors', ['name' => 'Rep Distributor', 'credit_allowed' => 1]);
        $sales = new SaleService($this->db, $clock);
        $sell = fn (array $items, array $extra = []) => $sales->checkout($extra + ['idempotency_key' => SaleService::newFormKey(), 'customer_type' => 'walk_in',
            'payment_method' => 'cash', 'financial_account_id' => (string) $this->cash, 'items' => $items], $this->actor)['id'];
        $line = fn (int $p, int $q, string $d = '') => ['product_id' => (string) $p, 'qty' => (string) $q, 'discount' => $d,
            'expected_price' => (string) $this->db->fetchValue('SELECT selling_price FROM products WHERE id = ?', [$p])];

        $this->clock = '2026-11-26 01:00:00 UTC';   // Nov 26 09:00 Manila
        $sell([$line($this->tea, 3), $line($this->soap, 2)]);
        $this->clock = '2026-11-26 07:00:00 UTC';   // Nov 26 15:00
        $sell([$line($this->tea, 5, '20')], ['customer_type' => 'distributor', 'distributor_id' => (string) $this->dist, 'order_discount' => '30', 'amount_paid' => '100']);
        $this->clock = '2026-11-27 02:00:00 UTC';   // Nov 27 10:00
        $v = $sell([$line($this->soap, 4)]);
        $this->clock = '2026-11-27 03:00:00 UTC';
        $sales->void($v, 'Customer changed her mind', $this->actor);
        $this->clock = '2026-11-27 04:00:00 UTC';
        $inv->adjust(['product_id' => (string) $this->soap, 'type' => 'adjustment_out', 'qty' => '1', 'reason' => 'Damaged'], $this->actor);

        $exp = new ExpenseService($this->db, $clock);
        foreach (['Rent' => '1500', 'Utilities' => '500'] as $name => $amount) {
            $cat = $exp->createCategory("Rep {$name}", $this->actor);
            $exp->create(['expense_category_id' => (string) $cat, 'financial_account_id' => (string) $this->cash, 'expense_date' => '2026-11-27',
                'description' => "{$name} November", 'amount' => $amount, 'payment_method' => 'cash'], null, $this->actor);
        }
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

    /** @param array<string, string> $q */
    private function run(string $slug, array $q): array
    {
        return $this->reports->run($slug, $this->reports->normalise($slug, $q));
    }

    /** @return array<string, array<string, mixed>> rows keyed by their first column */
    private function byFirst(array $report): array
    {
        $first = $report['columns'][0][0];
        return array_column($report['rows'], null, $first);
    }

    // ---------------------------------------------------------------- inventory

    public function testInventoryValuation(): void
    {
        $r = $this->run('inventory-valuation', ['category' => (string) $this->herbs]);
        $this->assertSame(1, count($r['rows']), 'category filter');
        $t = $r['rows'][0];
        $this->assertSame([52, '63.33', '3293.33', '100.00', '5200.00'], [$t['qty'], $t['avg_cost'], $t['cost_value'], $t['price'], $t['retail_value']], '50 + 10 − 3 − 5 = 52 at ₱63.3333');
        $s = $this->run('inventory-valuation', ['product' => (string) $this->soap])['rows'][0];
        $this->assertSame([37, '30.00', '1110.00'], [$s['qty'], $s['avg_cost'], $s['cost_value']], '40 − 2 − 4 + 4 (void) − 1 = 37');
        $both = $this->run('inventory-valuation', ['q' => 'Rep ']);
        $this->assertSame(['4403.33', '7050.00'], [$both['totals']['cost_value'], $both['totals']['retail_value']]);
    }

    public function testStockMovementBalances(): void
    {
        $r = $this->byFirst($this->run('stock-movement', ['from' => '2026-11-26', 'to' => '2026-11-27', 'category' => (string) $this->pets]));
        $s = $r['REP-SOAP'];
        $this->assertSame([40, 0, -6, 4, 0, -1, 37], [$s['opening'], $s['purchased'], $s['sold'], $s['returned'], $s['adj_in'], $s['adj_out'], $s['closing']]);
        $wide = $this->byFirst($this->run('stock-movement', ['from' => '2026-11-20', 'to' => '2026-11-27', 'product' => (string) $this->tea]));
        $t = $wide['REP-TEA'];
        $this->assertSame([0, 50, 10, -8, 52], [$t['opening'], $t['opening_count'], $t['purchased'], $t['sold'], $t['closing']]);
        foreach ([$s, $t] as $row) {
            $this->assertSame($row['closing'], $row['opening'] + $row['opening_count'] + $row['purchased'] + $row['purchase_rev'] + $row['sold'] + $row['returned'] + $row['adj_in'] + $row['adj_out'],
                'opening + movements = closing');
        }
    }

    // ---------------------------------------------------------------- purchases

    public function testPurchases(): void
    {
        $r = $this->run('purchases', ['from' => '2026-11-01', 'to' => '2026-11-30']);
        $this->assertSame(1, count($r['rows']));
        $this->assertSame([10, '800.00', '300.00', '500.00', 'REP-1'], [$r['rows'][0]['units'], $r['rows'][0]['total'], $r['rows'][0]['paid'], $r['rows'][0]['balance'], $r['rows'][0]['invoice']]);
        $s = $this->run('purchases', ['from' => '2026-11-01', 'to' => '2026-11-30', 'group' => 'supplier'])['rows'][0];
        $this->assertSame(['Rep Supplier', 1, 10, '800.00', '500.00'], [$s['name'], $s['purchases'], $s['units'], $s['total'], $s['balance']]);
        $p = $this->run('purchases', ['from' => '2026-11-01', 'to' => '2026-11-30', 'group' => 'product', 'product' => (string) $this->tea])['rows'][0];
        $this->assertSame([10, '800.00', '80.00'], [$p['qty'], $p['amount'], $p['avg_cost']]);
        $this->assertSame(0, count($this->run('purchases', ['from' => '2026-11-22', 'to' => '2026-11-30'])['rows']), 'date filter');
    }

    // ---------------------------------------------------------------- user activity

    public function testUserActivity(): void
    {
        $r = $this->run('user-activity', ['from' => '2026-11-20', 'to' => '2026-11-27', 'user' => (string) $this->actor]);
        $u = $r['rows'][0];
        $this->assertSame([2, '850.00', 1, 1, 3, 2], [$u['sales'], $u['sales_amount'], $u['voids'], $u['purchases'], $u['adjustments'], $u['expenses']]);
        // Audit entries carry the real time they were written (not the fixture's dates).
        $all = $this->run('user-activity', ['from' => '2026-11-01', 'to' => '2099-12-31', 'user' => (string) $this->actor])['rows'][0];
        $this->assertSame((int) $this->db->fetchValue('SELECT COUNT(*) FROM audit_logs WHERE user_id = ?', [$this->actor]), $all['actions']);
    }

    // ---------------------------------------------------------------- audit generation (11.2)

    public function testImportantActivitiesAreAudited(): void
    {
        $actions = static fn (Database $db): array => array_column($db->fetchAll('SELECT DISTINCT action FROM audit_logs'), 'action');
        // From the fixture: products, adjustments, purchase, sales, void, financial changes.
        foreach (['product.created', 'inventory.adjusted', 'purchase.created', 'supplier_payment.posted', 'sale.completed', 'sale.voided',
                  'funds.opening_balance', 'account.created', 'expense.posted', 'expense_category.created'] as $a) {
            $this->assertTrue(in_array($a, $actions($this->db), true), "{$a} is audited");
        }

        // Login attempts (success and failure), user creation and role change.
        $auth = new AuthService($this->db);
        $auth->attempt('rep_owner', 'wrong password', '10.1.1.1');
        $ok = $auth->attempt('rep_owner', 'Halaman-2026-ok', '10.1.1.1');
        $this->assertTrue($ok['user'] !== null);
        $fail = $this->db->fetch("SELECT * FROM audit_logs WHERE action = 'auth.login_failed' ORDER BY id DESC LIMIT 1");
        $this->assertSame([null, 'users', (string) $this->actor], [$fail['user_id'], $fail['entity_type'], (string) $fail['entity_id']], 'failure: no actor, affected account recorded');
        $this->assertNotContains('wrong password', (string) $fail['after_json'], 'the password is never stored');
        $this->assertSame((string) $this->actor, (string) $this->db->fetchValue("SELECT user_id FROM audit_logs WHERE action = 'auth.login_success' ORDER BY id DESC LIMIT 1"));

        $accounts = new AccountService($this->db);
        $new = $accounts->create('rep_new', 'warehouse', 'Rep New', 'rep_new@example.test', $this->actor);
        $newId = (int) $new['id'];
        $accounts->changeRole($newId, 'finance', $this->actor);
        $role = $this->db->fetch("SELECT * FROM audit_logs WHERE action = 'user.role_changed' AND entity_id = ?", [$newId]);
        $this->assertContains('warehouse', (string) $role['before_json']);
        $this->assertContains('finance', (string) $role['after_json']);
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'user.created' AND entity_id = ?", [$newId]));

        // System settings change, with old and new value.
        $this->assertTrue(SettingsService::set('company.phone', '0917 123 4567', $this->actor));
        $this->assertFalse(SettingsService::set('company.phone', '0917 123 4567', $this->actor), 'no change, no entry');
        $s = $this->db->fetch("SELECT * FROM audit_logs WHERE action = 'setting.changed' ORDER BY id DESC LIMIT 1");
        $this->assertSame(['company.phone' => '0917 123 4567'], json_decode((string) $s['after_json'], true), 'which setting, and its new value');
        $this->assertTrue(array_key_exists('company.phone', json_decode((string) $s['before_json'], true)), '...and its old value');
        $this->assertSame(null, $s['entity_id']);
        $this->assertSame('0917 123 4567', SettingsService::get('company.phone'));

        // Permission change through the seeder sync: one grant removed by hand comes back, and the change is recorded.
        $this->db->execute("DELETE rp FROM role_permissions rp JOIN roles r ON r.id = rp.role_id JOIN permissions p ON p.id = rp.permission_id WHERE r.code = 'finance' AND p.code = 'audit.view'");
        $change = (new SeederService($this->db))->syncPermissions();
        $this->assertSame(['finance:audit.view'], $change['granted']);
        $perm = $this->db->fetch("SELECT * FROM audit_logs WHERE action = 'permissions.changed' ORDER BY id DESC LIMIT 1");
        $this->assertTrue($perm !== null, 'permission change audited');
        $this->assertContains('finance:audit.view', (string) $perm['after_json']);

        // Every entry has a time and an action; audit records cannot be changed or removed.
        $this->assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = '' OR created_at IS NULL"));
        $id = (int) $this->db->fetchValue('SELECT MAX(id) FROM audit_logs');
        $this->assertThrows(\Throwable::class, fn () => $this->db->execute('UPDATE audit_logs SET action = ? WHERE id = ?', ['tampered', $id]));
        $this->assertThrows(\Throwable::class, fn () => $this->db->execute('DELETE FROM audit_logs WHERE id = ?', [$id]));
    }

    public function testAuditTrailFiltersAndDescriptions(): void
    {
        $voids = $this->reports->audit(['action' => 'sale.voided']);
        $this->assertSame(1, $voids['total']);
        $this->assertSame('Rep Owner', $voids['data'][0]['user_name']);
        $sales = $this->reports->audit(['action' => 'sale.']);
        $this->assertTrue($sales['total'] >= 3, 'prefix filter: completed + voided');
        $prod = $this->reports->audit(['entity' => 'products', 'entity_id' => (string) $this->tea]);
        $this->assertTrue($prod['total'] >= 1);
        $none = $this->reports->audit(['from' => '2030-01-01', 'to' => '2030-01-31']);
        $this->assertSame(0, $none['total']);
        $desc = ReportService::describeChange('{"status":"completed"}', '{"status":"voided","reason":"Wrong item"}');
        $this->assertSame('status: completed → voided; reason: Wrong item', $desc);
        $rep = $this->reports->auditReport(['action' => 'sale.voided']);
        $this->assertSame('sale.voided', $rep['rows'][0]['action']);
        $this->assertContains('voided', $rep['rows'][0]['changes']);
    }

    // ---------------------------------------------------------------- pages render

    public function testEveryReportPageAndTheAuditTrailRender(): void
    {
        Auth::useService(new AuthService($this->db));
        try {
            $_SESSION = [];
            $svc = Auth::service();
            $svc->login($svc->attempt('rep_owner', 'Halaman-2026-ok', '10.0.0.5')['user'], '10.0.0.5');
            Auth::forget();
            foreach (array_keys(ReportService::REPORTS) as $slug) {
                $f = $this->reports->normalise($slug, ['from' => '2026-11-01', 'to' => '2026-11-30']);
                $html = View::render('reports/show', ['title' => 'x', 'report' => $this->reports->run($slug, $f), 'filters' => $f, 'fields' => [], 'canExport' => true, 'xlsx' => false]);
                $this->assertContains('Export CSV', $html, "{$slug} renders with export buttons");
                $this->assertContains('report-table', $html);
            }
            $valuation = View::render('reports/show', ['title' => 'x', 'report' => $this->run('inventory-valuation', ['q' => 'Rep ']),
                'filters' => [], 'fields' => [], 'canExport' => false, 'xlsx' => false]);
            $this->assertContains(peso('4403.33'), $valuation);
            $this->assertNotContains('Export CSV', $valuation, 'no export buttons without reports.export');
            $audit = View::render('audit/index', ['title' => 'x', 'pager' => $this->reports->audit(['action' => 'sale.']), 'query' => [], 'options' => $this->reports->auditOptions(), 'canExport' => true, 'xlsx' => false]);
            $this->assertContains('sale.voided', $audit);
            $entry = $this->reports->auditEntry((int) $this->db->fetchValue("SELECT id FROM audit_logs WHERE action = 'sale.voided'"));
            $show = View::render('audit/show', ['title' => 'x', 'entry' => $entry]);
            $this->assertContains('Customer changed her mind', $show);
        } finally {
            Auth::useService(null);
            $_SESSION = [];
        }
    }
}
