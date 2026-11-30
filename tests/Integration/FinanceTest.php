<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Auth;
use App\Core\Database;
use App\Exceptions\ValidationException;
use App\Services\AuditService;
use App\Services\AuthService;
use App\Services\ExpenseService;
use App\Services\FinanceService;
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
 * Phase 10 completion test: financial calculations, account balances and
 * transaction history (permissions: RouteGuardTest and the HTTP check).
 */
final class FinanceTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private Database $db;
    private FinanceService $finance;
    private ExpenseService $expenses;
    private int $actor;
    private int $cash;
    private int $bank;
    private string $clock = '2026-11-28 02:00:00 UTC';   // Nov 28, 10:00 Manila
    /** @var list<string> */
    private array $files = [];

    public function setUp(): void
    {
        $this->db = TestDatabase::get();
        $this->db->pdo()->beginTransaction();
        SettingsService::useDatabase($this->db);
        SettingsService::clearCache();
        PermissionService::useDatabase($this->db);
        AuditService::useDatabase($this->db);
        $clock = fn () => new DateTimeImmutable($this->clock);
        $this->finance = new FinanceService($this->db, $clock);
        $this->expenses = new ExpenseService($this->db, $clock);
        $this->actor = $this->db->insert('users', [
            'role_id' => (int) $this->db->fetchValue("SELECT id FROM roles WHERE code = 'finance'"),
            'username' => 'fin_t', 'email' => 'fin_t@example.test', 'full_name' => 'Fin Tester',
            'password_hash' => password_hash('x-Long-Pass-2026', PASSWORD_BCRYPT, ['cost' => 4]),
        ]);
        $this->cash = $this->finance->createAccount(['name' => 'Till ' . bin2hex(random_bytes(2)), 'account_type' => 'cash'], $this->actor);
        $this->bank = $this->finance->createAccount(['name' => 'BDO ' . bin2hex(random_bytes(2)), 'account_type' => 'bank', 'account_last4' => '1234'], $this->actor);
        Auth::useService(new AuthService($this->db));
        $_SESSION = [];
    }

    public function tearDown(): void
    {
        foreach ($this->files as $f) {
            @unlink($f);
        }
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

    private function entry(string $kind, int $account, string $amount, string $date = '2026-11-28', string $desc = 'Test entry'): int
    {
        return $this->finance->recordEntry(['kind' => $kind, 'financial_account_id' => (string) $account, 'amount' => $amount, 'txn_date' => $date, 'description' => $desc], $this->actor);
    }

    private function category(string $name = 'Utilities'): int
    {
        return $this->expenses->createCategory($name . ' ' . bin2hex(random_bytes(2)), $this->actor);
    }

    /** A fake $_FILES entry with real content. */
    private function upload(string $name, string $content): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp, $content);
        return ['name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($content)];
    }

    // ---------------------------------------------------------------- accounts

    public function testAccountsAndBalances(): void
    {
        $e = $this->errors(fn () => $this->finance->createAccount(['name' => 'X', 'account_type' => 'vault', 'account_last4' => '12345678'], $this->actor));
        $this->assertTrue(isset($e['name'], $e['account_type'], $e['account_last4']), 'name, type and last-4 checked (no full account numbers)');

        $this->entry('capital', $this->cash, '10000.00');
        $this->entry('withdrawal', $this->cash, '1500.50');
        $this->entry('income', $this->cash, '200.00');
        $this->entry('adjustment_out', $this->cash, '0.50', '2026-11-28', 'Cash count short');
        $this->assertSame('8699.00', $this->finance->balance($this->cash), '10,000 − 1,500.50 + 200 − 0.50');
        $acct = array_values(array_filter($this->finance->accounts(), fn ($a) => (int) $a['id'] === $this->cash))[0];
        $this->assertSame(['8699.00', 10200.0, 1501.0], [$acct['balance'], (float) $acct['month_in'], (float) $acct['month_out']]);

        $ex = $this->assertThrows(DomainException::class, fn () => $this->finance->setAccountActive($this->cash, false, $this->actor));
        $this->assertContains('Transfer it', $ex->getMessage(), 'cannot close an account holding money');
        $this->finance->setAccountActive($this->bank, false, $this->actor);
        $e = $this->errors(fn () => $this->entry('capital', $this->bank, '5'));
        $this->assertTrue(isset($e['financial_account_id']), 'inactive account refused');
        $this->assertThrows(\Throwable::class, fn () => $this->db->execute('DELETE FROM financial_accounts WHERE id = ?', [$this->bank]), 'never deleted');
    }

    public function testOpeningBalanceOnceAndDated(): void
    {
        $this->entry('capital', $this->cash, '500', '2026-11-10');
        $e = $this->errors(fn () => $this->finance->recordOpeningBalance($this->cash, ['amount' => '377278.58', 'txn_date' => '2026-11-15'], $this->actor));
        $this->assertContains('on or before', $e['txn_date'], 'must come before the first transaction');
        $e = $this->errors(fn () => $this->finance->recordOpeningBalance($this->cash, ['amount' => '1', 'txn_date' => '2026-11-29'], $this->actor));
        $this->assertContains('future', $e['txn_date']);
        $id = $this->finance->recordOpeningBalance($this->cash, ['amount' => '377,278.58', 'txn_date' => '2026-11-01'], $this->actor);
        $this->assertSame('377778.58', $this->finance->balance($this->cash));
        $this->assertThrows(DomainException::class, fn () => $this->finance->recordOpeningBalance($this->cash, ['amount' => '1', 'txn_date' => '2026-11-01'], $this->actor), 'only once');
        $this->finance->reverse($id, 'Wrong figure typed', $this->actor);
        $this->finance->recordOpeningBalance($this->cash, ['amount' => '377000', 'txn_date' => '2026-11-01'], $this->actor);
        $this->assertSame('377500.00', $this->finance->balance($this->cash), 'reversed and re-entered');
    }

    public function testEntryValidation(): void
    {
        $e = $this->errors(fn () => $this->finance->recordEntry(['kind' => 'gift', 'financial_account_id' => '0', 'amount' => '-5', 'txn_date' => '2026-02-30', 'description' => 'x'], $this->actor));
        $this->assertSame(['kind', 'financial_account_id', 'amount', 'txn_date', 'description'], array_keys($e));
        $e = $this->errors(fn () => $this->entry('capital', $this->cash, '1.005'));
        $this->assertTrue(isset($e['amount']), 'at most 2 decimals');
    }

    // ---------------------------------------------------------------- transfers and reversals

    public function testTransfersAndReversals(): void
    {
        $this->entry('capital', $this->cash, '5000');
        [$out, $in] = $this->finance->transfer(['from_account_id' => (string) $this->cash, 'to_account_id' => (string) $this->bank, 'amount' => '3000', 'txn_date' => '2026-11-28', 'description' => 'Bank deposit'], $this->actor);
        $this->assertSame(['2000.00', '3000.00'], [$this->finance->balance($this->cash), $this->finance->balance($this->bank)]);
        $e = $this->errors(fn () => $this->finance->transfer(['from_account_id' => (string) $this->cash, 'to_account_id' => (string) $this->cash, 'amount' => '1', 'txn_date' => '2026-11-28'], $this->actor));
        $this->assertTrue(isset($e['to_account_id']), 'not to the same account');

        $this->finance->reverse($in, 'Deposit slip voided', $this->actor);   // reversing either leg reverses both
        $this->assertSame(['5000.00', '0.00'], [$this->finance->balance($this->cash), $this->finance->balance($this->bank)]);
        $this->assertThrows(DomainException::class, fn () => $this->finance->reverse($out, 'Again', $this->actor), 'only once');
        $rev = (int) $this->db->fetchValue('SELECT id FROM funds_transactions WHERE reverses_id = ?', [$out]);
        $this->assertThrows(DomainException::class, fn () => $this->finance->reverse($rev, 'Undo the undo', $this->actor), 'a reversal is not reversed');
        $this->assertThrows(\Throwable::class, fn () => $this->db->execute('UPDATE funds_transactions SET amount = 1 WHERE id = ?', [$out]), 'ledger rows cannot be edited');
        $this->assertThrows(\Throwable::class, fn () => $this->db->execute('DELETE FROM funds_transactions WHERE id = ?', [$out]), '...or deleted');
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'funds.reversed' AND entity_id = ?", [$in]));
    }

    public function testDocumentEntriesAreReversedFromTheirDocument(): void
    {
        $p = (new ProductService($this->db))->create(['name' => 'Fin P ' . bin2hex(random_bytes(2)), 'unit' => 'pc', 'cost_price' => '5', 'selling_price' => '10', 'reorder_level' => '1', 'status' => 'active'], $this->actor);
        (new InventoryService($this->db))->adjust(['product_id' => (string) $p, 'type' => 'opening', 'qty' => '5', 'unit_cost' => '5', 'reason' => 'Opening'], $this->actor);
        (new SaleService($this->db, fn () => new DateTimeImmutable($this->clock)))->checkout(['idempotency_key' => SaleService::newFormKey(), 'customer_type' => 'walk_in',
            'payment_method' => 'cash', 'financial_account_id' => (string) $this->cash, 'items' => [['product_id' => (string) $p, 'qty' => '2', 'expected_price' => '10.00']]], $this->actor);
        $t = (int) $this->db->fetchValue("SELECT id FROM funds_transactions WHERE financial_account_id = ? AND txn_type = 'sale_payment'", [$this->cash]);
        $ex = $this->assertThrows(DomainException::class, fn () => $this->finance->reverse($t, 'Should not work', $this->actor));
        $this->assertContains('sale payment', $ex->getMessage());
    }

    // ---------------------------------------------------------------- history

    public function testHistoryRunsEachAccountsBalance(): void
    {
        $this->entry('capital', $this->cash, '1000', '2026-11-01');
        $this->entry('withdrawal', $this->cash, '300', '2026-11-05');
        $this->entry('capital', $this->bank, '9999', '2026-11-06');
        $this->entry('income', $this->cash, '50', '2026-11-20', 'Interest received');

        $l = $this->finance->ledger(['account' => (string) $this->cash]);
        $this->assertTrue($l['by_account']);
        $this->assertSame(['750.00', '700.00', '1000.00'], array_map(static fn ($r) => number_format((float) $r['running_balance'], 2, '.', ''), $l['data']), 'newest first, running balance per account');
        $this->assertSame(['1050.00', '300.00', '750.00'], [number_format((float) $l['totals']['total_in'], 2, '.', ''), number_format((float) $l['totals']['total_out'], 2, '.', ''), $l['totals']['net']]);

        $range = $this->finance->ledger(['account' => (string) $this->cash, 'from' => '2026-11-05']);
        $this->assertSame(['750.00', '700.00'], array_map(static fn ($r) => number_format((float) $r['running_balance'], 2, '.', ''), $range['data']), 'balance still includes earlier rows');
        $this->assertSame(1, $this->finance->ledger(['q' => 'Interest'])['total']);
        $this->assertSame(1, $this->finance->ledger(['account' => (string) $this->cash, 'direction' => 'out'])['total']);
    }

    public function testCashMonitoring(): void
    {
        $this->entry('capital', $this->cash, '1000', '2026-10-01');   // before the 30-day window
        $this->entry('capital', $this->cash, '500', '2026-11-27');
        $this->entry('withdrawal', $this->cash, '200', '2026-11-28');
        $m = $this->finance->monitor(30);
        $this->assertSame(30, count($m['daily']));
        $first = $m['daily'][0];
        $this->assertSame(['2026-10-30', '1000.00'], [$first['date'], $first['balance']], 'window opens with the balance carried in');
        $this->assertSame('1500.00', $m['daily'][28]['balance']);
        $this->assertSame('1300.00', $m['daily'][29]['balance']);
        $this->assertSame(['500.00', '200.00'], [$m['month_in'], $m['month_out']], 'this month only');
    }

    // ---------------------------------------------------------------- expenses

    public function testExpenseWithDocumentPostsToFunds(): void
    {
        $this->entry('capital', $this->cash, '5000');
        $cat = $this->category();
        $id = $this->expenses->create(['expense_category_id' => (string) $cat, 'financial_account_id' => (string) $this->cash, 'expense_date' => '2026-11-27',
            'description' => 'Electric bill, October', 'amount' => '2,350.75', 'payment_method' => 'gcash', 'reference_no' => 'GC-8899'],
            $this->upload('Meralco Bill.png', base64_decode(self::PNG)), $this->actor);
        $e = $this->expenses->find($id);
        $this->assertSame(['2350.75', 'posted', 'Fin Tester', 'Meralco Bill.png', 'image/png'], [$e['amount'], $e['status'], $e['created_by_name'], $e['attachment_name'], $e['attachment_mime']]);
        $this->assertTrue((bool) preg_match('#^expenses/\d{4}/\d{2}/[0-9a-f]{32}\.png$#', $e['attachment_path']), 'random file name, outside public/');
        $path = $this->expenses->documentPath($e);
        $this->assertTrue($path !== null && is_file($path));
        $this->files[] = (string) $path;
        $this->assertSame('2649.25', $this->finance->balance($this->cash), '5,000 − 2,350.75');
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE action = 'expense.posted' AND entity_id = ?", [$id]));

        $this->expenses->reverse($id, 'Paid by the landlord instead', $this->actor);
        $this->assertSame('5000.00', $this->finance->balance($this->cash), 'money back');
        $this->assertSame('reversed', $this->expenses->find($id)['status']);
        $this->assertThrows(DomainException::class, fn () => $this->expenses->reverse($id, 'Twice now', $this->actor));
        $this->assertThrows(\Throwable::class, fn () => $this->db->execute('UPDATE expenses SET amount = 1 WHERE id = ?', [$id]), 'amount frozen');
        $this->assertThrows(\Throwable::class, fn () => $this->db->execute('DELETE FROM expenses WHERE id = ?', [$id]), 'never deleted');
    }

    public function testExpenseValidationAndDangerousFiles(): void
    {
        $cat = $this->category();
        $base = ['expense_category_id' => (string) $cat, 'financial_account_id' => (string) $this->cash, 'expense_date' => '2026-11-28',
            'description' => 'Office supplies', 'amount' => '120', 'payment_method' => 'cash', 'reference_no' => ''];
        $before = (int) $this->db->fetchValue('SELECT COUNT(*) FROM expenses');

        $e = $this->errors(fn () => $this->expenses->create(['expense_date' => '2026-11-29', 'amount' => '0', 'description' => 'x', 'payment_method' => 'bank_transfer'] + $base, null, $this->actor));
        $this->assertTrue(isset($e['expense_date'], $e['amount'], $e['description'], $e['reference_no']), 'future date, zero amount, short description, missing bank reference');

        $e = $this->errors(fn () => $this->expenses->create($base, $this->upload('receipt.jpg', '<?php system($_GET["c"]); ?>'), $this->actor));
        $this->assertTrue(isset($e['attachment']), 'PHP disguised as a JPEG refused');
        $e = $this->errors(fn () => $this->expenses->create($base, $this->upload('receipt.php.png', base64_decode(self::PNG)), $this->actor));
        $this->assertContains('not allowed', $e['attachment'], 'double extension refused');
        $e = $this->errors(fn () => $this->expenses->create($base, $this->upload('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'), $this->actor));
        $this->assertTrue(isset($e['attachment']), 'SVG refused');

        $this->expenses->setCategoryActive($cat, false, $this->actor);
        $e = $this->errors(fn () => $this->expenses->create($base, null, $this->actor));
        $this->assertTrue(isset($e['expense_category_id']), 'inactive category');
        $this->assertSame($before, (int) $this->db->fetchValue('SELECT COUNT(*) FROM expenses'), 'nothing saved');
    }

    public function testExpenseSummaries(): void
    {
        $util = $this->category('Utilities');
        $rent = $this->category('Rent');
        $add = function (int $cat, string $amount, string $date) {
            return $this->expenses->create(['expense_category_id' => (string) $cat, 'financial_account_id' => (string) $this->cash, 'expense_date' => $date,
                'description' => 'Expense ' . $date, 'amount' => $amount, 'payment_method' => 'cash'], null, $this->actor);
        };
        $add($rent, '15000', '2026-11-01');
        $add($util, '3000', '2026-11-10');
        $add($util, '2000', '2026-10-10');
        $x = $add($util, '999', '2026-11-11');
        $this->expenses->reverse($x, 'Duplicate entry', $this->actor);

        $s = $this->expenses->summary('2026-11-01', '2026-11-30');
        $this->assertSame('18000.00', $s['total'], 'reversed excluded');
        $this->assertSame([83.3, 16.7], array_column($s['by_category'], 'share'));
        $months = array_column($s['by_month'], 'total', 'month');
        $this->assertSame(['2026-10' => '2000.00', '2026-11' => '18000.00'], array_intersect_key($months, ['2026-10' => 1, '2026-11' => 1]));
        $this->assertSame(6, count($s['by_month']));

        $list = $this->expenses->search(['category' => (string) $util]);
        $this->assertSame([3, '5000.00'], [$list['total'], number_format((float) $list['totals']['total'], 2, '.', '')]);
    }

    // ---------------------------------------------------------------- supplier deposits

    public function testSupplierDepositsReduceWhatIsOwed(): void
    {
        $sup = (new SupplierService($this->db))->create(['name' => 'Lance Supply ' . bin2hex(random_bytes(2))], $this->actor);
        $p = (new ProductService($this->db))->create(['name' => 'Dep P ' . bin2hex(random_bytes(2)), 'reorder_level' => '1', 'status' => 'draft'], $this->actor);
        (new PurchaseService($this->db, fn () => new DateTimeImmutable($this->clock)))->create(['supplier_id' => (string) $sup, 'purchase_date' => '2026-11-27',
            'idempotency_key' => PurchaseService::newFormKey(), 'items' => [['product_id' => (string) $p, 'qty' => '10', 'unit_cost' => '300']]], $this->actor);
        $this->entry('capital', $this->bank, '10000');
        $dep = $this->finance->supplierDeposit(['supplier_id' => (string) $sup, 'financial_account_id' => (string) $this->bank, 'payment_date' => '2026-11-28',
            'amount' => '1000', 'payment_method' => 'bank_transfer', 'reference_no' => 'BDO-55'], $this->actor);
        $summary = (new PurchaseService($this->db))->supplierSummary($sup);
        $this->assertSame(['3000.00', '1000.00', '2000.00'], [$summary['amount'], $summary['deposits'], $summary['balance']]);
        $this->assertSame('9000.00', $this->finance->balance($this->bank));
        $e = $this->errors(fn () => $this->finance->supplierDeposit(['supplier_id' => (string) $sup, 'financial_account_id' => (string) $this->bank, 'payment_date' => '2026-11-28',
            'amount' => '5', 'payment_method' => 'cheque'], $this->actor));
        $this->assertTrue(isset($e['reference_no']));
        $this->finance->reverseSupplierDeposit($dep, 'Wrong supplier', $this->actor);
        $this->assertSame('3000.00', (new PurchaseService($this->db))->supplierSummary($sup)['balance']);
        $this->assertSame('10000.00', $this->finance->balance($this->bank));
    }

    // ---------------------------------------------------------------- the whole business adds up

    public function testEveryMovementLandsInTheRightAccount(): void
    {
        $this->finance->recordOpeningBalance($this->cash, ['amount' => '10000', 'txn_date' => '2026-11-01'], $this->actor);
        $p = (new ProductService($this->db))->create(['name' => 'Rec P ' . bin2hex(random_bytes(2)), 'unit' => 'pc', 'cost_price' => '50', 'selling_price' => '80', 'reorder_level' => '1', 'status' => 'active'], $this->actor);
        $sup = (new SupplierService($this->db))->create(['name' => 'Rec Sup ' . bin2hex(random_bytes(2))], $this->actor);
        $purchases = new PurchaseService($this->db, fn () => new DateTimeImmutable($this->clock));
        $po = $purchases->create(['supplier_id' => (string) $sup, 'purchase_date' => '2026-11-28', 'idempotency_key' => PurchaseService::newFormKey(),
            'items' => [['product_id' => (string) $p, 'qty' => '20', 'unit_cost' => '50']]], $this->actor);
        $purchases->recordPayment($po['id'], ['amount' => '1000', 'financial_account_id' => (string) $this->cash, 'payment_method' => 'cash', 'payment_date' => '2026-11-28'], $this->actor);
        (new SaleService($this->db, fn () => new DateTimeImmutable($this->clock)))->checkout(['idempotency_key' => SaleService::newFormKey(), 'customer_type' => 'walk_in',
            'payment_method' => 'cash', 'financial_account_id' => (string) $this->cash, 'items' => [['product_id' => (string) $p, 'qty' => '5', 'expected_price' => '80.00']]], $this->actor);
        $this->expenses->create(['expense_category_id' => (string) $this->category(), 'financial_account_id' => (string) $this->cash, 'expense_date' => '2026-11-28',
            'description' => 'Delivery fee', 'amount' => '150', 'payment_method' => 'cash'], null, $this->actor);
        $this->finance->transfer(['from_account_id' => (string) $this->cash, 'to_account_id' => (string) $this->bank, 'amount' => '5000', 'txn_date' => '2026-11-28'], $this->actor);

        // 10,000 − 1,000 (supplier) + 400 (sale) − 150 (expense) − 5,000 (to bank) = 4,250
        $this->assertSame('4250.00', $this->finance->balance($this->cash));
        $this->assertSame('5000.00', $this->finance->balance($this->bank));
        $types = array_column($this->finance->ledger(['account' => (string) $this->cash])['data'], 'txn_type');
        $this->assertSame(['transfer', 'expense', 'sale_payment', 'supplier_payment', 'opening_balance'], $types, 'full history, newest first');
    }
}
