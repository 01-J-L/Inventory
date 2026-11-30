<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit('Run this script from the command line.' . PHP_EOL);
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\App;
use App\Core\Config;
use App\Core\Database;
use App\Services\AuditService;
use App\Services\DistributorService;
use App\Services\FinanceService;
use App\Services\ProductService;
use App\Services\SaleService;
use App\Services\SupplierService;
use App\Support\Money;
use App\Support\Spreadsheet\XlsxReader;

App::boot();
restore_exception_handler();

$say = static function (string $message): void {
    echo $message . PHP_EOL;
};

$workbook = dirname(__DIR__) . '/Copy of Copy of Copy of NATURGANIC CORPO SALES(official) (5).xlsx';
if (!is_file($workbook)) {
    throw new RuntimeException('Workbook not found: ' . $workbook);
}

$timezoneName = (string) Config::get('app.timezone', 'Asia/Manila');
$tz = new DateTimeZone($timezoneName);
$reader = new XlsxReader($workbook);
$db = Database::instance();

$admin = $db->fetch(
    "SELECT u.id, u.username FROM users u JOIN roles r ON r.id = u.role_id
      WHERE r.code = 'admin' AND u.is_active = 1 ORDER BY u.id LIMIT 1"
);
if ($admin === null) {
    throw new RuntimeException('No active admin user was found.');
}
$adminId = (int) $admin['id'];
AuditService::actingAs($adminId);

$cell = static function (array $rows, int $row, int $col): string {
    $value = $rows[$row][$col] ?? null;
    if ($value === null || is_bool($value)) {
        return '';
    }
    return trim((string) $value);
};

$date = static function (string $raw) use ($tz): ?string {
    $raw = trim($raw);
    if ($raw === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
        return null;
    }
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz);
    return $dt !== false && $dt->format('Y-m-d') === $raw ? $raw : null;
};

$amount = static function (string $raw): ?string {
    $raw = trim($raw);
    if ($raw === '' || !Money::isValid($raw)) {
        return null;
    }
    return Money::fromCents(Money::toCents($raw));
};

$supplierNamesForRemark = static function (string $remarks): array {
    $text = strtolower($remarks);
    $names = [];
    if (str_contains($text, 'lance')) {
        $names[] = 'Lance';
    }
    if (str_contains($text, 'vcomb')) {
        $names[] = 'Vcomb';
    }
    if (str_contains($text, 'wuji')) {
        $names[] = 'Wuji';
    }
    if (str_contains($text, 'tickflea')) {
        $names[] = 'TickFlea Remover';
    }
    if (str_contains($text, '1l pet bottle')) {
        $names[] = '1L PET Bottles';
    }
    return $names;
};

$master = $reader->rows('REGISTER THE ITEM');
$products = [];
for ($row = 9; $row <= 21; $row++) {
    $name = $cell($master, $row, 1);
    if ($name !== '' && !in_array($name, $products, true)) {
        $products[] = $name;
    }
}

$distributorNames = [];
for ($row = 9; $row <= 12; $row++) {
    $name = $cell($master, $row, 0);
    if ($name !== '' && !in_array($name, $distributorNames, true)) {
        $distributorNames[] = $name;
    }
}

$funds = $reader->rows('COMPANY FUNDS');
$payments = [];
for ($row = 6; $row <= 20; $row++) {
    $rawDate = $cell($funds, $row, 0);
    $name = $cell($funds, $row, 1);
    $rawAmount = $cell($funds, $row, 2);
    if ($rawDate === '' && $name === '' && $rawAmount === '') {
        continue;
    }
    if ($name === '') {
        continue;
    }
    $paidOn = $date($rawDate);
    $paidAmount = $amount($rawAmount);
    if ($paidOn === null || $paidAmount === null) {
        continue;
    }
    $payments[] = ['date' => $paidOn, 'name' => strtoupper($name), 'amount' => $paidAmount];
}

$datedDeposits = [];
$undatedDeposits = [];
$supplierNames = [];
for ($row = 22; $row <= 40; $row++) {
    foreach ([[4, 5, 6], [7, 8, 9]] as [$dateCol, $amountCol, $remarkCol]) {
        $rawDate = $cell($funds, $row, $dateCol);
        $rawAmount = $cell($funds, $row, $amountCol);
        $remarks = $cell($funds, $row, $remarkCol);
        if ($rawDate === '' && $rawAmount === '' && $remarks === '') {
            continue;
        }
        if ($rawAmount === '' || $remarks === '') {
            continue;
        }
        $depositAmount = $amount($rawAmount);
        if ($depositAmount === null) {
            continue;
        }
        $names = $supplierNamesForRemark($remarks);
        if ($names === []) {
            throw new RuntimeException('No supplier could be inferred from remark: ' . $remarks);
        }
        foreach ($names as $supplierName) {
            $supplierNames[$supplierName] = $supplierName;
        }
        $record = [
            'date' => $date($rawDate),
            'amount' => $depositAmount,
            'remarks' => $remarks,
            'supplier' => $names[0],
            'suppliers' => $names,
        ];
        if ($record['date'] === null) {
            $undatedDeposits[] = $record;
        } else {
            $datedDeposits[] = $record;
        }
    }
}

$chart = [];
$chartRows = $reader->rows('Chart1 Daily Sales');
foreach ($chartRows as $rowNo => $cells) {
    if ($rowNo < 4) {
        continue;
    }
    $soldOn = $date($cell($chartRows, $rowNo, 0));
    $salesAmount = $amount($cell($chartRows, $rowNo, 1));
    if ($soldOn === null || $salesAmount === null || $salesAmount === '0.00') {
        continue;
    }
    $chart[] = ['date' => $soldOn, 'amount' => $salesAmount];
}

if (count($products) !== 13 || count($distributorNames) !== 4) {
    throw new RuntimeException('Workbook master-data rows do not match the expected 13 products and 4 distributors.');
}
if (count($payments) !== 2) {
    throw new RuntimeException('Workbook distributor payment rows do not match the expected 2 payments.');
}
$expectedPayments = ['MJ' => '27715.00', 'LHEN' => '14200.00'];
$actualPayments = [];
foreach ($payments as $payment) {
    if ($payment['date'] !== '2026-03-05') {
        throw new RuntimeException('Unexpected distributor payment date: ' . $payment['date']);
    }
    $actualPayments[$payment['name']] = $payment['amount'];
}
ksort($expectedPayments);
ksort($actualPayments);
if ($actualPayments !== $expectedPayments) {
    throw new RuntimeException('Workbook distributor payment amounts do not match the expected values.');
}
if (count($datedDeposits) !== 4 || count($undatedDeposits) !== 3 || count($supplierNames) !== 5) {
    throw new RuntimeException('Workbook supplier deposit rows do not match the expected concrete data.');
}
$datedTotal = 0;
foreach ($datedDeposits as $deposit) {
    $datedTotal += Money::toCents($deposit['amount']);
}
$undatedTotal = 0;
foreach ($undatedDeposits as $deposit) {
    $undatedTotal += Money::toCents($deposit['amount']);
}
if ($datedTotal !== 63200000 || $undatedTotal !== 23046000) {
    throw new RuntimeException('Workbook supplier deposit totals do not match the expected values.');
}
if (count($chart) !== 5 || array_column($chart, 'amount') !== ['3400.00', '1200.00', '10000.00', '4000.00', '2000.00']) {
    throw new RuntimeException('Workbook chart values do not match the expected aggregate sales values.');
}

$productService = new ProductService($db);
$distributorClock = static fn (): DateTimeImmutable => new DateTimeImmutable('2026-03-05 00:00:00', $tz);
$distributorService = new DistributorService($db, $distributorClock);
$salesService = new SaleService($db, $distributorClock);
$supplierService = new SupplierService($db);
$financeService = new FinanceService($db, null, $timezoneName);
$paymentBounds = $distributorService->bounds('2026-03-05', '2026-03-05');

$stats = $db->transaction(static function (Database $db) use (
    $productService,
    $distributorService,
    $salesService,
    $supplierService,
    $financeService,
    $products,
    $distributorNames,
    $supplierNames,
    $payments,
    $datedDeposits,
    $undatedDeposits,
    $chart,
    $paymentBounds,
    $adminId
): array {
    $stats = [
        'products_inserted' => 0,
        'products_skipped' => 0,
        'distributors_inserted' => 0,
        'distributors_skipped' => 0,
        'suppliers_inserted' => 0,
        'suppliers_skipped' => 0,
        'financial_accounts_inserted' => 0,
        'financial_accounts_skipped' => 0,
        'distributor_payments_inserted' => 0,
        'distributor_payments_skipped' => 0,
        'supplier_deposits_inserted' => 0,
        'supplier_deposits_skipped_duplicate' => 0,
        'supplier_deposits_skipped_no_date' => count($undatedDeposits),
        'chart_sales_skipped' => count($chart),
    ];

    $account = $db->fetch("SELECT id FROM financial_accounts WHERE name = 'Cash on Hand' AND is_active = 1 ORDER BY id LIMIT 1");
    if ($account === null) {
        $accountId = $financeService->createAccount(['name' => 'Cash on Hand', 'account_type' => 'cash'], $adminId);
        $stats['financial_accounts_inserted']++;
    } else {
        $accountId = (int) $account['id'];
        $stats['financial_accounts_skipped']++;
    }

    foreach ($products as $name) {
        if ((int) $db->fetchValue('SELECT COUNT(*) FROM products WHERE name = ?', [$name]) > 0) {
            $stats['products_skipped']++;
            continue;
        }
        $productService->create(['name' => $name, 'status' => 'draft', 'reorder_level' => 0], $adminId);
        $stats['products_inserted']++;
    }

    foreach ($distributorNames as $name) {
        if ((int) $db->fetchValue('SELECT COUNT(*) FROM distributors WHERE name = ?', [$name]) > 0) {
            $stats['distributors_skipped']++;
            continue;
        }
        $distributorService->create([
            'name' => $name,
            'distributor_type' => $name === 'NATURGANIC' ? 'direct' : 'distributor',
            'credit_allowed' => 1,
        ], $adminId);
        $stats['distributors_inserted']++;
    }

    foreach (array_values($supplierNames) as $name) {
        if ((int) $db->fetchValue('SELECT COUNT(*) FROM suppliers WHERE name = ?', [$name]) > 0) {
            $stats['suppliers_skipped']++;
            continue;
        }
        $supplierService->create(['name' => $name], $adminId);
        $stats['suppliers_inserted']++;
    }

    foreach ($payments as $payment) {
        $duplicate = (int) $db->fetchValue(
            "SELECT COUNT(*) FROM payments p JOIN distributors d ON d.id = p.distributor_id
              WHERE p.sales_order_id IS NULL AND p.status = 'posted' AND d.name = ?
                AND p.payment_date >= ? AND p.payment_date < ? AND p.amount = ? AND p.payment_method = 'cash'",
            [$payment['name'], $paymentBounds[0], $paymentBounds[1], $payment['amount']]
        );
        if ($duplicate > 0) {
            $stats['distributor_payments_skipped']++;
            continue;
        }
        $distributor = $db->fetch('SELECT id FROM distributors WHERE name = ?', [$payment['name']]);
        if ($distributor === null) {
            throw new RuntimeException('Distributor not found: ' . $payment['name']);
        }
        $distributorService->receivePayment((int) $distributor['id'], [
            'amount' => $payment['amount'],
            'payment_method' => 'cash',
            'financial_account_id' => (string) $accountId,
            'reference_no' => '',
            'remarks' => '',
            'apply' => 0,
        ], $adminId, $salesService);
        $stats['distributor_payments_inserted']++;
    }

    foreach ($datedDeposits as $deposit) {
        $duplicate = (int) $db->fetchValue(
            "SELECT COUNT(*) FROM supplier_payments sp JOIN suppliers s ON s.id = sp.supplier_id
              WHERE sp.purchase_id IS NULL AND sp.status = 'posted' AND s.name = ?
                AND sp.payment_date = ? AND sp.amount = ? AND sp.payment_method = 'cash' AND COALESCE(sp.remarks, '') = ?",
            [$deposit['supplier'], $deposit['date'], $deposit['amount'], $deposit['remarks']]
        );
        if ($duplicate > 0) {
            $stats['supplier_deposits_skipped_duplicate']++;
            continue;
        }
        $supplier = $db->fetch('SELECT id FROM suppliers WHERE name = ?', [$deposit['supplier']]);
        if ($supplier === null) {
            throw new RuntimeException('Supplier not found: ' . $deposit['supplier']);
        }
        $financeService->supplierDeposit([
            'supplier_id' => (string) (int) $supplier['id'],
            'financial_account_id' => (string) $accountId,
            'payment_date' => $deposit['date'],
            'amount' => $deposit['amount'],
            'payment_method' => 'cash',
            'reference_no' => '',
            'remarks' => $deposit['remarks'],
        ], $adminId);
        $stats['supplier_deposits_inserted']++;
    }

    AuditService::log('workbook_import.completed', 'database', null, null, $stats, $db, $adminId);
    return $stats;
});

$say('Workbook import summary');
$say('Actor: ' . $admin['username'] . ' (admin user #' . $adminId . ')');
$say('Products: ' . $stats['products_inserted'] . ' inserted, ' . $stats['products_skipped'] . ' skipped (already registered)');
$say('Distributors: ' . $stats['distributors_inserted'] . ' inserted, ' . $stats['distributors_skipped'] . ' skipped (already registered)');
$say('Suppliers: ' . $stats['suppliers_inserted'] . ' inserted, ' . $stats['suppliers_skipped'] . ' skipped (already registered)');
$say('Cash account: ' . $stats['financial_accounts_inserted'] . ' inserted, ' . $stats['financial_accounts_skipped'] . ' skipped (already registered)');
$say('Distributor payments on account: ' . $stats['distributor_payments_inserted'] . ' inserted, ' . $stats['distributor_payments_skipped'] . ' skipped (already imported)');
$say('Supplier deposits: ' . $stats['supplier_deposits_inserted'] . ' inserted, ' . $stats['supplier_deposits_skipped_duplicate'] . ' skipped (already imported), ' . $stats['supplier_deposits_skipped_no_date'] . ' skipped (no date in workbook)');
foreach ($undatedDeposits as $deposit) {
    $say('  skipped undated deposit: ' . Money::fromCents(Money::toCents($deposit['amount'])) . ' - ' . $deposit['remarks']);
}
$say('Chart1 Daily Sales: ' . $stats['chart_sales_skipped'] . ' non-zero aggregate values intentionally not imported as sale records (no product or cart lines)');
$say('  values: ' . implode(', ', array_map(static fn (array $row): string => $row['date'] . '=' . Money::fromCents(Money::toCents($row['amount'])), $chart)));
$say('Sheets not imported as records: Purchase, SALES, Summary, Reports, Settings, Expenses (headers, formulas and zero/template rows only)');

$countTables = ['products', 'distributors', 'suppliers', 'financial_accounts', 'payments', 'supplier_payments', 'funds_transactions', 'sales_orders', 'sales_order_items', 'purchases', 'purchase_items', 'expenses'];
$counts = [];
foreach ($countTables as $table) {
    $counts[$table] = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $table);
}
$say('Final DB counts: ' . json_encode($counts));

$balanceService = new DistributorService($db);
$balances = [];
foreach (['MJ', 'LHEN', 'NATURGANIC', 'LANCE'] as $name) {
    $row = $db->fetch('SELECT id FROM distributors WHERE name = ?', [$name]);
    $balances[] = $name . '=' . $balanceService->balance((int) $row['id']);
}
$say('Distributor balances: ' . implode(', ', $balances));
$account = $db->fetch("SELECT id FROM financial_accounts WHERE name = 'Cash on Hand' AND is_active = 1 ORDER BY id LIMIT 1");
$say('Cash on Hand balance: ' . $financeService->balance((int) $account['id']));

$paymentRows = $db->fetchAll(
    "SELECT d.name, t.txn_date, p.amount FROM payments p
      JOIN distributors d ON d.id = p.distributor_id
      JOIN funds_transactions t ON t.source_type = 'payments' AND t.source_id = p.id AND t.txn_type = 'distributor_payment'
      WHERE p.sales_order_id IS NULL AND p.status = 'posted' ORDER BY p.id"
);
foreach ($paymentRows as $row) {
    $say('  distributor deposit: ' . $row['name'] . ' ' . $row['txn_date'] . ' ' . $row['amount']);
}
foreach ($financeService->supplierDeposits(20) as $row) {
    $say('  supplier deposit: ' . $row['supplier_name'] . ' ' . $row['payment_date'] . ' ' . $row['amount'] . ' - ' . (string) $row['remarks']);
}
