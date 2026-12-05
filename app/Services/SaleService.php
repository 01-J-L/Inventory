<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Exceptions\ValidationException;
use App\Support\Money;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDOException;

/**
 * Point of sale and sales orders.
 *
 * Checkout is one database transaction:
 *   validate cart, prices, customer and payment → lock the product rows
 *   (FOR UPDATE, in id order) → re-check status, price and stock under the
 *   lock → create the order and its lines (price and average cost frozen) →
 *   record the payment and its funds entry → deduct stock through the ledger
 *   → unique order number → audit.
 * Any failure rolls everything back. A one-time key per cart makes a double
 * submission return the sale already saved.
 *
 * Completed sales are never edited or deleted (database triggers). An Owner or
 * Admin voids a sale with a reason: stock comes back at the frozen cost and
 * every payment is reversed in the funds ledger.
 */
final class SaleService
{
    public const METHODS = ['cash' => 'Cash', 'gcash' => 'GCash', 'bank_transfer' => 'Bank transfer', 'cheque' => 'Cheque'];
    public const MAX_LINES = 100;
    public const MAX_QTY = 100000;

    public function __construct(
        private Database $db,
        private ?Closure $clock = null,
        private ?Closure $beforeCommit = null,
        private string $timezone = 'Asia/Manila',
    ) {
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock ? ($this->clock)() : new DateTimeImmutable('now');
    }

    private function nowUtc(): string
    {
        return $this->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public function today(): string
    {
        return $this->now()->setTimezone(new DateTimeZone($this->timezone))->format('Y-m-d');
    }

    public static function newFormKey(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** Payment methods allowed by the setting sales.payment_methods (Q3). @return array<string, string> */
    public static function allowedMethods(): array
    {
        $v = SettingsService::get('sales.payment_methods', array_keys(self::METHODS));
        if (is_string($v)) {
            $v = json_decode($v, true);
        }
        $codes = is_array($v) ? $v : array_keys(self::METHODS);
        return array_intersect_key(self::METHODS, array_flip($codes)) ?: ['cash' => 'Cash'];
    }

    // =================================================================
    // Validation
    // =================================================================

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed> normalised sale
     */
    public function validate(array $input): array
    {
        $errors = [];
        $s = static fn (string $k): string => trim((string) (is_scalar($input[$k] ?? null) ? $input[$k] : ''));

        if (!preg_match('/^[0-9a-f]{64}$/', $s('idempotency_key'))) {
            $errors['form'][] = 'This sale form has expired. Reload the POS and enter the sale again.';
        }

        // ---- customer
        $type = $s('customer_type');
        $distributor = null;
        if (!in_array($type, ['walk_in', 'distributor'], true)) {
            $errors['customer_type'][] = 'Choose walk-in or distributor.';
        } elseif ($type === 'distributor') {
            $did = $s('distributor_id');
            $distributor = ctype_digit($did) ? $this->db->fetch('SELECT id, name, status, credit_allowed FROM distributors WHERE id = ?', [(int) $did]) : null;
            if ($distributor === null) {
                $errors['distributor_id'][] = 'Choose the distributor.';
            } elseif ($distributor['status'] !== 'active') {
                $errors['distributor_id'][] = 'This distributor is inactive.';
            }
        }
        $customerName = $s('customer_name');
        if (mb_strlen($customerName) > 150) {
            $errors['customer_name'][] = 'Customer name must not exceed 150 characters.';
        }
        $remarks = $s('remarks');
        if (mb_strlen($remarks) > 500) {
            $errors['remarks'][] = 'Remarks must not exceed 500 characters.';
        }

        // ---- cart lines
        $raw = is_array($input['items'] ?? null) ? $input['items'] : [];
        $lines = [];
        $seen = [];
        foreach ($raw as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            $k = "items.{$i}";
            $pid = trim((string) ($row['product_id'] ?? ''));
            $qty = trim((string) ($row['qty'] ?? ''));
            $price = trim((string) ($row['expected_price'] ?? ''));
            $disc = trim((string) ($row['discount'] ?? ''));
            if ($pid === '' && $qty === '') {
                continue;
            }
            $line = ['index' => $i, 'product_id' => ctype_digit($pid) ? (int) $pid : 0, 'qty' => 0, 'expected' => null, 'discount' => 0];
            if ($line['product_id'] === 0) {
                $errors["{$k}.product_id"][] = 'Unknown product in the cart.';
            } elseif (isset($seen[$pid])) {
                $errors["{$k}.product_id"][] = 'This product is in the cart twice.';
            }
            $seen[$pid] = true;
            if (!preg_match('/^\d+$/', $qty) || (int) $qty < 1 || (int) $qty > self::MAX_QTY) {
                $errors["{$k}.qty"][] = 'Quantity must be a whole number of at least 1.';
            } else {
                $line['qty'] = (int) $qty;
            }
            if (!Money::isValid($price)) {
                $errors["{$k}.product_id"][] = 'The cart is missing the price for this product. Reload the POS.';
            } else {
                $line['expected'] = Money::toCents($price);
            }
            if ($disc !== '' && !Money::isValid($disc)) {
                $errors["{$k}.discount"][] = 'Enter the discount as an amount, e.g. 20.00.';
            } elseif ($disc !== '') {
                $line['discount'] = Money::toCents($disc);
            }
            $lines[] = $line;
        }
        if ($lines === []) {
            $errors['items'][] = 'The cart is empty. Add at least one product.';
        } elseif (count($lines) > self::MAX_LINES) {
            $errors['items'][] = 'A sale can have at most ' . self::MAX_LINES . ' products.';
        }

        // ---- products: active, priced, price unchanged, enough stock (final check is under lock)
        $ids = array_values(array_filter(array_column($lines, 'product_id')));
        $products = [];
        if ($ids !== []) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $products = array_column($this->db->fetchAll(
                "SELECT id, sku, name, status, selling_price, stock_qty, avg_cost, cost_price FROM products WHERE id IN ({$marks})", $ids
            ), null, 'id');
        }
        $maxPct = (float) (SettingsService::get('sales.max_line_discount_pct', 100) ?? 100);
        $subtotal = 0;
        foreach ($lines as &$line) {
            $k = "items.{$line['index']}";
            $p = $products[$line['product_id']] ?? null;
            if ($line['product_id'] === 0 || isset($errors["{$k}.product_id"])) {
                continue;
            }
            if ($p === null) {
                $errors["{$k}.product_id"][] = 'This product no longer exists.';
                continue;
            }
            if ($p['status'] !== 'active' || $p['selling_price'] === null) {
                $errors["{$k}.product_id"][] = "{$p['name']} is not available for sale (it is {$p['status']} or has no selling price).";
                continue;
            }
            $current = Money::toCents((string) $p['selling_price']);
            if ($line['expected'] !== null && $line['expected'] !== $current) {
                $errors["{$k}.product_id"][] = "The price of {$p['name']} changed to " . peso(Money::fromCents($current)) . '. Check the cart and try again.';
            }
            if ($line['qty'] > (int) $p['stock_qty']) {
                $errors["{$k}.qty"][] = 'Only ' . number_format((int) $p['stock_qty']) . " {$p['name']} in stock.";
            }
            $line['name'] = $p['name'];
            $line['unit_price'] = $current;
            $gross = $line['qty'] * $current;
            if ($line['discount'] > $gross) {
                $errors["{$k}.discount"][] = 'The discount is more than the line amount.';
            } elseif ($gross > 0 && $line['discount'] * 100 > $gross * $maxPct) {
                $errors["{$k}.discount"][] = 'The discount is more than the allowed ' . rtrim(rtrim(number_format($maxPct, 2), '0'), '.') . '% of the line.';
            }
            $line['line_total'] = max(0, $gross - $line['discount']);
            $subtotal += $line['line_total'];
        }
        unset($line);

        $orderDiscount = 0;
        $od = $s('order_discount');
        if ($od !== '') {
            if (!Money::isValid($od)) {
                $errors['order_discount'][] = 'Enter the discount as an amount, e.g. 50.00.';
            } else {
                $orderDiscount = Money::toCents($od);
                if ($orderDiscount > $subtotal) {
                    $errors['order_discount'][] = 'The order discount is more than the subtotal.';
                }
            }
        }
        $total = max(0, $subtotal - $orderDiscount);

        // ---- payment
        $pay = $this->validatePaymentFields($input, $errors, $total, allowZero: $type === 'distributor');
        if ($type === 'walk_in' && $pay['amount'] !== $total && !isset($errors['amount_paid'])) {
            $errors['amount_paid'][] = 'Walk-in sales must be paid in full (' . peso(Money::fromCents($total)) . ').';
        }
        if ($type === 'distributor' && $distributor !== null && $pay['amount'] < $total && !isset($errors['amount_paid'])) {
            $creditOn = SettingsService::bool('sales.allow_credit', true) && (int) $distributor['credit_allowed'] === 1;
            if (!$creditOn) {
                $errors['amount_paid'][] = "{$distributor['name']} must pay in full: buying on credit is not allowed.";
            }
        }

        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }

        return [
            'key' => $s('idempotency_key'),
            'customer_type' => $type,
            'distributor' => $distributor,
            'customer_name' => $customerName !== '' ? $customerName : null,
            'remarks' => $remarks !== '' ? $remarks : null,
            'lines' => $lines,
            'subtotal' => $subtotal,
            'order_discount' => $orderDiscount,
            'total' => $total,
            'payment' => $pay,
        ];
    }

    /**
     * Shared payment rules (checkout and later payments).
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     * @return array{amount: int, method: ?string, account_id: ?int, tendered: ?int, change: ?int, reference: ?string}
     */
    private function validatePaymentFields(array $input, array &$errors, int $due, bool $allowZero): array
    {
        $s = static fn (string $k): string => trim((string) (is_scalar($input[$k] ?? null) ? $input[$k] : ''));
        $out = ['amount' => 0, 'method' => null, 'account_id' => null, 'tendered' => null, 'change' => null, 'reference' => null];

        $amountRaw = $s('amount_paid');
        if ($amountRaw === '') {
            $out['amount'] = $due;
        } elseif (!Money::isValid($amountRaw)) {
            $errors['amount_paid'][] = 'Enter the amount paid, e.g. 1500.00.';
            return $out;
        } else {
            $out['amount'] = Money::toCents($amountRaw);
        }
        if ($out['amount'] > $due) {
            $errors['amount_paid'][] = 'The amount paid is more than the ' . peso(Money::fromCents($due)) . ' due. For cash, type the extra in "Cash received" to get change.';
            return $out;
        }
        if ($out['amount'] === 0) {
            if (!$allowZero && $due > 0) {
                $errors['amount_paid'][] = 'Enter the amount paid.';
            }
            return $out;
        }

        $method = $s('payment_method');
        if (!array_key_exists($method, self::allowedMethods())) {
            $errors['payment_method'][] = 'Choose a payment method.';
            return $out;
        }
        $out['method'] = $method;

        $acct = $s('financial_account_id');
        $active = ctype_digit($acct) ? $this->db->fetchValue('SELECT is_active FROM financial_accounts WHERE id = ?', [(int) $acct]) : null;
        if ((string) $active !== '1') {
            $errors['financial_account_id'][] = 'Choose the account the money goes into.';
        } else {
            $out['account_id'] = (int) $acct;
        }

        $ref = $s('reference_no');
        $tenderedRaw = $s('amount_tendered');
        if ($method === 'cash') {
            if ($tenderedRaw !== '') {
                if (!Money::isValid($tenderedRaw)) {
                    $errors['amount_tendered'][] = 'Enter the cash received, e.g. 2000.00.';
                } else {
                    $t = Money::toCents($tenderedRaw);
                    if ($t < $out['amount']) {
                        $errors['amount_tendered'][] = 'Cash received (' . peso(Money::fromCents($t)) . ') is less than the amount being paid (' . peso(Money::fromCents($out['amount'])) . ').';
                    } else {
                        $out['tendered'] = $t;
                        $out['change'] = $t - $out['amount'];
                    }
                }
            }
            $out['reference'] = $ref !== '' ? mb_substr($ref, 0, 60) : null;
        } else {
            if ($ref === '') {
                $errors['reference_no'][] = 'Enter the ' . self::METHODS[$method] . ' reference number.';
            } elseif (mb_strlen($ref) > 60 || !preg_match('/^[A-Za-z0-9 .\/#-]+$/', $ref)) {
                $errors['reference_no'][] = 'The reference may contain letters, numbers, spaces and . / # - (up to 60).';
            } else {
                $out['reference'] = $ref;
            }
        }
        return $out;
    }

    // =================================================================
    // Checkout
    // =================================================================

    /**
     * @param array<string, mixed> $input
     * @return array{id: int, duplicate: bool}
     */
    public function checkout(array $input, int $actorId): array
    {
        $key = trim((string) ($input['idempotency_key'] ?? ''));
        if (($existing = $this->byKey($key)) !== null) {
            return ['id' => $existing, 'duplicate' => true];
        }
        $v = $this->validate($input);
        for ($attempt = 1; ; $attempt++) {
            try {
                return ['id' => $this->db->transaction(fn (Database $db): int => $this->save($db, $v, $actorId)), 'duplicate' => false];
            } catch (PDOException $e) {
                if (str_contains($e->getMessage(), 'uq_sales_orders_idempotency') && ($existing = $this->byKey($key)) !== null) {
                    return ['id' => $existing, 'duplicate' => true];
                }
                if ((str_contains($e->getMessage(), 'uq_sales_orders_business_number') || str_contains($e->getMessage(), 'uq_sales_orders_number')) && $attempt < 5) {
                    continue;
                }
                throw $e;
            }
        }
    }

    private function byKey(string $key): ?int
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $key)) {
            return null;
        }
        $id = $this->db->fetchValue('SELECT id FROM sales_orders WHERE idempotency_key = ?', [$key]);
        return $id ? (int) $id : null;
    }

    /** @param array<string, mixed> $v */
    private function save(Database $db, array $v, int $actorId): int
    {
        if ($v['distributor'] !== null) {
            $d = $db->fetch('SELECT status FROM distributors WHERE id = ? FOR UPDATE', [(int) $v['distributor']['id']]);
            if (($d['status'] ?? '') !== 'active') {
                throw new DomainException('The distributor was deactivated meanwhile. Choose another customer.');
            }
        }

        // Lock the stock rows, always in id order, then re-check everything under the lock.
        $ids = array_column($v['lines'], 'product_id');
        sort($ids);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $locked = array_column($db->fetchAll(
            "SELECT p.id, p.sku, p.barcode, p.name, p.unit, p.status, p.selling_price, p.stock_qty, p.avg_cost, p.cost_price, c.name AS category_name
               FROM products p LEFT JOIN product_categories c ON c.id = p.category_id
              WHERE p.id IN ({$marks}) ORDER BY p.id FOR UPDATE", $ids
        ), null, 'id');
        $short = [];
        foreach ($v['lines'] as $line) {
            $p = $locked[$line['product_id']] ?? null;
            if ($p === null || $p['status'] !== 'active' || $p['selling_price'] === null || Money::toCents((string) $p['selling_price']) !== $line['unit_price']) {
                throw new DomainException('A product in the cart changed (price or availability) while you were selling. Check the cart and try again.');
            }
            if ((int) $p['stock_qty'] < $line['qty']) {
                $short[] = "{$p['name']}: {$p['stock_qty']} left, {$line['qty']} in the cart";
            }
        }
        if ($short !== []) {
            throw new DomainException('Not enough stock: ' . implode('; ', $short) . '. Another sale may have just taken it.');
        }

        $nowUtc = $this->nowUtc();
        $number = $this->nextOrderNumber($db);
        $pay = $v['payment'];
        $orderId = $db->insert('sales_orders', [
            'order_number' => $number,
            'customer_type' => $v['customer_type'],
            'distributor_id' => $v['distributor']['id'] ?? null,
            'customer_name' => $v['customer_name'],
            'order_date' => $nowUtc,
            'subtotal' => Money::fromCents($v['subtotal']),
            'order_discount' => Money::fromCents($v['order_discount']),
            'total' => Money::fromCents($v['total']),
            'amount_paid' => Money::fromCents($pay['amount']),
            'payment_status' => self::paymentStatus($v['total'], $pay['amount']),
            'status' => 'completed',
            'remarks' => $v['remarks'],
            'idempotency_key' => $v['key'],
            'created_by' => $actorId,
            'created_at' => $nowUtc,
        ]);

        $summary = [];
        foreach ($v['lines'] as $line) {
            $p = $locked[$line['product_id']];
            // Cost frozen on the line: the moving average, or the listed cost while no stock has a known cost yet.
            // Whole 1/10,000 pesos from the DECIMAL strings: no float rounding.
            $cost4 = Money::toUnits4((string) $p['avg_cost']);
            if ($cost4 <= 0) {
                $cost4 = Money::toUnits4((string) ($p['cost_price'] ?? '0'));
            }
            $lineCost = Money::lineCostCents($line['qty'], $cost4);   // ROUND(qty × unit_cost, 2), as the CHECK computes it
            $itemId = $db->insert('sales_order_items', [
                'sales_order_id' => $orderId,
                'product_id' => $line['product_id'],
                // Product as it was at the moment of sale (renaming it later never rewrites this receipt).
                'product_sku' => (string) $p['sku'],
                'product_barcode' => $p['barcode'],
                'product_name' => (string) $p['name'],
                'product_category' => $p['category_name'],
                'product_unit' => $p['unit'],
                'qty' => $line['qty'],
                'unit_price' => Money::fromCents($line['unit_price']),
                'unit_cost' => Money::fromUnits4($cost4),
                'discount' => Money::fromCents($line['discount']),
                'line_total' => Money::fromCents($line['line_total']),
                'line_cost' => Money::fromCents($lineCost),
                'line_profit' => Money::fromCents($line['line_total'] - $lineCost),
                'created_at' => $nowUtc,
            ]);
            $db->insert('inventory_movements', [
                'product_id' => $line['product_id'],
                'movement_type' => 'sale',
                'qty_change' => -$line['qty'],
                'unit_cost' => Money::fromUnits4($cost4),
                'source_type' => 'sales_order_items',
                'source_id' => $itemId,
                'reason' => "Sale {$number}",
                'created_by' => $actorId,
                'created_at' => $nowUtc,
            ]);
            $summary[] = ['product' => $p['sku'] . ' ' . $p['name'], 'qty' => $line['qty'], 'unit_price' => Money::fromCents($line['unit_price']),
                'discount' => Money::fromCents($line['discount']), 'stock_after' => (int) $p['stock_qty'] - $line['qty']];
        }

        $paymentId = null;
        if ($pay['amount'] > 0) {
            $paymentId = $this->insertPayment($db, $orderId, $number, $v['distributor']['id'] ?? null, $this->customerLabel($v), $pay, $actorId, $nowUtc);
        }

        AuditService::log('sale.completed', 'sales_orders', $orderId, null, [
            'order_number' => $number,
            'customer' => $this->customerLabel($v),
            'total' => Money::fromCents($v['total']),
            'order_discount' => Money::fromCents($v['order_discount']),
            'paid' => Money::fromCents($pay['amount']),
            'method' => $pay['method'],
            'payment_id' => $paymentId,
            'lines' => $summary,
        ], $db, $actorId);

        if ($this->beforeCommit) {
            ($this->beforeCommit)($orderId);
        }
        return $orderId;
    }

    /** @param array<string, mixed> $v */
    private function customerLabel(array $v): string
    {
        return $v['customer_type'] === 'distributor' ? (string) $v['distributor']['name'] : ($v['customer_name'] ?? 'Walk-in customer');
    }

    /** @param array{amount: int, method: ?string, account_id: ?int, tendered: ?int, change: ?int, reference: ?string} $pay */
    private function insertPayment(Database $db, int $orderId, string $number, ?int $distributorId, string $customer, array $pay, int $actorId, string $nowUtc): int
    {
        $paymentId = $db->insert('payments', [
            'sales_order_id' => $orderId,
            'distributor_id' => $distributorId,
            'financial_account_id' => $pay['account_id'],
            'payment_date' => $nowUtc,
            'payment_method' => $pay['method'],
            'amount' => Money::fromCents($pay['amount']),
            'amount_tendered' => $pay['tendered'] !== null ? Money::fromCents($pay['tendered']) : null,
            'change_due' => $pay['change'] !== null ? Money::fromCents($pay['change']) : null,
            'reference_no' => $pay['reference'],
            'created_by' => $actorId,
            'created_at' => $nowUtc,
        ]);
        $db->insert('funds_transactions', [
            'financial_account_id' => $pay['account_id'],
            'txn_date' => $this->today(),
            'direction' => 'in',
            'amount' => Money::fromCents($pay['amount']),
            'txn_type' => 'sale_payment',
            'source_type' => 'payments',
            'source_id' => $paymentId,
            'reference_no' => $pay['reference'],
            'description' => mb_substr("Payment for {$number} ({$customer})", 0, 255),
            'created_by' => $actorId,
            'created_at' => $nowUtc,
        ]);
        return $paymentId;
    }

    private function nextOrderNumber(Database $db): string
    {
        $prefixSetting = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) SettingsService::get('sales.order_prefix', 'SO'))) ?: 'SO';
        $prefix = $prefixSetting . '-' . str_replace('-', '', $this->today()) . '-';
        // Longest first, then highest: "-10000" must sort after "-9999" (plain text order would not).
        $last = $db->fetchValue('SELECT order_number FROM sales_orders WHERE order_number LIKE ? ORDER BY CHAR_LENGTH(order_number) DESC, order_number DESC LIMIT 1 FOR UPDATE', [$prefix . '%']);
        $n = $last ? (int) substr((string) $last, strlen($prefix)) + 1 : 1;
        return $prefix . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    }

    public static function paymentStatus(int $totalCents, int $paidCents): string
    {
        if ($paidCents >= $totalCents) {
            return 'paid';
        }
        return $paidCents > 0 ? 'partial' : 'unpaid';
    }

    // =================================================================
    // Later payments (distributor balances)
    // =================================================================

    /** @param array<string, mixed> $input */
    public function recordPayment(int $orderId, array $input, int $actorId): int
    {
        $order = $this->db->fetch('SELECT * FROM sales_orders WHERE id = ?', [$orderId]) ?? throw new DomainException('Sale not found.');
        $balance = Money::toCents((string) $order['total']) - Money::toCents((string) $order['amount_paid']);
        if ($order['status'] !== 'completed') {
            throw new DomainException('Payments cannot be recorded on a voided sale.');
        }
        if ($balance <= 0) {
            throw new DomainException('This sale is already fully paid.');
        }
        $errors = [];
        if (trim((string) ($input['amount_paid'] ?? '')) === '') {
            $errors['amount_paid'][] = 'Enter the amount paid.';
        }
        $pay = $this->validatePaymentFields($input, $errors, $balance, allowZero: false);
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }

        return $this->db->transaction(function (Database $db) use ($orderId, $pay, $actorId): int {
            $o = $db->fetch(
                'SELECT o.*, d.name AS distributor_name FROM sales_orders o LEFT JOIN distributors d ON d.id = o.distributor_id WHERE o.id = ? FOR UPDATE', [$orderId]
            ) ?? throw new DomainException('Sale not found.');
            $total = Money::toCents((string) $o['total']);
            $paid = Money::toCents((string) $o['amount_paid']);
            if ($o['status'] !== 'completed' || $pay['amount'] > $total - $paid) {
                throw new DomainException('The balance changed meanwhile. Reload the sale and try again.');
            }
            $paymentId = $this->insertPayment($db, $orderId, (string) $o['order_number'], $o['distributor_id'] !== null ? (int) $o['distributor_id'] : null,
                (string) ($o['distributor_name'] ?? $o['customer_name'] ?? 'Walk-in customer'), $pay, $actorId, $this->nowUtc());
            $newPaid = $paid + $pay['amount'];
            $db->execute('UPDATE sales_orders SET amount_paid = ?, payment_status = ? WHERE id = ?',
                [Money::fromCents($newPaid), self::paymentStatus($total, $newPaid), $orderId]);
            AuditService::log('sale_payment.posted', 'payments', $paymentId, null, [
                'order_number' => $o['order_number'], 'amount' => Money::fromCents($pay['amount']), 'method' => $pay['method'],
                'reference_no' => $pay['reference'], 'order_paid' => Money::fromCents($newPaid),
            ], $db, $actorId);
            return $paymentId;
        });
    }

    /** Reverses one payment on a distributor sale (a walk-in sale stays fully paid: void it instead). */
    public function reversePayment(int $orderId, int $paymentId, string $reason, int $actorId): void
    {
        $reason = $this->checkReason($reason, 'reversal_reason');
        $this->db->transaction(function (Database $db) use ($orderId, $paymentId, $reason, $actorId): void {
            $o = $db->fetch('SELECT * FROM sales_orders WHERE id = ? FOR UPDATE', [$orderId]) ?? throw new DomainException('Sale not found.');
            if ($o['status'] !== 'completed') {
                throw new DomainException('This sale is voided; its payments were already reversed.');
            }
            if ($o['customer_type'] === 'walk_in') {
                throw new DomainException('A walk-in sale must stay fully paid. Void the sale instead.');
            }
            $p = $db->fetch('SELECT * FROM payments WHERE id = ? AND sales_order_id = ? FOR UPDATE', [$paymentId, $orderId])
                ?? throw new DomainException('Payment not found on this sale.');
            if ($p['status'] !== 'posted') {
                throw new DomainException('This payment was already reversed.');
            }
            $this->reversePaymentRow($db, $p, (string) $o['order_number'], $reason, $actorId);
            $total = Money::toCents((string) $o['total']);
            $newPaid = Money::toCents((string) $o['amount_paid']) - Money::toCents((string) $p['amount']);
            $db->execute('UPDATE sales_orders SET amount_paid = ?, payment_status = ? WHERE id = ?',
                [Money::fromCents($newPaid), self::paymentStatus($total, $newPaid), $orderId]);
            AuditService::log('sale_payment.reversed', 'payments', $paymentId, ['status' => 'posted'], [
                'status' => 'reversed', 'order_number' => $o['order_number'], 'amount' => $p['amount'], 'reason' => $reason,
                'order_paid' => Money::fromCents($newPaid),
            ], $db, $actorId);
        });
    }

    /** @param array<string, mixed> $p */
    public function reversePaymentRow(Database $db, array $p, string $number, string $reason, int $actorId): void
    {
        $txn = $db->fetch(
            "SELECT id, financial_account_id, amount FROM funds_transactions WHERE source_type = 'payments' AND source_id = ? AND txn_type = 'sale_payment' FOR UPDATE",
            [(int) $p['id']]
        ) ?? throw new DomainException('The funds entry for a payment is missing. Contact the Administrator.');
        $nowUtc = $this->nowUtc();
        $db->insert('funds_transactions', [
            'financial_account_id' => (int) $txn['financial_account_id'],
            'txn_date' => $this->today(),
            'direction' => 'out',
            'amount' => $txn['amount'],
            'txn_type' => 'reversal',
            'source_type' => 'payments',
            'source_id' => (int) $p['id'],
            'reference_no' => $p['reference_no'],
            'description' => mb_substr("Reversal of payment for {$number}: {$reason}", 0, 255),
            'reverses_id' => (int) $txn['id'],
            'created_by' => $actorId,
            'created_at' => $nowUtc,
        ]);
        $db->execute("UPDATE payments SET status = 'reversed', reversed_by = ?, reversed_at = ?, reversal_reason = ? WHERE id = ?",
            [$actorId, $nowUtc, $reason, (int) $p['id']]);
    }

    private function checkReason(string $reason, string $field): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw new ValidationException([$field => ['Give a reason of 5 to 500 characters, e.g. "Customer returned the items".']], [$field => $reason]);
        }
        return $reason;
    }

    // =================================================================
    // Void
    // =================================================================

    /** Voids a completed sale: stock returns at the frozen cost and every payment is reversed. */
    public function void(int $orderId, string $reason, int $actorId): void
    {
        $reason = $this->checkReason($reason, 'void_reason');
        $this->db->transaction(function (Database $db) use ($orderId, $reason, $actorId): void {
            $o = $db->fetch('SELECT * FROM sales_orders WHERE id = ? FOR UPDATE', [$orderId]) ?? throw new DomainException('Sale not found.');
            if ($o['status'] === 'voided') {
                throw new DomainException('This sale was already voided.');
            }
            $lines = $db->fetchAll(
                'SELECT i.id, i.product_id, i.qty, i.unit_cost, i.product_sku AS sku, i.product_name AS name, p.stock_qty, p.avg_cost
                   FROM sales_order_items i JOIN products p ON p.id = i.product_id
                  WHERE i.sales_order_id = ? ORDER BY p.id FOR UPDATE',
                [$orderId]
            );
            $nowUtc = $this->nowUtc();
            foreach ($lines as $l) {
                $db->insert('inventory_movements', [
                    'product_id' => (int) $l['product_id'],
                    'movement_type' => 'void_return',
                    'qty_change' => (int) $l['qty'],
                    'unit_cost' => $l['unit_cost'],
                    'source_type' => 'sales_order_items',
                    'source_id' => (int) $l['id'],
                    'reason' => mb_substr("Void of {$o['order_number']}: {$reason}", 0, 255),
                    'created_by' => $actorId,
                    'created_at' => $nowUtc,
                ]);
                $avg = InventoryService::weightedAverage((int) $l['stock_qty'], (string) $l['avg_cost'], (int) $l['qty'], (string) $l['unit_cost']);
                $db->execute('UPDATE products SET avg_cost = ? WHERE id = ?', [number_format($avg, 4, '.', ''), (int) $l['product_id']]);
            }
            $payments = $db->fetchAll("SELECT * FROM payments WHERE sales_order_id = ? AND status = 'posted' ORDER BY id FOR UPDATE", [$orderId]);
            foreach ($payments as $p) {
                $this->reversePaymentRow($db, $p, (string) $o['order_number'], 'Sale voided: ' . $reason, $actorId);
            }
            $db->execute("UPDATE sales_orders SET status = 'voided', voided_by = ?, voided_at = ?, void_reason = ? WHERE id = ?",
                [$actorId, $nowUtc, $reason, $orderId]);
            AuditService::log('sale.voided', 'sales_orders', $orderId, ['status' => 'completed'], [
                'status' => 'voided', 'order_number' => $o['order_number'], 'reason' => $reason, 'total' => $o['total'],
                'payments_reversed' => array_map(static fn ($p) => ['id' => (int) $p['id'], 'amount' => $p['amount']], $payments),
                'stock_returned' => array_map(static fn ($l) => ['product' => $l['sku'] . ' ' . $l['name'], 'qty' => (int) $l['qty']], $lines),
            ], $db, $actorId);
        });
    }

    // =================================================================
    // Reading
    // =================================================================

    /** Products the POS can sell (active and priced), for the search box. @return list<array<string, mixed>> */
    public function posProducts(): array
    {
        return $this->db->fetchAll(
            "SELECT p.id, p.sku, p.barcode, p.name, p.unit, p.selling_price, p.stock_qty, p.reorder_level, c.name AS category
               FROM products p LEFT JOIN product_categories c ON c.id = p.category_id
              WHERE p.status = 'active' AND p.selling_price IS NOT NULL
              ORDER BY p.name"
        );
    }

    /** @return list<array<string, mixed>> */
    public function distributorOptions(): array
    {
        return $this->db->fetchAll(
            "SELECT d.id, d.name, d.distributor_type, d.credit_allowed,
                    COALESCE((SELECT SUM(o.total - o.amount_paid) FROM sales_orders o WHERE o.distributor_id = d.id AND o.status = 'completed'), 0) AS balance
               FROM distributors d WHERE d.status = 'active' ORDER BY d.distributor_type DESC, d.name"
        );
    }

    /** @return list<array<string, mixed>> */
    public function accountOptions(): array
    {
        return $this->db->fetchAll('SELECT id, name, account_type FROM financial_accounts WHERE is_active = 1 ORDER BY id');
    }

    /**
     * @param array<string, string> $f q, customer (walk_in|distributor), distributor, status, payment, from, to (Manila dates)
     * @return array<string, mixed>
     */
    public function search(array $f, int $page = 1, int $perPage = 20): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (($f['q'] ?? '') !== '') {
            $where[] = '(o.order_number LIKE ? OR o.customer_name LIKE ? OR d.name LIKE ?)';
            $like = '%' . addcslashes($f['q'], '%_\\') . '%';
            array_push($params, $like, $like, $like);
        }
        if (in_array($f['customer'] ?? '', ['walk_in', 'distributor'], true)) {
            $where[] = 'o.customer_type = ?';
            $params[] = $f['customer'];
        }
        if (ctype_digit((string) ($f['distributor'] ?? ''))) {
            $where[] = 'o.distributor_id = ?';
            $params[] = (int) $f['distributor'];
        }
        if (in_array($f['status'] ?? '', ['completed', 'voided'], true)) {
            $where[] = 'o.status = ?';
            $params[] = $f['status'];
        }
        if (in_array($f['payment'] ?? '', ['unpaid', 'partial', 'paid'], true)) {
            $where[] = "o.payment_status = ? AND o.status = 'completed'";
            $params[] = $f['payment'];
        }
        $tz = new DateTimeZone($this->timezone);
        foreach (['from' => '>=', 'to' => '<'] as $k => $op) {
            $date = (string) ($f[$k] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && ($d = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz)) !== false) {
                if ($k === 'to') {
                    $d = $d->modify('+1 day');
                }
                $where[] = "o.order_date {$op} ?";
                $params[] = $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
        }
        if (ctype_digit((string) ($f['cashier'] ?? ''))) {
            $where[] = 'o.created_by = ?';
            $params[] = (int) $f['cashier'];
        }
        $w = implode(' AND ', $where);
        $totals = $this->db->fetch(
            "SELECT COUNT(*) AS orders,
                    COALESCE(SUM(CASE WHEN o.status = 'completed' THEN o.total END), 0) AS sales,
                    COALESCE(SUM(CASE WHEN o.status = 'completed' THEN o.amount_paid END), 0) AS collected,
                    COALESCE(SUM(CASE WHEN o.status = 'completed' THEN o.total - o.amount_paid END), 0) AS receivable,
                    COALESCE(SUM(CASE WHEN o.status = 'completed' THEN
                        (SELECT SUM(i.line_profit) FROM sales_order_items i WHERE i.sales_order_id = o.id) - o.order_discount END), 0) AS profit
               FROM sales_orders o LEFT JOIN distributors d ON d.id = o.distributor_id WHERE {$w}",
            $params
        ) ?? [];
        $total = (int) ($totals['orders'] ?? 0);
        $perPage = min(100, max(5, $perPage));
        $last = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $last);
        $offset = ($page - 1) * $perPage;
        $rows = $this->db->fetchAll(
            "SELECT o.id, o.order_number, o.order_date, o.customer_type, o.customer_name, o.total, o.amount_paid, o.payment_status, o.status,
                    d.name AS distributor_name, u.full_name AS cashier,
                    (SELECT COALESCE(SUM(i.qty), 0) FROM sales_order_items i WHERE i.sales_order_id = o.id) AS units
               FROM sales_orders o
               LEFT JOIN distributors d ON d.id = o.distributor_id
               JOIN users u ON u.id = o.created_by
              WHERE {$w}
              ORDER BY o.order_date DESC, o.id DESC
              LIMIT {$perPage} OFFSET {$offset}",
            $params
        );
        return ['data' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $last, 'totals' => $totals];
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetch(
            "SELECT o.*, d.name AS distributor_name, d.distributor_type, u.full_name AS cashier, vu.full_name AS voided_by_name
               FROM sales_orders o
               LEFT JOIN distributors d ON d.id = o.distributor_id
               JOIN users u ON u.id = o.created_by
               LEFT JOIN users vu ON vu.id = o.voided_by
              WHERE o.id = ?",
            [$id]
        );
    }

    /** @return list<array<string, mixed>> */
    public function items(int $orderId): array
    {
        return $this->db->fetchAll(
            // The frozen snapshot, not the live product: a receipt shows what was sold, as it was named then.
            'SELECT i.*, i.product_sku AS sku, i.product_unit AS unit, p.name AS current_product_name
               FROM sales_order_items i JOIN products p ON p.id = i.product_id WHERE i.sales_order_id = ? ORDER BY i.id',
            [$orderId]
        );
    }

    /** @return list<array<string, mixed>> */
    public function payments(int $orderId): array
    {
        return $this->db->fetchAll(
            'SELECT p.*, a.name AS account_name, u.full_name AS created_by_name, ru.full_name AS reversed_by_name
               FROM payments p
               JOIN financial_accounts a ON a.id = p.financial_account_id
               JOIN users u ON u.id = p.created_by
               LEFT JOIN users ru ON ru.id = p.reversed_by
              WHERE p.sales_order_id = ? ORDER BY p.id',
            [$orderId]
        );
    }
}
