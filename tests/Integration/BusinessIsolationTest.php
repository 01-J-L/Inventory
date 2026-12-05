<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Auth;
use App\Core\Business;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Request;
use App\Core\Router;
use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;
use App\Middleware\AuthMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RoleMiddleware;
use App\Services\AuditService;
use App\Services\AuthService;
use App\Services\DistributorService;
use App\Services\FinanceService;
use App\Services\InventoryService;
use App\Services\OwnerDashboardService;
use App\Services\PermissionService;
use App\Services\ProductService;
use App\Services\ReportService;
use App\Services\SaleService;
use App\Services\SettingsService;
use DateTimeImmutable;
use Tests\TestCase;
use Tests\TestDatabase;

/**
 * Brief (second master prompt), Phases 3 and 10: MAIN and KMB keep fully
 * separate records; switching never moves or merges anything; the database
 * refuses cross-business access even if the application asked for it.
 */
final class BusinessIsolationTest extends TestCase
{
    private const PASSWORD = 'Halaman-2026-ok';

    private Database $db;
    private int $admin;

    public function setUp(): void
    {
        $this->db = TestDatabase::get();
        Business::reset();
        $this->db->pdo()->beginTransaction();
        SettingsService::useDatabase($this->db);
        SettingsService::clearCache();
        PermissionService::useDatabase($this->db);
        PermissionService::clearCache();
        AuditService::useDatabase($this->db);
        AuditService::forgetActors();
        Auth::useService(new AuthService($this->db));
        $_SESSION = [];
        $this->admin = $this->user('admin', Business::MAIN);
    }

    public function tearDown(): void
    {
        Business::reset();
        Auth::useService(null);
        SettingsService::useDatabase(null);
        SettingsService::clearCache();
        PermissionService::useDatabase(null);
        AuditService::useDatabase(null);
        $_SESSION = [];
        if ($this->db->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    private function user(string $role, int $business): int
    {
        $name = 'biz_' . $role . '_' . bin2hex(random_bytes(3));
        return $this->db->insert('users', [
            'role_id' => (int) $this->db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]),
            'business_id' => $business, 'username' => $name, 'email' => $name . '@example.test', 'full_name' => 'Biz ' . $role,
            'password_hash' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
    }

    private function in(int $business): void
    {
        Business::use($business);
        SettingsService::clearCache();
    }

    private function product(string $name, string $sku, string $price, int $stock, string $cost = '50.00'): int
    {
        $id = (new ProductService($this->db))->create(['name' => $name, 'sku' => $sku, 'unit' => 'pc', 'cost_price' => $cost,
            'selling_price' => $price, 'reorder_level' => '1', 'status' => 'active'], $this->admin);
        (new InventoryService($this->db))->adjust(['product_id' => (string) $id, 'type' => 'opening', 'qty' => (string) $stock,
            'unit_cost' => $cost, 'reason' => 'Opening count'], $this->admin);
        return $id;
    }

    private function cashAccount(): int
    {
        return (int) $this->db->fetchValue("SELECT id FROM financial_accounts WHERE account_type = 'cash' ORDER BY id LIMIT 1");
    }

    private function sell(int $productId, int $qty): int
    {
        $sales = new SaleService($this->db, static fn () => new DateTimeImmutable('2026-12-05 02:00:00 UTC'));
        return $sales->checkout([
            'idempotency_key' => SaleService::newFormKey(), 'customer_type' => 'walk_in', 'customer_name' => '', 'distributor_id' => '',
            'order_discount' => '', 'amount_paid' => '', 'payment_method' => 'cash', 'financial_account_id' => (string) $this->cashAccount(),
            'amount_tendered' => '', 'reference_no' => '', 'remarks' => '',
            'items' => [['product_id' => (string) $productId, 'qty' => (string) $qty,
                'expected_price' => (string) $this->db->fetchValue('SELECT selling_price FROM products WHERE id = ?', [$productId]), 'discount' => '']],
        ], $this->admin)['id'];
    }

    private function refused(callable $fn, string $expect = 'another business'): void
    {
        try {
            $fn();
        } catch (\PDOException $e) {
            // $expect: one or more alternatives separated by "|" (several triggers may refuse first)
            $hit = false;
            foreach (explode('|', $expect) as $alt) {
                $hit = $hit || str_contains($e->getMessage(), $alt);
            }
            $this->assertTrue($hit, "refused, but with an unexpected reason: {$e->getMessage()}");
            return;
        }
        $this->assertTrue(false, 'the database should have refused this');
    }

    // ---------------------------------------------------------------- products, stock, sales

    public function testProductsStockAndSalesAreIndependent(): void
    {
        $this->in(Business::MAIN);
        $main = $this->product('Shared Name Tea', 'TEA-1', '100.00', 10);
        $this->in(Business::KMB);
        $kmb = $this->product('Shared Name Tea', 'TEA-1', '80.00', 4);   // same name and SKU: allowed, different business

        $this->in(Business::MAIN);
        $this->assertSame([$main], array_map('intval', array_column($this->db->fetchAll("SELECT id FROM products WHERE sku = 'TEA-1'"), 'id')), 'MAIN sees MAIN only');
        $mainOrder = $this->sell($main, 3);
        $this->assertSame(7, (int) $this->db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$main]));

        $this->in(Business::KMB);
        $this->assertSame([$kmb], array_map('intval', array_column($this->db->fetchAll("SELECT id FROM products WHERE sku = 'TEA-1'"), 'id')), 'KMB sees KMB only');
        $this->assertSame(4, (int) $this->db->fetchValue('SELECT stock_qty FROM products WHERE id = ?', [$kmb]), 'KMB stock untouched by the MAIN sale');
        $kmbOrder = $this->sell($kmb, 1);
        $this->assertSame(null, (new SaleService($this->db))->find($mainOrder), 'a MAIN sale cannot be opened from KMB (IDOR by id)');
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM sales_orders'), 'KMB sales history = KMB sales');
        $this->assertContains('KSO-', (string) $this->db->fetchValue('SELECT order_number FROM sales_orders WHERE id = ?', [$kmbOrder]), 'KMB numbers its own sales');
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM inventory_movements WHERE product_id = ? AND movement_type = \'sale\'', [$kmb]));

        $this->in(Business::MAIN);
        $this->assertSame(null, (new SaleService($this->db))->find($kmbOrder), 'and the reverse');
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM inventory_movements WHERE product_id = ?', [$kmb]), 'KMB stock movements hidden from MAIN');

        // Reports and dashboard: each business totals its own sales only.
        $clock = static fn () => new DateTimeImmutable('2026-12-05 08:00:00 UTC');
        $r = new ReportService($this->db, $clock);
        $mainDay = $r->run('sales-daily', $r->normalise('sales-daily', ['from' => '2026-12-05', 'to' => '2026-12-05']));
        $this->assertSame('300.00', $mainDay['totals']['net']);
        $this->assertContains('MAIN', $mainDay['subtitle']);
        $this->assertSame('300.00', (new OwnerDashboardService($this->db, $clock))->build()['periods']['today']['net_sales']);
        $this->in(Business::KMB);
        $kmbDay = $r->run('sales-daily', $r->normalise('sales-daily', ['from' => '2026-12-05', 'to' => '2026-12-05']));
        $this->assertSame('80.00', $kmbDay['totals']['net']);
        $this->assertContains('KMB', $kmbDay['subtitle']);
        $this->assertSame('80.00', (new OwnerDashboardService($this->db, $clock))->build()['periods']['today']['net_sales']);
    }

    public function testTheDatabaseRefusesCrossBusinessWrites(): void
    {
        $this->in(Business::MAIN);
        $main = $this->product('Main Only', 'MO-1', '10.00', 5);
        $mainAccount = $this->cashAccount();

        $this->in(Business::KMB);
        // Writing stock for a MAIN product while KMB is selected.
        $this->refused(fn () => $this->db->insert('inventory_movements_all', [
            'product_id' => $main, 'movement_type' => 'adjustment_in', 'qty_change' => 1, 'reason' => 'x', 'created_by' => $this->admin,
        ]), 'another business|unknown product');
        // Editing a MAIN product through its base table while KMB is selected.
        $this->refused(fn () => $this->db->execute("UPDATE products_all SET name = 'hijacked' WHERE id = ?", [$main]));
        // Through the view, the MAIN row is simply not there.
        $this->assertSame(0, $this->db->execute("UPDATE products SET name = 'hijacked' WHERE id = ?", [$main]));
        // A KMB expense paid from a MAIN account.
        $kmbCat = $this->db->insert('expense_categories', ['name' => 'KMB Rent ' . bin2hex(random_bytes(2))]);
        $this->refused(fn () => $this->db->insert('expenses_all', [
            'business_id' => Business::KMB, 'expense_category_id' => $kmbCat, 'financial_account_id' => $mainAccount, 'expense_date' => '2026-12-05',
            'description' => 'x', 'amount' => '1.00', 'payment_method' => 'cash', 'created_by' => $this->admin,
        ]), 'Cross-business reference refused');
        // Rows can never be moved to the other business.
        Business::unscoped();
        $this->refused(fn () => $this->db->execute('UPDATE products_all SET business_id = 2 WHERE id = ?', [$main]), 'cannot be moved');

        // The application path gives a clean error too: a MAIN product in a KMB cart.
        $this->in(Business::KMB);
        $e = $this->assertThrows(ValidationException::class, fn () => (new SaleService($this->db))->checkout([
            'idempotency_key' => SaleService::newFormKey(), 'customer_type' => 'walk_in', 'payment_method' => 'cash',
            'financial_account_id' => (string) $this->cashAccount(),
            'items' => [['product_id' => (string) $main, 'qty' => '1', 'expected_price' => '10.00']],
        ], $this->admin));
        $this->assertContains('no longer exists', implode(' ', array_merge(...array_values($e->errors()))));
        $this->in(Business::MAIN);
        $this->assertSame('Main Only', (string) $this->db->fetchValue('SELECT name FROM products WHERE id = ?', [$main]), 'nothing changed');
    }

    // ---------------------------------------------------------------- money, distributors, history

    public function testFundsExpensesDistributorsAndPriceHistoryAreIndependent(): void
    {
        $finance = new FinanceService($this->db, static fn () => new DateTimeImmutable('2026-12-05 02:00:00 UTC'));
        $this->in(Business::MAIN);
        $mainAccount = $this->cashAccount();
        $finance->recordOpeningBalance($mainAccount, ['amount' => '1000', 'txn_date' => '2026-12-01'], $this->admin);
        $mainDist = (new DistributorService($this->db))->create(['name' => 'Same Distributor', 'distributor_type' => 'distributor', 'credit_allowed' => '1'], $this->admin);

        $this->in(Business::KMB);
        $kmbAccount = $this->cashAccount();
        $this->assertTrue($kmbAccount !== $mainAccount, 'KMB has its own cash account');
        $this->assertSame('0.00', $finance->balance($kmbAccount), 'KMB funds start at zero');
        $finance->recordOpeningBalance($kmbAccount, ['amount' => '250', 'txn_date' => '2026-12-01'], $this->admin);
        $kmbDist = (new DistributorService($this->db))->create(['name' => 'Same Distributor', 'distributor_type' => 'distributor', 'credit_allowed' => '1'], $this->admin);
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM distributors WHERE id IN (?, ?)', [$mainDist, $kmbDist]));
        $this->assertSame('250.00', (string) $this->db->fetchValue("SELECT SUM(amount) FROM funds_transactions WHERE direction = 'in'"));

        $kmbProduct = $this->product('KMB Soap', 'KS-1', '30.00', 2);
        (new ProductService($this->db))->update($kmbProduct, ['name' => 'KMB Soap', 'sku' => 'KS-1', 'unit' => 'pc', 'cost_price' => '55.00',
            'selling_price' => '35.00', 'reorder_level' => '1', 'status' => 'active', 'change_reason' => 'KMB supplier price'], $this->admin);
        $this->assertSame(2, (int) $this->db->fetchValue('SELECT COUNT(*) FROM product_price_history WHERE product_id = ?', [$kmbProduct]));

        $this->in(Business::MAIN);
        $this->assertSame('1000.00', (string) $this->db->fetchValue("SELECT SUM(amount) FROM funds_transactions WHERE direction = 'in'"), 'MAIN funds unaffected');
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM product_price_history WHERE product_id = ?', [$kmbProduct]), 'KMB cost history hidden from MAIN');
        $r = new ReportService($this->db, static fn () => new DateTimeImmutable('2026-12-05 08:00:00 UTC'));
        $fs = $r->run('financial-summary', $r->normalise('financial-summary', ['from' => '2026-12-01', 'to' => '2026-12-05']));
        $closing = array_values(array_filter($fs['rows'], static fn ($row) => str_starts_with((string) $row['item'], 'Funds at the end')))[0]['amount'];
        $this->assertSame('1000.00', $closing, 'MAIN financial summary: MAIN money only');

        // Audit entries carry their business; account events are shared.
        $this->in(Business::KMB);
        $this->assertTrue((int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'product.created' AND entity_id = ?", [$kmbProduct]) === 1);
        $this->in(Business::MAIN);
        $this->assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'product.created' AND entity_id = ?", [$kmbProduct]));
    }

    public function testEachBusinessHasItsOwnIdentityAndSettings(): void
    {
        $this->in(Business::MAIN);
        $mainName = (string) SettingsService::get('company.name');
        $this->in(Business::KMB);
        $this->assertSame('KMB', (string) SettingsService::get('company.name'), 'KMB receipts never show MAIN\'s name');
        $this->assertSame('', (string) SettingsService::get('company.tin'));
        $this->assertSame('KSO', (string) SettingsService::get('sales.order_prefix'));
        SettingsService::set('company.address', 'KMB Street 1', $this->admin);
        $this->in(Business::MAIN);
        $this->assertSame($mainName, (string) SettingsService::get('company.name'));
        $this->assertTrue((string) SettingsService::get('company.address') !== 'KMB Street 1', 'MAIN address unchanged');
        // Security settings stay shared.
        $this->in(Business::KMB);
        $kmbLock = SettingsService::int('security.login_max_attempts', 0);
        $this->in(Business::MAIN);
        $this->assertSame(SettingsService::int('security.login_max_attempts', 0), $kmbLock);
    }

    // ---------------------------------------------------------------- who may switch

    private function signIn(int $userId): void
    {
        $_SESSION = [];
        $u = $this->db->fetch('SELECT username FROM users WHERE id = ?', [$userId]);
        $r = Auth::service()->attempt((string) $u['username'], self::PASSWORD, '10.2.2.2');
        $this->assertSame(AuthService::OK, $r['status']);
        Auth::service()->login($r['user'], '10.2.2.2');
        Auth::forget();
    }

    private function switchTo(int $business): int
    {
        $router = new Router();
        $router->aliasMiddleware('csrf', CsrfMiddleware::class);
        $router->aliasMiddleware('auth', AuthMiddleware::class);
        $router->aliasMiddleware('role', RoleMiddleware::class);
        $router->globalMiddleware('csrf');
        $router->post('/business/switch', function () use ($business) {
            Business::choose($business, $this->db);
            return 'ok';
        })->middleware('auth', 'role:owner,admin');
        try {
            return $router->dispatch(new Request('POST', '/business/switch', [], ['_token' => Csrf::token(), 'business_id' => (string) $business]))->status();
        } catch (HttpException $e) {
            return $e->status();
        } finally {
            Auth::forget();
        }
    }

    public function testOnlyOwnerAndAdminCanSwitchAndStaffStayInTheirBusiness(): void
    {
        $owner = $this->user('owner', Business::MAIN);
        $cashierKmb = $this->user('finance', Business::KMB);

        $this->signIn($owner);
        $this->assertSame(200, $this->switchTo(Business::KMB));
        Business::reset();
        Business::applyForUser(Auth::user(), $this->db);
        $this->assertSame(Business::KMB, Business::id(), 'the Owner\'s choice is remembered for the session');

        $this->signIn($cashierKmb);
        $this->assertSame(403, $this->switchTo(Business::MAIN), 'a cashier cannot use the switcher');
        $_SESSION['business_id'] = Business::MAIN;   // even a tampered session value is ignored
        Business::reset();
        Business::applyForUser(Auth::user(), $this->db);
        $this->assertSame(Business::KMB, Business::id(), 'staff always work in their home business');
        $this->assertFalse(Business::canSwitch(Auth::user()));
        $this->assertTrue((int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'access.denied'") >= 1, 'refusal audited');
    }
}
