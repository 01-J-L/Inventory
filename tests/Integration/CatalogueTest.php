<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Exceptions\ValidationException;
use App\Services\AuditService;
use App\Services\AuthService;
use App\Services\CategoryService;
use App\Services\InventoryService;
use App\Services\PermissionService;
use App\Services\ProductService;
use App\Services\SettingsService;
use App\Services\SupplierService;
use DomainException;
use Tests\TestCase;
use Tests\TestDatabase;

/**
 * Phase 6: products, categories, suppliers and stock adjustments.
 * Each test runs inside a transaction that is rolled back.
 */
final class CatalogueTest extends TestCase
{
    private Database $db;
    private ProductService $products;
    private InventoryService $inventory;
    private int $actor;

    public function setUp(): void
    {
        $this->db = TestDatabase::get();
        $this->db->pdo()->beginTransaction();
        SettingsService::clearCache();
        PermissionService::useDatabase($this->db);
        AuditService::useDatabase($this->db);
        Auth::useService(new AuthService($this->db));
        $_SESSION = [];
        $this->products = new ProductService($this->db);
        $this->inventory = new InventoryService($this->db);
        $this->actor = $this->user('cat_owner', 'owner');
    }

    public function tearDown(): void
    {
        Auth::useService(null);
        PermissionService::useDatabase(null);
        AuditService::useDatabase(null);
        $_SESSION = [];
        if ($this->db->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    private function user(string $username, string $role): int
    {
        return $this->db->insert('users', [
            'role_id' => (int) $this->db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]),
            'username' => $username, 'email' => $username . '@example.test', 'full_name' => ucfirst($username),
            'password_hash' => password_hash('Halaman-2026-ok', PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
    }

    private function signIn(string $username): void
    {
        $service = Auth::service();
        $r = $service->attempt($username, 'Halaman-2026-ok', '10.0.0.9');
        $service->login($r['user'], '10.0.0.9');
        Auth::forget();
    }

    /** @param array<string, mixed> $extra */
    private function product(array $extra = []): int
    {
        return $this->products->create($extra + [
            'name' => 'Test Product ' . bin2hex(random_bytes(3)),
            'unit' => 'bottle', 'cost_price' => '100.00', 'selling_price' => '150.00',
            'reorder_level' => '5', 'status' => 'active',
        ], $this->actor);
    }

    /** @return array<string, string> */
    private function errors(callable $fn): array
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            return array_map(static fn ($m) => is_array($m) ? implode(' ', $m) : (string) $m, $e->errors());
        }
        $this->assertTrue(false, 'expected a ValidationException');
        return [];
    }

    // ---------------------------------------------------------------- products

    public function testCreateProductStartsWithZeroStockAndGeneratedSku(): void
    {
        $next = $this->products->generateSku();
        $this->assertTrue((bool) preg_match('/^[A-Z0-9-]+-\d{4}$/', $next), "SKU format: {$next}");
        $id = $this->product(['sku' => '']);
        $p = $this->products->find($id);
        $this->assertSame($next, $p['sku']);
        $this->assertSame(0, (int) $p['stock_qty']);
        $this->assertSame($this->actor, (int) $p['created_by']);
        $this->assertTrue($this->products->generateSku() !== $next, 'next SKU moves on');
    }

    public function testStockCannotBeSetThroughTheProductForm(): void
    {
        $id = $this->product(['stock_qty' => '500', 'avg_cost' => '1.00']);
        $p = $this->products->find($id);
        $this->assertSame(0, (int) $p['stock_qty'], 'stock_qty ignored on create');
        $this->products->update($id, ['name' => $p['name'], 'reorder_level' => '5', 'status' => 'active', 'unit' => 'bottle',
            'cost_price' => '100.00', 'selling_price' => '150.00', 'stock_qty' => '999'], $this->actor);
        $this->assertSame(0, (int) $this->products->find($id)['stock_qty'], 'stock_qty ignored on update');
    }

    public function testProductValidation(): void
    {
        $e = $this->errors(fn () => $this->products->create(['name' => '', 'reorder_level' => '-1', 'status' => 'draft', 'cost_price' => 'abc'], $this->actor));
        $this->assertTrue(isset($e['name']), 'name required');
        $this->assertTrue(isset($e['reorder_level']), 'reorder level not negative');
        $this->assertTrue(isset($e['cost_price']), 'cost must be a number');

        $e = $this->errors(fn () => $this->products->create(['name' => 'No Price Yet', 'reorder_level' => '1', 'status' => 'active'], $this->actor));
        $this->assertTrue(isset($e['selling_price']) || isset($e['unit']) || isset($e['status']), 'active needs unit and prices');

        $id = $this->products->create(['name' => 'No Price Yet', 'reorder_level' => '1', 'status' => 'draft'], $this->actor);
        $this->assertSame('draft', $this->products->find($id)['status'], 'draft may have no price (workbook items)');
        $this->assertThrows(DomainException::class, fn () => $this->products->setStatus($id, 'active', $this->actor), 'draft without price cannot be activated');
    }

    public function testNamesSkusAndBarcodesAreUnique(): void
    {
        $id = $this->product(['name' => 'Unique Name', 'sku' => 'abc-1', 'barcode' => '4800001112223']);
        $this->assertSame('ABC-1', $this->products->find($id)['sku'], 'SKU uppercased');
        $e = $this->errors(fn () => $this->product(['name' => 'unique name']));
        $this->assertTrue(isset($e['name']), 'duplicate name (case-insensitive)');
        $e = $this->errors(fn () => $this->product(['sku' => 'ABC-1']));
        $this->assertTrue(isset($e['sku']), 'duplicate SKU');
        $e = $this->errors(fn () => $this->product(['barcode' => '4800001112223']));
        $this->assertTrue(isset($e['barcode']), 'duplicate barcode');
        // Saving the same product with its own values is fine.
        $p = $this->products->find($id);
        $changed = $this->products->update($id, ['name' => 'Unique Name', 'sku' => 'ABC-1', 'barcode' => '4800001112223', 'unit' => 'bottle',
            'cost_price' => '100.00', 'selling_price' => '150.00', 'reorder_level' => '5', 'status' => 'active'], $this->actor);
        $this->assertSame([], $changed, 'no changes detected');
        $this->assertSame($p['updated_at'], $this->products->find($id)['updated_at']);
    }

    public function testInactiveCategoryOrSupplierIsRefused(): void
    {
        $cats = new CategoryService($this->db);
        $cat = $cats->create(['name' => 'Old Line'], $this->actor);
        $cats->setActive($cat, false, $this->actor);
        $e = $this->errors(fn () => $this->product(['category_id' => (string) $cat]));
        $this->assertTrue(isset($e['category_id']));
        $e = $this->errors(fn () => $this->product(['supplier_id' => '999999']));
        $this->assertTrue(isset($e['supplier_id']));
    }

    public function testEditsAreAuditedWithBeforeAndAfter(): void
    {
        $id = $this->product(['name' => 'Audit Me']);
        $changed = $this->products->update($id, ['name' => 'Audit Me', 'unit' => 'pack', 'cost_price' => '100.00', 'selling_price' => '175.50',
            'reorder_level' => '5', 'status' => 'active'], $this->actor);
        $this->assertSame(['unit', 'selling_price'], $changed);
        $log = $this->db->fetch("SELECT * FROM audit_logs WHERE action = 'product.updated' AND entity_id = ? ORDER BY id DESC LIMIT 1", [$id]);
        $before = json_decode((string) $log['before_json'], true);
        $after = json_decode((string) $log['after_json'], true);
        $this->assertSame('bottle', $before['unit']);
        $this->assertSame('pack', $after['unit']);
        $this->assertSame('175.50', $after['selling_price']);
        $this->assertFalse(isset($after['name']), 'unchanged fields not logged');
        $this->assertFalse(isset($after['sku']), 'a blank SKU on edit keeps the current SKU');
        $this->assertSame(['product.updated', 'product.created'], array_column($this->products->history($id), 'action'));
    }

    public function testDeactivatedProductIsHiddenButKept(): void
    {
        $id = $this->product(['name' => 'Retired Item']);
        $this->products->setStatus($id, 'inactive', $this->actor);
        $this->assertSame('inactive', $this->products->find($id)['status'], 'row still exists');
        $names = array_column($this->products->search(['q' => 'Retired Item'])['data'], 'name');
        $this->assertSame([], $names, 'hidden from the default list');
        $names = array_column($this->products->search(['q' => 'Retired Item', 'status' => 'inactive'])['data'], 'name');
        $this->assertSame(['Retired Item'], $names, 'shown when asked for');
        $this->assertThrows(\Throwable::class, fn () => $this->db->execute('DELETE FROM products WHERE id = ?', [$id]), 'database refuses deletes');
    }

    public function testMarginMath(): void
    {
        $m = ProductService::margin('100.00', '150.00');
        $this->assertSame(50.0, $m['profit']);
        $this->assertSame(33.3, round($m['margin_pct'], 1));
        $this->assertSame(50.0, round($m['markup_pct'], 1));
        $this->assertSame(null, ProductService::margin(null, '150.00'), 'no margin without a cost');
    }

    // ---------------------------------------------------------------- inventory

    public function testOpeningStockOnlyOnceAndSetsAverageCost(): void
    {
        $id = $this->product();
        $this->inventory->adjust(['product_id' => (string) $id, 'type' => 'opening', 'qty' => '20', 'unit_cost' => '90', 'reason' => 'First count'], $this->actor);
        $p = $this->products->find($id);
        $this->assertSame(20, (int) $p['stock_qty'], 'trigger updated stock');
        $this->assertSame('90.0000', $p['avg_cost']);
        $this->assertThrows(DomainException::class, fn () => $this->inventory->adjust(
            ['product_id' => (string) $id, 'type' => 'opening', 'qty' => '5', 'reason' => 'Second try'], $this->actor
        ), 'second opening refused');
    }

    public function testWeightedAverageCost(): void
    {
        $id = $this->product();
        $this->inventory->adjust(['product_id' => (string) $id, 'type' => 'opening', 'qty' => '10', 'unit_cost' => '100', 'reason' => 'Opening'], $this->actor);
        $this->inventory->adjust(['product_id' => (string) $id, 'type' => 'adjustment_in', 'qty' => '30', 'unit_cost' => '120', 'reason' => 'Found box'], $this->actor);
        // (10 × 100 + 30 × 120) / 40 = 115
        $this->assertSame('115.0000', $this->products->find($id)['avg_cost']);
        $this->inventory->adjust(['product_id' => (string) $id, 'type' => 'adjustment_out', 'qty' => '4', 'reason' => 'Damaged'], $this->actor);
        $p = $this->products->find($id);
        $this->assertSame(36, (int) $p['stock_qty']);
        $this->assertSame('115.0000', $p['avg_cost'], 'removing stock leaves the average unchanged');
        $this->assertSame(115.0, InventoryService::weightedAverage(10, 100.0, 30, 120.0));
        $this->assertSame(80.0, InventoryService::weightedAverage(0, 0.0, 5, 80.0), 'from empty');
    }

    public function testStockNeverGoesNegativeAndReasonIsRequired(): void
    {
        $id = $this->product();
        $this->inventory->adjust(['product_id' => (string) $id, 'type' => 'opening', 'qty' => '3', 'reason' => 'Opening'], $this->actor);
        $this->assertThrows(DomainException::class, fn () => $this->inventory->adjust(
            ['product_id' => (string) $id, 'type' => 'adjustment_out', 'qty' => '4', 'reason' => 'Too many'], $this->actor
        ));
        $e = $this->errors(fn () => $this->inventory->adjust(['product_id' => (string) $id, 'type' => 'adjustment_in', 'qty' => '2', 'reason' => ''], $this->actor));
        $this->assertTrue(isset($e['reason']), 'reason required');
        $e = $this->errors(fn () => $this->inventory->adjust(['product_id' => (string) $id, 'type' => 'adjustment_in', 'qty' => '-2', 'reason' => 'neg'], $this->actor));
        $this->assertTrue(isset($e['qty']), 'qty must be positive');
        $e = $this->errors(fn () => $this->inventory->adjust(['product_id' => (string) $id, 'type' => 'sale', 'qty' => '1', 'reason' => 'sneaky'], $this->actor));
        $this->assertTrue(isset($e['type']), 'sale movements cannot be faked as adjustments');
        $this->assertSame(3, (int) $this->products->find($id)['stock_qty'], 'nothing changed');
    }

    public function testInactiveProductCannotBeAdjusted(): void
    {
        $id = $this->product();
        $this->products->setStatus($id, 'inactive', $this->actor);
        $this->assertThrows(DomainException::class, fn () => $this->inventory->adjust(
            ['product_id' => (string) $id, 'type' => 'adjustment_in', 'qty' => '1', 'reason' => 'Found'], $this->actor
        ));
    }

    public function testMovementsAreAuditedAndImmutable(): void
    {
        $id = $this->product();
        $mid = $this->inventory->adjust(['product_id' => (string) $id, 'type' => 'opening', 'qty' => '8', 'reason' => 'Opening count'], $this->actor);
        $m = $this->inventory->movements(['product' => (string) $id])['data'];
        $this->assertSame(1, count($m));
        $this->assertSame(8, (int) $m[0]['balance_after']);
        $this->assertSame('Opening count', $m[0]['reason']);
        $audit = (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'inventory.adjusted' AND entity_id = ?", [$id]);
        $this->assertSame(1, $audit, 'adjustment is in the audit trail');
        $this->assertThrows(\Throwable::class, fn () => $this->db->execute('UPDATE inventory_movements SET qty_change = 100 WHERE id = ?', [$mid]));
        $this->assertThrows(\Throwable::class, fn () => $this->db->execute('DELETE FROM inventory_movements WHERE id = ?', [$mid]));
    }

    public function testSummaryTotalsAndStockStates(): void
    {
        $a = $this->product(['name' => 'Sum A', 'reorder_level' => '5']);
        $b = $this->product(['name' => 'Sum B', 'reorder_level' => '5', 'selling_price' => '200.00']);
        $this->product(['name' => 'Sum C']);
        $this->inventory->adjust(['product_id' => (string) $a, 'type' => 'opening', 'qty' => '4', 'unit_cost' => '100', 'reason' => 'x x'], $this->actor);
        $this->inventory->adjust(['product_id' => (string) $b, 'type' => 'opening', 'qty' => '10', 'unit_cost' => '50', 'reason' => 'x x'], $this->actor);
        $s = $this->inventory->summary(['q' => 'Sum ']);
        $this->assertSame(3, (int) $s['totals']['products']);
        $this->assertSame(14, (int) $s['totals']['units']);
        $this->assertSame(900.0, (float) $s['totals']['cost_value'], '4×100 + 10×50');
        $this->assertSame(2600.0, (float) $s['totals']['retail_value'], '4×150 + 10×200');
        $this->assertSame(1, (int) $s['totals']['low_count']);
        $this->assertSame(1, (int) $s['totals']['out_count']);
        $this->assertSame('Sum C', $s['data'][0]['name'], 'out of stock listed first');
        $this->assertSame(['Sum A'], array_column($this->inventory->summary(['q' => 'Sum ', 'stock' => 'low'])['data'], 'name'));
        $this->assertSame('low', InventoryService::stockState(5, 5));
        $this->assertSame('ok', InventoryService::stockState(6, 5));
        $this->assertSame('out', InventoryService::stockState(0, 5));
    }

    // ---------------------------------------------------------------- categories & suppliers

    public function testCategoriesAndSuppliers(): void
    {
        $cats = new CategoryService($this->db);
        $id = $cats->create(['name' => 'Supplements'], $this->actor);
        $e = $this->errors(fn () => $cats->create(['name' => 'supplements'], $this->actor));
        $this->assertTrue(isset($e['name']), 'category names unique');
        $this->product(['category_id' => (string) $id]);
        $row = array_values(array_filter($cats->all(), static fn ($c) => (int) $c['id'] === $id))[0];
        $this->assertSame(1, (int) $row['product_count']);

        $sup = new SupplierService($this->db);
        $e = $this->errors(fn () => $sup->create(['name' => 'Bad Phone', 'phone' => 'call me', 'email' => 'nope'], $this->actor));
        $this->assertTrue(isset($e['phone']) && isset($e['email']));
        $sid = $sup->create(['name' => 'Green Farms', 'phone' => '0917 123 4567', 'email' => 'Orders@GreenFarms.test'], $this->actor);
        $this->assertSame('orders@greenfarms.test', $sup->find($sid)['email']);
        $this->product(['supplier_id' => (string) $sid]);
        $this->assertSame(1, count($sup->products($sid)));
        $sup->setStatus($sid, 'inactive', $this->actor);
        $this->assertFalse(in_array($sid, array_map('intval', array_column($sup->options(), 'id')), true), 'inactive supplier not offered');
    }

    // ---------------------------------------------------------------- what each role sees

    public function testWarehouseSeesStockButNoMoneyValuation(): void
    {
        $id = $this->product(['name' => 'View Check']);
        $this->inventory->adjust(['product_id' => (string) $id, 'type' => 'opening', 'qty' => '7', 'unit_cost' => '100', 'reason' => 'x x'], $this->actor);
        $render = function (string $role): array {
            $_SESSION = [];
            $this->user("v_{$role}", $role);
            $this->signIn("v_{$role}");
            $inv = View::render('inventory/index', ['title' => 'Inventory', 'pager' => $this->inventory->summary([]), 'query' => [], 'categories' => []]);
            $prod = $this->products->find((int) $this->db->fetchValue("SELECT id FROM products WHERE name = 'View Check'"));
            $show = View::render('products/show', ['title' => 'x', 'product' => $prod, 'movements' => [], 'history' => []]);
            return [$inv, $show];
        };
        [$inv, $show] = $render('warehouse');
        $this->assertContains('Units in stock', $inv);
        $this->assertNotContains('Stock value', $inv);
        $this->assertNotContains('₱700', $inv);
        $this->assertNotContains('Margin', $show);
        $this->assertNotContains('Adjust stock', $show, 'no adjust button for Warehouse');
        $this->assertContains('Edit', $show, 'Warehouse may edit items');

        [$inv, $show] = $render('owner');
        $this->assertContains('Stock value at cost', $inv);
        $this->assertContains('₱700.00', $inv);
        $this->assertContains('Margin', $show);
        $this->assertContains('Adjust stock', $show);

        [$inv, $show] = $render('finance');
        $this->assertContains('Stock value at cost', $inv, 'Finance sees valuation');
        $this->assertNotContains('>Edit<', $show, 'Finance is read-only on items');
    }
}
