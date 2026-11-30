<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Services\AuthService;
use App\Exceptions\ValidationException;
use App\Services\AuditService;
use App\Services\FinanceService;
use App\Services\ImportService;
use App\Services\PermissionService;
use App\Services\ProductService;
use App\Services\SettingsService;
use App\Services\SupplierService;
use App\Support\Spreadsheet\XlsxWriter;
use DateTimeImmutable;
use DomainException;
use Tests\TestCase;
use Tests\TestDatabase;

/**
 * Phase 13 completion test: imports with the business's own workbook
 * (tests/fixtures/NATURGANIC_CORPO_SALESofficial_5.xlsx, as received) and
 * with files covering every rule: mapping, preview, duplicates, errors,
 * confirmation, history and permissions.
 */
final class ImportTest extends TestCase
{
    private const WORKBOOK = __DIR__ . '/../fixtures/NATURGANIC_CORPO_SALESofficial_5.xlsx';

    private Database $db;
    private ImportService $imports;
    private int $owner;
    /** @var list<string> */
    private array $tmp = [];

    public function setUp(): void
    {
        $this->db = TestDatabase::get();
        $this->db->pdo()->beginTransaction();
        SettingsService::useDatabase($this->db);
        SettingsService::clearCache();
        PermissionService::useDatabase($this->db);
        PermissionService::clearCache();
        AuditService::useDatabase($this->db);
        $this->imports = new ImportService($this->db, fn () => new DateTimeImmutable('2026-11-28 02:00:00 UTC'));
        $this->owner = $this->user('imp_owner', 'owner');
    }

    public function tearDown(): void
    {
        // Uploaded copies of this test's files (the database rows roll back).
        foreach ($this->db->fetchAll("SELECT stored_path FROM import_batches WHERE file_name LIKE 'imptest-%' OR file_name LIKE 'NATURGANIC%'") as $b) {
            @unlink(storage_path('private_uploads/' . $b['stored_path']));
        }
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
        SettingsService::useDatabase(null);
        PermissionService::useDatabase(null);
        AuditService::useDatabase(null);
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

    /** @return list<string> */
    private function perms(string $role): array
    {
        PermissionService::clearCache();
        return PermissionService::forRole((int) $this->db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]));
    }

    /** A $_FILES-style entry for a copy of $path (the upload moves it). */
    private function file(string $path, string $name): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'imp');
        copy($path, $tmp);
        $this->tmp[] = $tmp;
        return ['name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)];
    }

    private function csv(array $rows, string $name = 'imptest.csv'): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'csv');
        $h = fopen($tmp, 'w');
        foreach ($rows as $r) {
            fputcsv($h, $r, ',', '"', '');
        }
        fclose($h);
        $this->tmp[] = $tmp;
        return $this->file($tmp, $name);
    }

    private function xlsx(array $rows, string $name = 'imptest.xlsx', string $sheet = 'Data'): array
    {
        $w = new XlsxWriter();
        $w->addSheet($sheet, array_map(static fn ($r) => array_map(static fn ($v) => $v === null ? null : [$v, 'text'], $r), $rows));
        $tmp = tempnam(sys_get_temp_dir(), 'xls');
        file_put_contents($tmp, $w->toString());
        $this->tmp[] = $tmp;
        return $this->file($tmp, $name);
    }

    /** Upload, accept the suggested mapping (plus overrides) and return the batch id. */
    private function prepare(string $type, array $file, array $input = [], string $role = 'owner'): int
    {
        $id = $this->imports->upload($type, $file, $this->owner, $this->perms($role));
        $layout = $this->imports->layout($this->imports->find($id), $input['sheet'] ?? null, $input['header_row'] ?? null);
        $map = array_map(static fn ($c) => $c === null ? '' : (string) $c, $layout['mapping']);
        $this->imports->saveMapping($id, ['sheet' => $layout['sheet'], 'header_row' => (string) $layout['header_row'], 'map' => array_merge($map, $input['map'] ?? [])] + $input, $this->owner, $this->perms($role));
        return $id;
    }

    private function analysis(int $id): array
    {
        return $this->imports->analyse($this->imports->find($id));
    }

    private function count(string $table): int
    {
        return (int) $this->db->fetchValue("SELECT COUNT(*) FROM {$table}");
    }

    // ---------------------------------------------------------------- the business workbook

    public function testWorkbookIsReadAndItsProductSheetIsFoundAutomatically(): void
    {
        $id = $this->imports->upload('products', $this->file(self::WORKBOOK, 'NATURGANIC_CORPO_SALESofficial_5.xlsx'), $this->owner, $this->perms('owner'));
        $layout = $this->imports->layout($this->imports->find($id));
        $this->assertSame(['REGISTER THE ITEM', 'Purchase', 'SALES', 'Summary', 'Chart1 Daily Sales', 'Reports', 'Settings', 'Expenses', 'COMPANY FUNDS'], $layout['sheets']);
        $this->assertSame(['Chart1 Daily Sales', 'Settings'], $layout['hidden']);
        $this->assertSame('REGISTER THE ITEM', $layout['sheet'], 'the sheet whose headers match products best');
        $this->assertSame(8, $layout['header_row'], 'header row under the instructions');
        $this->assertSame(1, $layout['mapping']['name'], 'column B "Name"');
        $this->assertSame(2, $layout['mapping']['cost_price'], 'column C "Cost Price"');
        $this->assertSame(3, $layout['mapping']['selling_price'], 'column D "Retail Price"');
        $this->assertSame('B — Name', $layout['columns'][1]);
    }

    public function testWorkbookProductsAndDistributorsAreAllRecognisedAsAlreadyRegistered(): void
    {
        // The installer already loaded the workbook's 13 products and 4 distributors (seeder 03).
        $products = $this->count('products');
        $id = $this->prepare('products', $this->file(self::WORKBOOK, 'NATURGANIC_CORPO_SALESofficial_5.xlsx'));
        $a = $this->analysis($id);
        $this->assertSame(['new' => 0, 'update' => 0, 'duplicate' => 13, 'unchanged' => 0, 'error' => 0], $a['counts']);
        $this->assertSame('WAKOUCHA BLACK TEA', $a['rows'][0]['values']['name']);
        $this->assertSame(9, $a['rows'][0]['row_no']);
        $this->assertContains('NGC-0001', $a['rows'][0]['messages'][0]);
        $c = $this->imports->commit($id, $this->owner, $this->perms('owner'));
        $this->assertSame(['inserted' => 0, 'updated' => 0, 'skipped' => 13, 'errors' => 0], $c);
        $this->assertSame($products, $this->count('products'), 'nothing duplicated');

        $dist = $this->count('distributors');
        $id = $this->prepare('distributors', $this->file(self::WORKBOOK, 'NATURGANIC_CORPO_SALESofficial_5.xlsx'));
        $b = $this->imports->find($id);
        $this->assertSame('REGISTER THE ITEM', $b['settings']['sheet']);
        $this->assertSame(0, $b['settings']['mapping']['name'], 'column A "DISTRIBUTOR NAME"');
        $a = $this->analysis($id);
        $this->assertSame(4, $a['counts']['duplicate']);
        $this->assertSame(['LANCE', 'LHEN', 'MJ', 'NATURGANIC'], array_map(static fn ($r) => $r['values']['name'], $a['rows']));
        $this->imports->commit($id, $this->owner, $this->perms('owner'));
        $this->assertSame($dist, $this->count('distributors'));
    }

    public function testWorkbookOnAnEmptySystemImportsEveryProductExactlyOnce(): void
    {
        // Simulate a system that does not have the workbook's records yet.
        $this->db->execute("UPDATE products SET name = CONCAT('OLD ', id), sku = CONCAT('OLD-', id)");
        $this->db->execute("UPDATE distributors SET name = CONCAT('OLD ', id)");
        $before = $this->count('products');

        $id = $this->prepare('products', $this->file(self::WORKBOOK, 'NATURGANIC_CORPO_SALESofficial_5.xlsx'));
        $a = $this->analysis($id);
        $this->assertSame(13, $a['counts']['new']);
        $this->assertSame(['inserted' => 13, 'updated' => 0, 'skipped' => 0, 'errors' => 0], $this->imports->commit($id, $this->owner, $this->perms('owner')));
        $this->assertSame($before + 13, $this->count('products'));
        $names = array_column($this->db->fetchAll("SELECT name FROM products WHERE name NOT LIKE 'OLD %' ORDER BY id"), 'name');
        $this->assertSame(['WAKOUCHA BLACK TEA', 'BLACK GARLIC CAPSULE', 'FULVATEMAX (1 LITER)', 'FULVATEMAX (500 ML)', 'HUMIVET', 'BARAKO BOAR ODORANT (100ML)',
            'BARAKO BOAR ODORANT (300ML)', 'WAGGIEWASH SHAMPOO', 'V-comb', 'Wuji Fan', 'BARAKO BOAR ODORANT (30ML)', 'TickFlea Remover', '1L PET Bottles'], $names, 'exact names, workbook order');
        $p = $this->db->fetch("SELECT * FROM products WHERE name = 'HUMIVET'");
        $this->assertSame('draft', $p['status'], 'no unit or prices in the workbook, so not sellable');
        $this->assertSame(null, $p['cost_price'], 'nothing invented');
        $this->assertSame(0, (int) $p['stock_qty'], 'stock never changes in a product import');
        $this->assertTrue((bool) preg_match('/^NGC-\d{4}$/', $p['sku']), 'SKU generated');
        $this->assertSame(13, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'product.created' AND user_id = ?", [$this->owner]), 'each audited');

        // The same file again: recognised, and every row a duplicate.
        $again = $this->prepare('products', $this->file(self::WORKBOOK, 'NATURGANIC_CORPO_SALESofficial_5.xlsx'));
        $this->assertSame([$id], array_map('intval', array_column($this->imports->sameFileImports($this->imports->find($again)), 'id')), 'same file detected');
        $this->assertSame(13, $this->analysis($again)['counts']['duplicate']);
        $this->assertSame(0, $this->imports->commit($again, $this->owner, $this->perms('owner'))['inserted']);
        $this->assertSame($before + 13, $this->count('products'));

        $id = $this->prepare('distributors', $this->file(self::WORKBOOK, 'NATURGANIC_CORPO_SALESofficial_5.xlsx'));
        $this->assertSame(4, $this->imports->commit($id, $this->owner, $this->perms('owner'))['inserted']);
        $this->assertSame('distributor', (string) $this->db->fetchValue("SELECT distributor_type FROM distributors WHERE name = 'LHEN'"));
    }

    public function testWorkbookExpensesSheetHasNoRowsSoNothingIsImported(): void
    {
        $acct = (new FinanceService($this->db))->createAccount(['name' => 'Imp Till', 'account_type' => 'cash'], $this->owner);
        $id = $this->prepare('expenses', $this->file(self::WORKBOOK, 'NATURGANIC_CORPO_SALESofficial_5.xlsx'), ['financial_account_id' => (string) $acct]);
        $b = $this->imports->find($id);
        $this->assertSame('Expenses', $b['settings']['sheet']);
        $this->assertSame(1, $b['settings']['header_row']);
        $this->assertSame(array_sum($this->analysis($id)['counts']), 0, 'the Expenses sheet only has headers and formulas');
    }

    // ---------------------------------------------------------------- products: rules

    public function testProductRowsAreValidatedAndOnlyGoodRowsAreSaved(): void
    {
        (new SupplierService($this->db))->create(['name' => 'Lance Trading'], $this->owner);
        $file = $this->csv([
            ['Product name', 'SKU', 'Category', 'Unit', 'Cost price', 'Retail price', 'Supplier'],
            ['Moringa Capsules', 'MOR-01', 'Supplements', 'bottle', '₱180.00', '250', 'Lance Trading'],
            ['Neem Soap', '', 'Soaps', 'bar', '45.5', '79', ''],
            ['', 'X-1', '', '', '', '', ''],
            ['Lemongrass Oil', 'LEM-1', '', 'bottle', 'abc', '120', ''],
            ['Moringa Capsules', 'MOR-02', '', '', '', '', ''],
            ['Ginger Tea', 'GIN-1', '', 'pack', '-5', '60', ''],
            ['Turmeric', 'TUR-1', '', '', '', '', 'Nobody Inc'],
            ['', '', '', '', '', '', ''],
            ['Draft Item', '', '', '', '', '', ''],
        ]);
        $id = $this->prepare('products', $file, ['activate' => '1']);
        $a = $this->analysis($id);
        $this->assertSame(['new' => 3, 'update' => 0, 'duplicate' => 0, 'unchanged' => 0, 'error' => 5], $a['counts']);
        $byRow = array_column($a['rows'], null, 'row_no');
        $this->assertContains('a new product needs a name', implode(' ', $byRow[4]['messages']));
        $this->assertContains('"abc" is not a number', implode(' ', $byRow[5]['messages']));
        $this->assertContains('Same name as row 2', implode(' ', $byRow[6]['messages']));
        $this->assertContains('from 0 to', implode(' ', $byRow[7]['messages']));
        $this->assertContains('Nobody Inc', implode(' ', $byRow[8]['messages']));
        $this->assertContains('New category "Supplements"', implode(' ', $byRow[2]['messages']));
        $this->assertSame(8, count($a['rows']), 'the blank row is not a row');

        $c = $this->imports->commit($id, $this->owner, $this->perms('owner'));
        $this->assertSame(['inserted' => 3, 'updated' => 0, 'skipped' => 0, 'errors' => 5], $c);
        $m = $this->db->fetch("SELECT p.*, c.name AS cat, s.name AS sup FROM products p LEFT JOIN product_categories c ON c.id = p.category_id LEFT JOIN suppliers s ON s.id = p.supplier_id WHERE p.sku = 'MOR-01'");
        $this->assertSame(['180.00', '250.00', 'bottle', 'Supplements', 'Lance Trading', 'active'], [$m['cost_price'], $m['selling_price'], $m['unit'], $m['cat'], $m['sup'], $m['status']]);
        $this->assertSame('45.50', (string) $this->db->fetchValue("SELECT cost_price FROM products WHERE name = 'Neem Soap'"));
        $this->assertSame('draft', (string) $this->db->fetchValue("SELECT status FROM products WHERE name = 'Draft Item'"), 'incomplete stays draft');
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM product_categories WHERE name = 'Supplements'"), 'category created once');
        $rows = $this->imports->results($id);
        $this->assertSame(8, $rows['total'], 'every non-empty row has a recorded result');
        $this->assertSame(5, $this->imports->results($id, 'error')['total']);
        $batch = $this->imports->find($id);
        $this->assertSame(['imported', 3, 5, 8], [$batch['status'], (int) $batch['inserted_rows'], (int) $batch['error_rows'], (int) $batch['total_rows']]);
    }

    public function testUpdateModeChangesOnlyTheGivenValues(): void
    {
        $ps = new ProductService($this->db);
        $id = $ps->create(['name' => 'Update Me', 'sku' => 'UPD-1', 'unit' => 'bottle', 'cost_price' => '100', 'selling_price' => '150', 'reorder_level' => '5', 'status' => 'active', 'description' => 'Keep this'], $this->owner);
        $file = $this->xlsx([['SKU', 'Name', 'Cost price', 'Retail price', 'Description'], ['UPD-1', 'Update Me', '110', '', null], ['upd-1', 'Update Me', '110', '', null]]);

        $skip = $this->prepare('products', $file);
        $this->assertSame('duplicate', $this->analysis($skip)['rows'][0]['status'], 'skip mode: matched by SKU');

        $file = $this->xlsx([['SKU', 'Name', 'Cost price', 'Retail price', 'Description'], ['UPD-1', 'Update Me', '110', '', null]]);
        $up = $this->prepare('products', $file, ['duplicates' => 'update']);
        $a = $this->analysis($up);
        $this->assertSame('update', $a['rows'][0]['status']);
        $this->assertContains('Cost price', $a['rows'][0]['messages'][0]);
        $this->assertSame(['inserted' => 0, 'updated' => 1, 'skipped' => 0, 'errors' => 0], $this->imports->commit($up, $this->owner, $this->perms('owner')));
        $p = $ps->find($id);
        $this->assertSame(['110.00', '150.00', 'Keep this', 'bottle'], [$p['cost_price'], $p['selling_price'], $p['description'], $p['unit']], 'empty cells erase nothing');
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'product.updated' AND entity_id = ?", [$id]));

        $same = $this->prepare('products', $this->xlsx([['SKU', 'Cost price'], ['UPD-1', '110']]), ['duplicates' => 'update']);
        $this->assertSame('unchanged', $this->analysis($same)['rows'][0]['status'], 'nothing to change');
    }

    // ---------------------------------------------------------------- suppliers, opening stock, expenses

    public function testSuppliersImportAndUpdate(): void
    {
        $id = $this->prepare('suppliers', $this->csv([['Supplier', 'Contact person', 'Phone', 'Email'], ['Green Farms', 'Ana Cruz', '0917 123 4567', 'ANA@green.test'], ['Bad Phone Co', '', 'call me', '']]));
        $this->assertSame(['inserted' => 1, 'updated' => 0, 'skipped' => 0, 'errors' => 1], $this->imports->commit($id, $this->owner, $this->perms('owner')));
        $s = $this->db->fetch("SELECT * FROM suppliers WHERE name = 'Green Farms'");
        $this->assertSame(['Ana Cruz', 'ana@green.test'], [$s['contact_person'], $s['email']]);
        $id = $this->prepare('suppliers', $this->csv([['Supplier', 'Address'], ['GREEN FARMS', 'Lipa City']], 'imptest2.csv'), ['duplicates' => 'update']);
        $this->assertSame(1, $this->imports->commit($id, $this->owner, $this->perms('owner'))['updated'], 'matched regardless of capitals');
        $this->assertSame('Lipa City', (string) $this->db->fetchValue("SELECT address FROM suppliers WHERE name = 'Green Farms'"));
        $this->assertSame('Ana Cruz', (string) $this->db->fetchValue("SELECT contact_person FROM suppliers WHERE name = 'Green Farms'"));
    }

    public function testOpeningStockSetsStockAndValueOnceAndNeedsAuthority(): void
    {
        $ps = new ProductService($this->db);
        $a = $ps->create(['name' => 'Open A', 'sku' => 'OPN-A', 'unit' => 'pack', 'cost_price' => '50', 'selling_price' => '80', 'reorder_level' => '5', 'status' => 'active'], $this->owner);
        $b = $ps->create(['name' => 'Open B', 'sku' => 'OPN-B', 'reorder_level' => '5', 'status' => 'draft'], $this->owner);
        $file = $this->xlsx([['SKU', 'Qty', 'Unit cost'], ['OPN-A', 40, '52.5'], ['Open B', 10, null], ['NOPE-1', 5, '1'], ['OPN-A', 1, '1'], ['OPN-B', '2.5', '1']]);

        $this->assertThrows(DomainException::class, fn () => $this->imports->upload('opening_stock', $file, $this->owner, $this->perms('warehouse')), 'Warehouse cannot change stock by import');
        $id = $this->prepare('opening_stock', $this->xlsx([['SKU', 'Qty', 'Unit cost'], ['OPN-A', 40, '52.5'], ['Open B', 10, null], ['NOPE-1', 5, '1'], ['OPN-A', 1, '1'], ['OPN-B', '2.5', '1']]));
        $an = $this->analysis($id);
        $this->assertSame(['new' => 1, 'update' => 0, 'duplicate' => 0, 'unchanged' => 0, 'error' => 4], $an['counts']);
        $msgs = implode(' | ', array_merge(...array_column($an['rows'], 'messages')));
        $this->assertContains('has no cost price', $msgs, 'stock without a value is refused');
        $this->assertContains('NOPE-1', $msgs);
        $this->assertContains('Same product as row 2', $msgs);
        $this->assertContains('whole number', $msgs);

        $this->imports->commit($id, $this->owner, $this->perms('owner'));
        $p = $ps->find($a);
        $this->assertSame([40, '52.5000'], [(int) $p['stock_qty'], (string) $p['avg_cost']]);
        $mv = $this->db->fetch("SELECT movement_type, qty_change, unit_cost, reason FROM inventory_movements WHERE product_id = ?", [$a]);
        $this->assertSame(['opening', 40, '52.5000'], [$mv['movement_type'], (int) $mv['qty_change'], (string) $mv['unit_cost']]);
        $this->assertContains('import #' . $id, $mv['reason']);
        $this->assertSame(0, (int) $ps->find($b)['stock_qty']);

        $again = $this->prepare('opening_stock', $this->xlsx([['SKU', 'Qty', 'Unit cost'], ['OPN-A', 40, '52.5']], 'imptest3.xlsx'));
        $this->assertSame(1, $this->analysis($again)['counts']['duplicate'], 'opening stock only once');
        $this->imports->commit($again, $this->owner, $this->perms('owner'));
        $this->assertSame(40, (int) $ps->find($a)['stock_qty']);
    }

    public function testExpensesImportTakesMoneyFromTheChosenAccountAndSkipsRepeats(): void
    {
        $fin = new FinanceService($this->db);
        $acct = $fin->createAccount(['name' => 'Imp Cash', 'account_type' => 'cash'], $this->owner);
        $rows = [
            ['Date', 'Category', 'Description', 'Amount', 'Method', 'Reference'],
            ['10/5/2026', 'Utilities', 'Electric bill, September', '₱2,350.75', '', ''],
            ['2026-10-07', 'Rent', 'Stall rent, October', '5000', 'GCash', 'GC-123'],
            ['2026-10-08', 'Rent', 'No reference', '100', 'Bank transfer', ''],
            ['2026-12-25', 'Rent', 'Future rent', '100', '', ''],
            ['31/31/2026', 'Rent', 'Bad date', '100', '', ''],
            ['2026-10-09', 'Rent', 'Zero', '0', '', ''],
        ];
        $id = $this->prepare('expenses', $this->csv($rows), ['financial_account_id' => (string) $acct]);
        $an = $this->analysis($id);
        $this->assertSame(['new' => 2, 'update' => 0, 'duplicate' => 0, 'unchanged' => 0, 'error' => 4], $an['counts']);
        $this->assertSame('2026-10-05', $an['rows'][0]['data']['date'], 'm/d/yyyy as in the workbook');
        $this->assertSame('2350.75', $an['rows'][0]['data']['amount']);
        $this->imports->commit($id, $this->owner, $this->perms('owner'));
        $this->assertSame('-7350.75', number_format((float) $this->db->fetchValue(
            "SELECT SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END) FROM funds_transactions WHERE financial_account_id = ?", [$acct]), 2, '.', ''), 'both expenses taken from the account');
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM expense_categories WHERE name = 'Utilities'"));

        $again = $this->prepare('expenses', $this->csv($rows, 'imptest4.csv'), ['financial_account_id' => (string) $acct]);
        $this->assertSame(2, $this->analysis($again)['counts']['duplicate'], 'same date, category, description and amount');
        $this->assertThrows(ValidationException::class, fn () => $this->prepare('expenses', $this->csv($rows, 'imptest5.csv'), ['financial_account_id' => '']), 'an account is required');
    }

    // ---------------------------------------------------------------- permissions and safety

    public function testEachRoleMayImportOnlyWhatItMayChange(): void
    {
        $this->assertSame(['products', 'suppliers'], array_keys(ImportService::allowedTypes($this->perms('warehouse'))));
        $this->assertSame([], array_keys(ImportService::allowedTypes($this->perms('finance'))), 'Finance has no import.run');
        $this->assertSame(['products', 'suppliers', 'distributors', 'opening_stock', 'expenses'], array_keys(ImportService::allowedTypes($this->perms('owner'))));
        $this->assertSame(['products', 'suppliers', 'distributors', 'opening_stock', 'expenses'], array_keys(ImportService::allowedTypes($this->perms('admin'))));
        foreach (['distributors', 'opening_stock', 'expenses'] as $type) {
            $this->assertThrows(DomainException::class, fn () => $this->imports->upload($type, $this->csv([['Name'], ['X']]), $this->owner, $this->perms('warehouse')), "warehouse: {$type}");
        }
        // Permission is checked again at confirmation.
        $id = $this->prepare('expenses', $this->csv([['Date', 'Category', 'Description', 'Amount'], ['2026-10-01', 'Rent', 'Rent October', '10']]),
            ['financial_account_id' => (string) (new FinanceService($this->db))->createAccount(['name' => 'Perm Till', 'account_type' => 'cash'], $this->owner)]);
        $this->assertThrows(DomainException::class, fn () => $this->imports->commit($id, $this->owner, $this->perms('warehouse')));
        $this->assertSame('previewed', $this->imports->find($id)['status']);
    }

    public function testConfirmationHappensOnceAndHistoryCannotBeChanged(): void
    {
        $id = $this->prepare('suppliers', $this->csv([['Supplier'], ['Once Only Supplies']]));
        $this->imports->commit($id, $this->owner, $this->perms('owner'));
        $this->assertThrows(DomainException::class, fn () => $this->imports->commit($id, $this->owner, $this->perms('owner')), 'double confirm');
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM suppliers WHERE name = 'Once Only Supplies'"));
        $this->assertThrows(DomainException::class, fn () => $this->imports->cancel($id, $this->owner, $this->perms('owner')), 'imported cannot be cancelled');
        $this->assertThrows(\PDOException::class, fn () => $this->db->execute("UPDATE import_rows SET result = 'error' WHERE import_batch_id = ?", [$id]));
        $this->assertThrows(\PDOException::class, fn () => $this->db->execute('DELETE FROM import_rows WHERE import_batch_id = ?', [$id]));
        $this->assertThrows(\PDOException::class, fn () => $this->db->execute('DELETE FROM import_batches WHERE id = ?', [$id]));
        $this->assertSame(['import.uploaded', 'import.mapped', 'import.completed'], array_column($this->db->fetchAll("SELECT action FROM audit_logs WHERE entity_type = 'import_batches' AND entity_id = ? ORDER BY id", [$id]), 'action'));

        $c = $this->prepare('suppliers', $this->csv([['Supplier'], ['Never Imported']], 'imptest6.csv'));
        $this->imports->cancel($c, $this->owner, $this->perms('owner'));
        $this->assertThrows(DomainException::class, fn () => $this->imports->commit($c, $this->owner, $this->perms('owner')), 'cancelled cannot be confirmed');
        $this->assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM suppliers WHERE name = 'Never Imported'"));
    }

    public function testDangerousOrBrokenFilesAreRefused(): void
    {
        $refused = function (array $file, string $why): void {
            $e = $this->assertThrows(ValidationException::class, fn () => $this->imports->upload('products', $file, $this->owner, $this->perms('owner')), $why);
            $this->assertTrue(isset($e->errors()['file']), "{$why}: reported on the file field");
        };
        $php = tempnam(sys_get_temp_dir(), 'p');
        file_put_contents($php, "<?php system('id'); ?>\nname\n");
        $this->tmp[] = $php;
        $refused($this->file($php, 'imptest.php.csv'), 'double extension .php.csv');
        $refused($this->file($php, 'imptest.csv'), 'PHP code inside a CSV');
        $refused($this->file($php, 'imptest.xlsx'), 'text renamed to .xlsx');
        $refused($this->file(self::WORKBOOK, 'imptest.exe'), 'not a spreadsheet extension');

        // An .xlsx with an XML entity declaration (XXE attempt) is refused by the reader.
        $zip = new \ZipArchive();
        $evil = tempnam(sys_get_temp_dir(), 'x') . '.xlsx';
        $zip->open($evil, \ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheets/></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>');
        $zip->close();
        $this->tmp[] = $evil;
        $refused($this->file($evil, 'imptest-evil.xlsx'), 'XXE workbook');
        $this->assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM import_batches WHERE file_name LIKE 'imptest%'"), 'nothing recorded');
    }

    public function testFormulaLikeTextIsStoredAsPlainText(): void
    {
        $id = $this->prepare('suppliers', $this->csv([['Supplier', 'Notes'], ['Formula Test Co', '=HYPERLINK("http://evil.test")']]));
        $this->imports->commit($id, $this->owner, $this->perms('owner'));
        $this->assertSame('=HYPERLINK("http://evil.test")', (string) $this->db->fetchValue("SELECT notes FROM suppliers WHERE name = 'Formula Test Co'"), 'kept as typed; exports neutralise it');
    }

    public function testImportPagesRenderWithoutInlineScriptOrStyle(): void
    {
        Auth::useService(new AuthService($this->db));
        try {
            $_SESSION = [];
            $svc = Auth::service();
            $svc->login($svc->attempt('imp_owner', 'Halaman-2026-ok', '10.0.0.3')['user'], '10.0.0.3');
            Auth::forget();
            $types = ImportService::allowedTypes(Auth::permissions());
            $id = $this->prepare('products', $this->file(self::WORKBOOK, 'NATURGANIC_CORPO_SALESofficial_5.xlsx'));
            $batch = $this->imports->find($id);
            $an = $this->analysis($id);
            $pages = [
                'index' => View::render('imports/index', ['title' => 'x', 'types' => $types, 'pager' => $this->imports->history(array_keys($types), []), 'query' => [], 'engine' => 'built-in reader']),
                'create' => View::render('imports/create', ['title' => 'x', 'types' => $types, 'selected' => 'products']),
                'map' => View::render('imports/map', ['title' => 'x', 'batch' => $batch, 'type' => ImportService::types()['products'], 'layout' => $this->imports->layout($batch), 'accounts' => []]),
                'preview' => View::render('imports/preview', ['title' => 'x', 'batch' => $batch, 'type' => ImportService::types()['products'], 'analysis' => $an, 'rows' => $an['rows'], 'shown' => count($an['rows']), 'show' => '', 'sameFile' => []]),
            ];
            $this->imports->commit($id, $this->owner, $this->perms('owner'));
            $done = $this->imports->find($id);
            $pages['show'] = View::render('imports/show', ['title' => 'x', 'batch' => $done, 'type' => ImportService::types()['products'], 'results' => $this->imports->results($id), 'result' => '']);
            $this->assertContains('REGISTER THE ITEM', $pages['map']);
            $this->assertContains('B — Name', $pages['map']);
            $this->assertContains('WAKOUCHA BLACK TEA', $pages['preview']);
            $this->assertContains('Duplicate, skip', $pages['preview']);
            $this->assertContains('Record the result in the import history', $pages['preview'], 'nothing to save: no confirm checkbox');
            $this->assertContains('Skipped', $pages['show']);
            $this->assertContains('Opening stock', $pages['index']);
            foreach ($pages as $name => $html) {
                $this->assertNotContains('<script>', $html, "{$name}: no inline script");
                $this->assertFalse((bool) preg_match('/\sstyle="|\son[a-z]+="/', $html), "{$name}: no inline style or handler");
            }
        } finally {
            Auth::useService(null);
            $_SESSION = [];
        }
    }
}
