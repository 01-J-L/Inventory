<?php

declare(strict_types=1);

/*
 * End-to-end funds and expenses flow over real HTTP: account, opening
 * balance, capital, transfer, expense with an uploaded receipt (served back
 * safely), reversal, supplier deposit, history with running balance, and
 * Warehouse locked out.
 *
 *   php tests/http/finance_flow.php http://localhost/naturganic-pos/public
 *
 * It WRITES data, so it runs only when the database in .env ends in "_qa".
 */

if (PHP_SAPI !== 'cli') {
    exit('Run from the command line.');
}

require dirname(__DIR__, 2) . '/app/bootstrap.php';
require __DIR__ . '/Browser.php';

use App\Core\App;
use App\Core\Config;
use App\Core\Database;
use App\Services\AccountService;
use App\Services\SupplierService;

App::boot();
restore_exception_handler();

$base = rtrim($argv[1] ?? (string) Config::get('app.url'), '/');
$dbName = (string) Config::get('database.database', '');
if (Config::get('app.env') === 'production' || !str_ends_with($dbName, '_qa')) {
    fwrite(STDERR, "Refused: this script writes data. Point DB_DATABASE at a throwaway copy whose name ends in _qa (now: {$dbName}).\n");
    exit(1);
}

$passed = 0;
$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$passed, &$failed): void {
    $ok ? $passed++ : $failed++;
    echo ($ok ? "  \u{2713} " : "  \u{2717} ") . $name . (!$ok && $detail !== '' ? "  [{$detail}]" : '') . "\n";
};
$location = static fn (array $r): string => $r['headers']['location'][0] ?? '';
$follow = static function (Browser $b, array $r) use ($base): array {
    $to = $r['headers']['location'][0] ?? '';
    if ($to !== '' && !str_starts_with($to, 'http')) {
        $to = 'http://' . (parse_url($base, PHP_URL_HOST) ?: 'localhost') . $to;
    }
    return $b->get($to);
};

$db = Database::instance();
$sfx = bin2hex(random_bytes(3));
$password = 'Qa-Fin-2026-' . $sfx;
$users = [];
foreach (['finance', 'owner', 'warehouse'] as $role) {
    $users[$role] = $db->insert('users', [
        'role_id' => (int) $db->fetchValue('SELECT id FROM roles WHERE code = ?', [$role]),
        'username' => "qaf2_{$role}_{$sfx}", 'email' => "qaf2_{$role}_{$sfx}@qa.invalid", 'full_name' => 'QA ' . ucfirst($role),
        'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'must_change_password' => 0,
    ]);
}
$ipSetting = $db->fetchValue("SELECT setting_value FROM system_settings WHERE setting_key = 'security.ip_max_failures'");
$db->execute("UPDATE system_settings SET setting_value = '1000' WHERE setting_key = 'security.ip_max_failures'");
$supplier = (new SupplierService($db))->create(['name' => "QA Fin Supplier {$sfx}"], $users['owner']);
$today = (new DateTimeImmutable('now', new DateTimeZone((string) Config::get('app.timezone', 'Asia/Manila'))))->format('Y-m-d');
$balance = static fn (int $id): string => number_format((float) $db->fetchValue("SELECT COALESCE(SUM(IF(direction = 'in', amount, -amount)), 0) FROM funds_transactions WHERE financial_account_id = ?", [$id]), 2, '.', '');
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');

echo "Funds and expenses flow against {$base} (database {$dbName})\n";
try {
    $fin = new Browser($base);
    $fin->login("qaf2_finance_{$sfx}", $password);
    $wh = new Browser($base);
    $wh->login("qaf2_warehouse_{$sfx}", $password);
    $own = new Browser($base);
    $own->login("qaf2_owner_{$sfx}", $password, '/', 'owner');

    echo "\nAccounts\n";
    $page = $fin->get('/funds/accounts');
    $fin->post('/funds/accounts', ['_token' => Browser::token($page), 'name' => "QA Till {$sfx}", 'account_type' => 'cash', 'account_last4' => '']);
    $fin->post('/funds/accounts', ['_token' => Browser::token($page), 'name' => "QA Bank {$sfx}", 'account_type' => 'bank', 'account_last4' => '4321']);
    $till = (int) $db->fetchValue('SELECT id FROM financial_accounts WHERE name = ?', ["QA Till {$sfx}"]);
    $bank = (int) $db->fetchValue('SELECT id FROM financial_accounts WHERE name = ?', ["QA Bank {$sfx}"]);
    $check('finance adds two accounts', $till > 0 && $bank > 0);
    $page = $fin->get('/funds/accounts');
    $fin->post("/funds/accounts/{$till}/opening", ['_token' => Browser::token($page), 'amount' => '20000', 'txn_date' => date('Y-m-01')]);
    $check('opening balance ₱20,000.00 recorded', $balance($till) === '20000.00', $balance($till));

    echo "\nIncome, transfer, expense\n";
    $page = $fin->get('/funds/entry');
    $fin->post('/funds/entry', ['_token' => Browser::token($page), 'kind' => 'capital', 'financial_account_id' => (string) $till, 'amount' => '5000', 'txn_date' => $today, 'description' => 'QA owner capital']);
    $page = $fin->get('/funds/transfer');
    $fin->post('/funds/transfer', ['_token' => Browser::token($page), 'from_account_id' => (string) $till, 'to_account_id' => (string) $bank, 'amount' => '10000', 'txn_date' => $today, 'description' => 'QA bank deposit']);
    $check('capital +₱5,000 and transfer ₱10,000: till ₱15,000.00, bank ₱10,000.00', $balance($till) === '15000.00' && $balance($bank) === '10000.00', $balance($till) . '/' . $balance($bank));

    $page = $fin->get('/expenses/categories');
    $fin->post('/expenses/categories', ['_token' => Browser::token($page), 'name' => "QA Utilities {$sfx}"]);
    $cat = (int) $db->fetchValue('SELECT id FROM expense_categories WHERE name = ?', ["QA Utilities {$sfx}"]);
    $tmp = tempnam(sys_get_temp_dir(), 'qa');
    file_put_contents($tmp, $png);
    $page = $fin->get('/expenses/create');
    $r = $fin->postFiles('/expenses', ['_token' => Browser::token($page), 'expense_category_id' => (string) $cat, 'expense_date' => $today, 'description' => 'QA electric bill',
        'amount' => '2350.75', 'payment_method' => 'bank_transfer', 'financial_account_id' => (string) $bank, 'reference_no' => 'BDO-77'], ['attachment' => [$tmp, 'Meralco bill.png', 'image/png']]);
    @unlink($tmp);
    $expId = preg_match('#/expenses/(\d+)$#', $location($r), $m) ? (int) $m[1] : 0;
    $check('expense with a receipt photo saved', $expId > 0, $r['status'] . ' ' . $location($r));
    $check('bank balance ₱7,649.25 (10,000 − 2,350.75)', $balance($bank) === '7649.25', $balance($bank));
    $doc = $fin->get("/expenses/{$expId}/document");
    $check('receipt served back byte-for-byte as image/png with nosniff and a sandbox policy',
        $doc['status'] === 200 && $doc['body'] === $png && str_starts_with($doc['headers']['content-type'][0] ?? '', 'image/png')
        && ($doc['headers']['x-content-type-options'][0] ?? '') === 'nosniff' && str_contains($doc['headers']['content-security-policy'][0] ?? '', 'sandbox'));
    $stored = (string) $db->fetchValue('SELECT attachment_path FROM expenses WHERE id = ?', [$expId]);
    $check('stored under a random name outside public/', (bool) preg_match('#^expenses/\d{4}/\d{2}/[0-9a-f]{32}\.png$#', $stored), $stored);
    $check('warehouse cannot open the receipt (403)', $wh->get("/expenses/{$expId}/document")['status'] === 403);
    $direct = $fin->request('GET', preg_replace('#/public$#', '', $base) . '/storage/private_uploads/' . $stored);
    $check('...and nobody can fetch the file by its path', in_array($direct['status'], [403, 404], true), (string) $direct['status']);

    echo "\nReversals\n";
    $page = $fin->get("/expenses/{$expId}");
    $fin->post("/expenses/{$expId}/reverse", ['_token' => Browser::token($page), 'reversal_reason' => 'QA: paid by the landlord']);
    $check('expense reversed: bank back to ₱10,000.00', $balance($bank) === '10000.00', $balance($bank));
    $outId = (int) $db->fetchValue("SELECT id FROM funds_transactions WHERE financial_account_id = ? AND txn_type = 'transfer' AND direction = 'out'", [$till]);
    $page = $fin->get("/funds/transactions?account={$till}");
    $fin->post("/funds/transactions/{$outId}/reverse", ['_token' => Browser::token($page), 'reversal_reason' => 'QA: wrong account']);
    $check('transfer reversed (both sides): till ₱25,000.00, bank ₱0.00', $balance($till) === '25000.00' && $balance($bank) === '0.00', $balance($till) . '/' . $balance($bank));

    echo "\nSupplier deposit\n";
    $page = $fin->get('/funds/supplier-deposits');
    $fin->post('/funds/supplier-deposits', ['_token' => Browser::token($page), 'supplier_id' => (string) $supplier, 'amount' => '3000', 'payment_date' => $today,
        'financial_account_id' => (string) $till, 'payment_method' => 'cash', 'reference_no' => '', 'remarks' => 'QA advance']);
    $check('deposit of ₱3,000 leaves the till at ₱22,000.00', $balance($till) === '22000.00', $balance($till));
    $check('the supplier page shows the deposit', str_contains($fin->get("/suppliers/{$supplier}")['body'], 'Deposits on account'));

    echo "\nHistory and monitoring\n";
    $hist = $fin->get("/funds/transactions?account={$till}")['body'];
    $check('history shows the running balance and the reversed entry', str_contains($hist, '₱22,000.00') && str_contains($hist, 'Reversed'));
    $over = $own->get('/funds')['body'];
    $check('owner sees total funds and the 30-day chart', str_contains($over, 'Total funds') && str_contains($over, 'funds-chart-data'));
    $sum = $fin->get('/expenses/summary')['body'];
    $check('expense summary excludes the reversed expense', !str_contains($sum, '₱2,350.75'));
    $check('every change is in the audit log', (int) $db->fetchValue("SELECT COUNT(*) FROM audit_logs WHERE user_id = ? AND action IN
        ('account.created','funds.opening_balance','funds.entry','funds.transfer','expense_category.created','expense.posted','expense.reversed','funds.reversed','supplier_deposit.posted')", [$users['finance']]) === 10);   // 2 accounts + opening, capital, transfer, category, expense, its reversal, transfer reversal, deposit
    $check('warehouse is refused the funds pages (403)', $wh->get('/funds')['status'] === 403 && $wh->get('/expenses')['status'] === 403);
} finally {
    $db->execute("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'security.ip_max_failures'", [$ipSetting ?? '20']);
    foreach ($users as $id) {
        try {
            (new AccountService($db))->deactivate($id);
        } catch (Throwable) {
        }
    }
}
echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
