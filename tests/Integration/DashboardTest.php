<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Services\AuditService;
use App\Services\AuthService;
use App\Services\DashboardService;
use App\Services\PermissionService;
use App\Services\SettingsService;
use DateTimeImmutable;
use DateTimeZone;
use Tests\TestCase;
use Tests\TestDatabase;

/**
 * Inventory-only dashboard and shared interface.
 */
final class DashboardTest extends TestCase
{
    private Database $db;

    private int $admin;

    private DateTimeImmutable $now;

    public function setUp(): void
    {
        $this->db = TestDatabase::get();
        $this->db->pdo()->beginTransaction();
        SettingsService::clearCache();
        PermissionService::useDatabase($this->db);
        AuditService::useDatabase($this->db);
        Auth::useService(new AuthService($this->db));
        $_SESSION = [];
        // Saturday Nov 28, 2026, 10:00 in Manila (= 02:00 UTC)
        $this->now = new DateTimeImmutable('2026-11-28 10:00:00', new DateTimeZone('Asia/Manila'));
        $this->admin = $this->user('dash_admin', 'admin');
    }

    public function tearDown(): void
    {
        Auth::useService(null);
        PermissionService::useDatabase(null);
        AuditService::useDatabase(null);
        App::setRouter(null);
        $_SESSION = [];
        if (isset($this->db) && $this->db->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    // ------------------------------------------------------------------ helpers

    private function user(string $username, string $role): int
    {
        return $this->db->insert('users', [
            'role_id' => (int) $this->db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]),
            'username' => $username, 'email' => $username . '@example.test', 'full_name' => ucfirst($username) . ' Test',
            'password_hash' => password_hash('Halaman-2026-ok', PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
    }

    /** @return list<string> */
    private function codes(string $role): array
    {
        PermissionService::clearCache();
        return PermissionService::forRole((int) $this->db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]));
    }

    private function dashboard(string $role): array
    {
        return (new DashboardService($this->db, $this->codes($role), $this->now))->build();
    }

    private function product(string $sku, int $stock, int $reorder = 10, string $price = '150.00', string $cost = '100.00'): int
    {
        $id = $this->db->insert('products', ['sku' => $sku, 'name' => 'Item ' . $sku, 'unit' => 'pack', 'cost_price' => $cost,
            'selling_price' => $price, 'reorder_level' => $reorder, 'status' => 'active']);
        if ($stock > 0) {
            $this->db->insert('inventory_movements', ['product_id' => $id, 'movement_type' => 'opening', 'qty_change' => $stock, 'reason' => 'Test', 'created_by' => $this->admin]);
        }
        return $id;
    }

    private function stockIn(string $poNumber, string $total = '500.00'): void
    {
        $supplier = $this->db->insert('suppliers', ['name' => 'Supplier ' . $poNumber]);
        $productId = $this->product('PO-' . $poNumber, 0);
        $purchase = $this->db->insert('purchases', ['po_number' => $poNumber, 'supplier_id' => $supplier, 'purchase_date' => '2026-11-27',
            'subtotal' => $total, 'total' => $total, 'created_by' => $this->admin]);
        $this->db->insert('purchase_items', ['purchase_id' => $purchase, 'product_id' => $productId, 'qty' => 5,
            'unit_cost' => '100.00', 'line_total' => $total]);
    }

    // ------------------------------------------------------------------ permissions

    public function testEachRoleGetsOnlyItsWidgets(): void
    {
        $widgets = ['inventory', 'movements', 'purchases'];
        foreach (['warehouse', 'finance', 'owner', 'admin'] as $role) {
            $keys = array_values(array_diff(array_keys($this->dashboard($role)), ['generated_at', 'today_label', 'tasks']));
            $this->assertSame($widgets, $keys, $role);
        }
    }

    public function testWarehouseNeverReceivesPurchaseAmounts(): void
    {
        $this->stockIn('PO-T-1');

        $wh = $this->dashboard('warehouse')['purchases'];
        $this->assertFalse($wh['show_money']);
        $this->assertFalse(array_key_exists('total', $wh['recent'][0]), 'amount not even queried for Warehouse');
        $this->assertSame(5, (int) $wh['recent'][0]['units']);
    }

    public function testPurchaseAmountsFollowTheReportPermission(): void
    {
        $this->stockIn('PO-T-2');

        $fin = $this->dashboard('finance')['purchases'];
        $this->assertTrue($fin['show_money']);
        $this->assertSame('500.00', (string) $fin['recent'][0]['total']);

        $codes = array_values(array_diff($this->codes('finance'), ['reports.view']));
        $limited = (new DashboardService($this->db, $codes, $this->now))->build()['purchases'];
        $this->assertFalse($limited['show_money']);
        $this->assertFalse(array_key_exists('total', $limited['recent'][0]));
    }

    public function testTasksAreGatedByPermission(): void
    {
        $wh = implode(' | ', array_column($this->dashboard('warehouse')['tasks'], 'text'));
        $this->assertContains('13 products still need', $wh, 'Warehouse registers items');
        $this->assertNotContains('address', $wh);
        $this->assertNotContains('locked', $wh);

        $fin = implode(' | ', array_column($this->dashboard('finance')['tasks'], 'text'));
        $this->assertNotContains('products still need', $fin, 'Finance cannot edit items');
        $this->assertNotContains('address', $fin);
        $this->assertNotContains('locked', $fin);

        $this->db->execute("UPDATE users SET locked_until = UTC_TIMESTAMP() + INTERVAL 10 MINUTE WHERE id = ?", [$this->user('locked_one', 'finance')]);
        $admin = implode(' | ', array_column($this->dashboard('admin')['tasks'], 'text'));
        $this->assertContains('1 account is locked', $admin);
        $this->assertContains('business address is not set', $admin);
    }

    // ------------------------------------------------------------------ figures

    public function testInventoryCounts(): void
    {
        $this->product('INV-OUT', 0);
        $this->product('INV-LOW', 4, 10);
        $this->product('INV-OK', 50, 10);
        $s = $this->dashboard('warehouse')['inventory']['stats'];
        $this->assertSame(16, $s['products'], '13 workbook drafts + 3');
        $this->assertSame(3, $s['active']);
        $this->assertSame(13, $s['draft']);
        $this->assertSame(54, $s['stock_qty']);
        $this->assertSame(1, $s['low_stock']);
        $this->assertSame(1, $s['out_of_stock']);
        $low = array_column($this->dashboard('warehouse')['inventory']['low_items'], 'sku');
        $this->assertSame(['INV-OUT', 'INV-LOW'], $low, 'emptiest first');
    }

    // ------------------------------------------------------------------ interface

    private function signIn(string $username): void
    {
        $service = Auth::service();
        $r = $service->attempt($username, 'Halaman-2026-ok', '10.0.0.1');
        $service->login($r['user'], '10.0.0.1');
        Auth::forget();
    }

    private function renderDashboard(string $role): string
    {
        $this->user("view_{$role}", $role);
        $this->signIn("view_{$role}");
        $data = (new DashboardService($this->db, Auth::permissions(), $this->now))->build();
        return View::render('dashboard/index', ['title' => 'Dashboard', 'user' => Auth::user(), 'd' => $data]);
    }

    public function testWarehouseDashboardPageShowsNoMoneyAtAll(): void
    {
        $this->stockIn('PO-UI-1');
        $html = $this->renderDashboard('warehouse');
        $this->assertNotContains(peso('500.00'), $html, 'no purchase amount anywhere');
        foreach (['Today&apos;s sales', 'Sales this month', 'Available funds', 'Net profit', 'Distributor balances', 'chart.umd'] as $hidden) {
            $this->assertNotContains($hidden, $html);
        }
        $this->assertContains('Units in stock', $html);
        $this->assertContains('Low and out-of-stock items', $html);
        $this->assertContains('Recent stock movements', $html);
    }

    public function testFinanceDashboardPageShowsPurchaseAmountsWithoutChart(): void
    {
        $this->stockIn('PO-UI-2');
        $html = $this->renderDashboard('finance');
        $this->assertContains('Recent stock-in', $html);
        $this->assertContains(peso('500.00'), $html);
        $this->assertNotContains('data-chart=', $html);
        $this->assertNotContains('chart.umd.min.js', $html);
        $this->assertNotContains('<script>', $html, 'no inline scripts (CSP)');
        $this->assertFalse((bool) preg_match('/\sstyle="/', $html), 'no inline styles (CSP)');
    }

    public function testNavigationShowsOnlyExistingPermittedPages(): void
    {
        $this->user('nav_wh', 'warehouse');
        $this->signIn('nav_wh');
        $labels = fn () => array_merge(...array_map(static fn ($s) => array_column($s['items'], 'label'), navigation('/')));
        App::setRouter(null);
        $sales = ['Point of sale', 'Sales history', 'Distributors'];
        $finance = ['Expenses', 'Funds'];
        $catalogue = ['Inventory summary', 'Stock movements', 'Products', 'Categories', 'Stock-in / Purchases', 'Suppliers'];
        $reports = ['Reports', 'Audit trail'];
        $this->assertSame(array_merge(['Dashboard'], $catalogue, ['Excel import']), $labels(), 'Warehouse: catalogue and import only');

        $_SESSION = [];
        $this->user('nav_fin', 'finance');
        $this->signIn('nav_fin');
        $this->assertSame(array_merge(['Dashboard'], $sales, $finance, $catalogue, $reports), $labels());

        $_SESSION = [];
        $this->user('nav_own', 'owner');
        $this->signIn('nav_own');
        $this->assertSame(array_merge(['Dashboard', 'Owner dashboard'], $sales, $finance, $catalogue, $reports, ['Users', 'Settings', 'Excel import', 'System check']), $labels(),
            'Owner: everything except user and settings changes, plus the Owner-only dashboard');
        $active = array_merge(...array_map(static fn ($s) => $s['items'], navigation('/products/12/edit')));
        $this->assertSame(['Products'], array_column(array_filter($active, static fn ($i) => $i['active']), 'label'), 'current page highlighted on sub-pages');
        $active = array_merge(...array_map(static fn ($s) => $s['items'], navigation('/inventory/movements')));
        $this->assertSame(['Stock movements'], array_column(array_filter($active, static fn ($i) => $i['active']), 'label'), 'longest match wins');
    }

    public function testActivityPageFiltersAndPaginates(): void
    {
        $id = $this->user('hist', 'finance');
        $service = new AuthService($this->db, fn () => strtotime('2026-11-20 03:00:00 UTC'));
        for ($i = 0; $i < 25; $i++) {
            // Every 5th attempt succeeds, which resets the failure counter, so the account never locks here.
            $service->attempt('hist', $i % 5 === 0 ? 'Halaman-2026-ok' : "wrong-{$i}-pass", $i < 12 ? '10.1.1.1' : '192.168.5.9');
        }
        $all = $service->loginHistoryPage($id, [], 1, 10);
        $this->assertSame(25, $all['total']);
        $this->assertSame(3, $all['last_page']);
        $this->assertSame(10, count($all['data']));
        $this->assertSame(5, $service->loginHistoryPage($id, ['result' => 'success'])['total']);
        $this->assertSame(13, $service->loginHistoryPage($id, ['q' => '192.168'])['total']);
        $this->assertSame(25, $service->loginHistoryPage($id, ['from' => '2026-11-20', 'to' => '2026-11-20'])['total'], 'Manila date of 03:00 UTC is Nov 20');
        $this->assertSame(0, $service->loginHistoryPage($id, ['from' => '2026-11-21'])['total']);
        $this->assertSame(0, $service->loginHistoryPage($id, ['q' => "%' OR 1=1 -- "])['total'], 'search is a literal match');
        $this->assertSame(3, $service->loginHistoryPage($id, [], 99, 10)['page'], 'page past the end becomes the last page');
    }
}
