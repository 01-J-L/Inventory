<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Exceptions\ValidationException;
use App\Support\Cost;
use App\Support\Money;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDOException;
use App\Support\BusinessContext;

/**
 * Distributor downstream sales: what a registered distributor sells to ITS
 * OWN customers, from the stock it bought from Naturganic (0011).
 *
 * Separation rules (the point of this module):
 *  - these sales are NOT Naturganic revenue. Nothing here writes to
 *    sales_orders, payments, funds_transactions or inventory_movements;
 *  - Naturganic's stock was already deducted once, when Naturganic sold to
 *    the distributor. Here only the distributor's own stock moves
 *    (distributor_inventory_movements);
 *  - money a distributor collects from its customers
 *    (distributor_sale_payments) is never Naturganic cash, and is unrelated
 *    to what the distributor owes Naturganic (payments);
 *  - DS- numbering is separate from SO- numbering.
 *
 * Profit, per line, from values frozen at the time of sale:
 *   revenue = qty × distributor selling price − discounts
 *   cost    = ROUND(qty × distributor average cost, 2)  (what it paid Naturganic)
 *   profit  = revenue − cost
 *
 * Staff encode these sales on the distributor's behalf: seller_name is who
 * made the sale, encoded_by is the signed-in Naturganic user.
 */
final class DistributorSaleService
{
    public const METHODS = ['cash' => 'Cash', 'gcash' => 'GCash', 'bank_transfer' => 'Bank transfer', 'cheque' => 'Cheque', 'other' => 'Other'];
    public const MAX_LINES = 100;
    public const MAX_QTY = 100000;

    public function __construct(
        private Database $db,
        private ?Closure $clock = null,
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

    // =================================================================
    // Validation
    // =================================================================

    /**
     * @param array<string, mixed> $input distributor_id, customer_name, customer_contact, seller_name, remarks,
     *        items[] (product_id, qty, unit_price, discount), discount, amount_paid, payment_method, reference_no, idempotency_key
     * @return array<string, mixed>
     */
    public function validate(array $input): array
    {
        $errors = [];
        $s = static fn (string $k): string => trim((string) (is_scalar($input[$k] ?? null) ? $input[$k] : ''));

        if (!preg_match('/^[0-9a-f]{64}$/', $s('idempotency_key'))) {
            $errors['form'][] = 'This form has expired. Reload the page and enter the sale again.';
        }

        $did = $s('distributor_id');
        $distributor = ctype_digit($did) ? $this->db->fetch('SELECT id, name, status, distributor_type FROM distributors WHERE id = ? AND business_id = ?', [(int) $did, BusinessContext::id()]) : null;
        if ($distributor === null) {
            $errors['distributor_id'][] = 'Choose the distributor who made the sale.';
        } elseif ($distributor['distributor_type'] !== 'distributor') {
            $errors['distributor_id'][] = "{$distributor['name']} is " . BusinessContext::name() . "'s own direct channel. Record its sales in the POS instead.";
        } elseif ($distributor['status'] !== 'active') {
            $errors['distributor_id'][] = 'This distributor is inactive.';
        }

        $customer = $s('customer_name');
        $contact = $s('customer_contact');
        $seller = $s('seller_name');
        $remarks = $s('remarks');
        if (mb_strlen($customer) > 150) {
            $errors['customer_name'][] = 'Customer name must not exceed 150 characters.';
        }
        if (mb_strlen($contact) > 120) {
            $errors['customer_contact'][] = 'Contact must not exceed 120 characters.';
        }
        if ($seller === '' || mb_strlen($seller) < 2) {
            $errors['seller_name'][] = 'Enter who made the sale (the distributor or its sales person).';
        } elseif (mb_strlen($seller) > 120) {
            $errors['seller_name'][] = 'Seller name must not exceed 120 characters.';
        }
        if (mb_strlen($remarks) > 500) {
            $errors['remarks'][] = 'Remarks must not exceed 500 characters.';
        }

        // ---- lines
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
            $price = trim((string) ($row['unit_price'] ?? ''));
            $disc = trim((string) ($row['discount'] ?? ''));
            if ($pid === '' && $qty === '') {
                continue;
            }
            $line = ['index' => $i, 'product_id' => ctype_digit($pid) ? (int) $pid : 0, 'qty' => 0, 'unit_price' => 0, 'discount' => 0];
            if ($line['product_id'] === 0) {
                $errors["{$k}.product_id"][] = 'Choose a product.';
            } elseif (isset($seen[$pid])) {
                $errors["{$k}.product_id"][] = 'This product is listed twice. Put the total quantity on one line.';
            }
            $seen[$pid] = true;
            if (!preg_match('/^\d+$/', $qty) || (int) $qty < 1 || (int) $qty > self::MAX_QTY) {
                $errors["{$k}.qty"][] = 'Quantity must be a whole number of at least 1.';
            } else {
                $line['qty'] = (int) $qty;
            }
            if (!Money::isValid($price)) {
                $errors["{$k}.unit_price"][] = 'Enter the selling price, e.g. 150.00.';
            } else {
                $line['unit_price'] = Money::toCents($price);
            }
            if ($disc !== '' && !Money::isValid($disc)) {
                $errors["{$k}.discount"][] = 'Enter the discount as an amount, e.g. 20.00.';
            } elseif ($disc !== '') {
                $line['discount'] = Money::toCents($disc);
            }
            $lines[] = $line;
        }
        if ($lines === []) {
            $errors['items'][] = 'Add at least one product.';
        } elseif (count($lines) > self::MAX_LINES) {
            $errors['items'][] = 'A sale can have at most ' . self::MAX_LINES . ' products.';
        }

        // ---- stock (final check is under lock) and line totals
        $stock = [];
        if ($distributor !== null && $lines !== []) {
            $ids = array_values(array_filter(array_column($lines, 'product_id')));
            if ($ids !== []) {
                $marks = implode(',', array_fill(0, count($ids), '?'));
                $stock = array_column($this->db->fetchAll(
                    "SELECT p.id, p.name, p.status, COALESCE(di.qty, 0) AS qty
                       FROM products p LEFT JOIN distributor_inventory di ON di.product_id = p.id AND di.distributor_id = ?
                      WHERE p.business_id = ? AND p.id IN ({$marks})",
                    array_merge([(int) $distributor['id'], BusinessContext::id()], $ids)
                ), null, 'id');
            }
        }
        $subtotal = 0;
        foreach ($lines as &$line) {
            $k = "items.{$line['index']}";
            if ($line['product_id'] === 0 || isset($errors["{$k}.product_id"])) {
                continue;
            }
            $p = $stock[$line['product_id']] ?? null;
            if ($distributor !== null && $p === null) {
                $errors["{$k}.product_id"][] = 'This product no longer exists.';
                continue;
            }
            if ($p !== null) {
                $line['name'] = $p['name'];
                if ((int) $p['qty'] <= 0) {
                    $errors["{$k}.qty"][] = "{$distributor['name']} has no {$p['name']} in stock. Stock comes only from purchases from " . BusinessContext::name() . '.';
                } elseif ($line['qty'] > (int) $p['qty']) {
                    $errors["{$k}.qty"][] = "{$distributor['name']} has only " . number_format((int) $p['qty']) . " {$p['name']} in stock.";
                }
            }
            $gross = $line['qty'] * $line['unit_price'];
            if ($line['discount'] > $gross) {
                $errors["{$k}.discount"][] = 'The discount is more than the line amount.';
            }
            $line['line_total'] = max(0, $gross - $line['discount']);
            $subtotal += $line['line_total'];
        }
        unset($line);

        $discount = 0;
        if ($s('discount') !== '') {
            if (!Money::isValid($s('discount'))) {
                $errors['discount'][] = 'Enter the discount as an amount, e.g. 50.00.';
            } else {
                $discount = Money::toCents($s('discount'));
                if ($discount > $subtotal) {
                    $errors['discount'][] = 'The discount is more than the subtotal.';
                }
            }
        }
        $total = max(0, $subtotal - $discount);
        if ($lines !== [] && $total === 0 && !isset($errors['discount'])) {
            $errors['items'][] = 'The sale total must be more than zero.';
        }

        $pay = $this->validatePayment($input, $errors, $total);
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        return [
            'key' => $s('idempotency_key'),
            'distributor' => $distributor,
            'customer_name' => $customer !== '' ? $customer : null,
            'customer_contact' => $contact !== '' ? $contact : null,
            'seller_name' => $seller,
            'remarks' => $remarks !== '' ? $remarks : null,
            'lines' => $lines,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'total' => $total,
            'payment' => $pay,
        ];
    }

    /**
     * Blank amount = paid in full. 0 = unpaid (the customer owes the distributor).
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     * @return array{amount: int, method: ?string, reference: ?string}
     */
    private function validatePayment(array $input, array &$errors, int $due, bool $blankMeansFull = true): array
    {
        $raw = trim((string) (is_scalar($input['amount_paid'] ?? null) ? $input['amount_paid'] : ''));
        $out = ['amount' => 0, 'method' => null, 'reference' => null];
        if ($raw === '') {
            $out['amount'] = $blankMeansFull ? $due : 0;
        } elseif (!Money::isValid($raw)) {
            $errors['amount_paid'][] = 'Enter the amount collected, e.g. 500.00 (0 if unpaid).';
            return $out;
        } else {
            $out['amount'] = Money::toCents($raw);
        }
        if ($out['amount'] > $due) {
            $errors['amount_paid'][] = 'The amount collected is more than the ' . peso(Money::fromCents($due)) . ' due.';
            return $out;
        }
        if ($out['amount'] === 0) {
            if (!$blankMeansFull && $due > 0) {
                $errors['amount_paid'][] = 'Enter the amount collected.';
            }
            return $out;
        }
        $method = trim((string) ($input['payment_method'] ?? ''));
        if (!array_key_exists($method, self::METHODS)) {
            $errors['payment_method'][] = 'Choose how the customer paid.';
            return $out;
        }
        $out['method'] = $method;
        $ref = trim((string) ($input['reference_no'] ?? ''));
        if (!in_array($method, ['cash', 'other'], true) && $ref === '') {
            $errors['reference_no'][] = 'Enter the ' . self::METHODS[$method] . ' reference number.';
        } elseif ($ref !== '' && (mb_strlen($ref) > 60 || !preg_match('/^[A-Za-z0-9 .\/#-]+$/', $ref))) {
            $errors['reference_no'][] = 'The reference may contain letters, numbers, spaces and . / # - (up to 60).';
        } else {
            $out['reference'] = $ref !== '' ? $ref : null;
        }
        return $out;
    }

    // =================================================================
    // Recording a sale
    // =================================================================

    /**
     * @param array<string, mixed> $input
     * @return array{id: int, duplicate: bool}
     */
    public function record(array $input, int $actorId): array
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
                if (str_contains($e->getMessage(), 'uq_distributor_sales_idempotency') && ($existing = $this->byKey($key)) !== null) {
                    return ['id' => $existing, 'duplicate' => true];
                }
                if (str_contains($e->getMessage(), 'uq_distributor_sales_number') && $attempt < 5) {
                    continue;
                }
                if (str_contains($e->getMessage(), 'Insufficient distributor stock')) {
                    throw new DomainException('Not enough distributor stock: another sale may have just used it. Check the quantities and try again.');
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
        $id = $this->db->fetchValue('SELECT id FROM distributor_sales WHERE idempotency_key = ? AND business_id = ?', [$key, BusinessContext::id()]);
        return $id ? (int) $id : null;
    }

    /** @param array<string, mixed> $v */
    private function save(Database $db, array $v, int $actorId): int
    {
        $did = (int) $v['distributor']['id'];
        $d = $db->fetch('SELECT status, distributor_type FROM distributors WHERE id = ? AND business_id = ? FOR UPDATE', [$did, BusinessContext::id()]);
        if (($d['status'] ?? '') !== 'active' || ($d['distributor_type'] ?? '') !== 'distributor') {
            throw new DomainException('The distributor was deactivated meanwhile.');
        }

        // Lock this distributor's stock rows in product order, then re-check under the lock.
        $ids = array_column($v['lines'], 'product_id');
        sort($ids);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $held = array_column($db->fetchAll(
            "SELECT di.product_id, di.qty, di.avg_cost, p.sku, p.name
               FROM distributor_inventory di JOIN products p ON p.id = di.product_id
              WHERE di.business_id = ? AND di.distributor_id = ? AND di.product_id IN ({$marks}) ORDER BY di.product_id FOR UPDATE",
            array_merge([BusinessContext::id(), $did], $ids)
        ), null, 'product_id');
        $short = [];
        foreach ($v['lines'] as $line) {
            $h = $held[$line['product_id']] ?? null;
            if ($h === null || (int) $h['qty'] < $line['qty']) {
                $short[] = ($h['name'] ?? $line['name'] ?? 'Product') . ': ' . (int) ($h['qty'] ?? 0) . ' held, ' . $line['qty'] . ' sold';
            }
        }
        if ($short !== []) {
            throw new DomainException('Not enough distributor stock: ' . implode('; ', $short) . '.');
        }

        // Freeze each line's cost at the distributor's current average cost.
        $costTotal = 0;
        foreach ($v['lines'] as &$line) {
            $line['cost_units'] = Cost::toUnits((string) $held[$line['product_id']]['avg_cost']);
            $line['line_cost'] = Cost::lineCostCents($line['qty'], $line['cost_units']);
            $costTotal += $line['line_cost'];
        }
        unset($line);

        $nowUtc = $this->nowUtc();
        $number = $this->nextNumber($db);
        $pay = $v['payment'];
        $saleId = $db->insert('distributor_sales', [
            'business_id' => BusinessContext::id(),
            'sale_number' => $number,
            'distributor_id' => $did,
            'customer_name' => $v['customer_name'],
            'customer_contact' => $v['customer_contact'],
            'sale_date' => $nowUtc,
            'subtotal' => Money::fromCents($v['subtotal']),
            'discount' => Money::fromCents($v['discount']),
            'total' => Money::fromCents($v['total']),
            'cost_total' => Money::fromCents($costTotal),
            'gross_profit' => Money::fromCents($v['total'] - $costTotal),
            'amount_paid' => Money::fromCents($pay['amount']),
            'payment_status' => SaleService::paymentStatus($v['total'], $pay['amount']),
            'status' => 'completed',
            'seller_name' => $v['seller_name'],
            'remarks' => $v['remarks'],
            'idempotency_key' => $v['key'],
            'encoded_by' => $actorId,
            'created_at' => $nowUtc,
        ]);

        $summary = [];
        foreach ($v['lines'] as $line) {
            $itemId = $db->insert('distributor_sale_items', [
                'business_id' => BusinessContext::id(),
                'distributor_sale_id' => $saleId,
                'product_id' => $line['product_id'],
                'qty' => $line['qty'],
                'unit_price' => Money::fromCents($line['unit_price']),
                'unit_cost' => Cost::fromUnits($line['cost_units']),
                'discount' => Money::fromCents($line['discount']),
                'line_total' => Money::fromCents($line['line_total']),
                'line_cost' => Money::fromCents($line['line_cost']),
                'line_profit' => Money::fromCents($line['line_total'] - $line['line_cost']),
                'created_at' => $nowUtc,
            ]);
            $db->insert('distributor_inventory_movements', [
                'business_id' => BusinessContext::id(),
                'distributor_id' => $did,
                'product_id' => $line['product_id'],
                'movement_type' => 'sale',
                'qty_change' => -$line['qty'],
                'unit_cost' => Cost::fromUnits($line['cost_units']),
                'source_type' => 'distributor_sale_items',
                'source_id' => $itemId,
                'reason' => "Distributor sale {$number}",
                'created_by' => $actorId,
                'created_at' => $nowUtc,
            ]);
            $h = $held[$line['product_id']];
            $summary[] = ['product' => $h['sku'] . ' ' . $h['name'], 'qty' => $line['qty'], 'unit_price' => Money::fromCents($line['unit_price']),
                'unit_cost' => Cost::fromUnits($line['cost_units']), 'stock_after' => (int) $h['qty'] - $line['qty']];
        }

        $paymentId = null;
        if ($pay['amount'] > 0) {
            $paymentId = $db->insert('distributor_sale_payments', [
                'business_id' => BusinessContext::id(),
                'distributor_sale_id' => $saleId,
                'payment_date' => $nowUtc,
                'payment_method' => $pay['method'],
                'amount' => Money::fromCents($pay['amount']),
                'reference_no' => $pay['reference'],
                'created_by' => $actorId,
                'created_at' => $nowUtc,
            ]);
        }

        AuditService::log('distributor_sale.recorded', 'distributor_sales', $saleId, null, [
            'sale_number' => $number,
            'distributor' => $v['distributor']['name'],
            'customer' => $v['customer_name'] ?? 'Walk-in customer',
            'seller' => $v['seller_name'],
            'total' => Money::fromCents($v['total']),
            'cost' => Money::fromCents($costTotal),
            'profit' => Money::fromCents($v['total'] - $costTotal),
            'collected' => Money::fromCents($pay['amount']),
            'payment_id' => $paymentId,
            'lines' => $summary,
        ], $db, $actorId);
        return $saleId;
    }

    /** DS-YYYYMMDD-0001, numbered per Manila day, separate from SO- numbers. */
    private function nextNumber(Database $db): string
    {
        // KMB numbers carry its prefix (KMB-DS-...); Naturganic keeps DS-... Numbered per business.
        $prefix = BusinessContext::numberPrefix() . 'DS-' . str_replace('-', '', $this->today()) . '-';
        $last = $db->fetchValue('SELECT sale_number FROM distributor_sales WHERE business_id = ? AND sale_number LIKE ? ORDER BY sale_number DESC LIMIT 1 FOR UPDATE',
            [BusinessContext::id(), $prefix . '%']);
        $n = $last ? (int) substr((string) $last, strlen($prefix)) + 1 : 1;
        return $prefix . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    }

    // =================================================================
    // Collections (customer payments to the distributor)
    // =================================================================

    /** @param array<string, mixed> $input amount_paid, payment_method, reference_no, remarks */
    public function recordPayment(int $saleId, array $input, int $actorId): int
    {
        $sale = $this->find($saleId) ?? throw new DomainException('Distributor sale not found.');
        $errors = [];
        $due = Money::toCents((string) $sale['total']) - Money::toCents((string) $sale['amount_paid']);
        $pay = $this->validatePayment($input, $errors, $due, blankMeansFull: false);
        $remarks = trim((string) ($input['remarks'] ?? ''));
        if (mb_strlen($remarks) > 255) {
            $errors['remarks'][] = 'Remarks must not exceed 255 characters.';
        }
        if ($errors === [] && $pay['amount'] <= 0) {
            $errors['amount_paid'][] = 'Enter the amount collected.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }

        return $this->db->transaction(function (Database $db) use ($saleId, $pay, $remarks, $actorId): int {
            $s = $db->fetch('SELECT * FROM distributor_sales WHERE id = ? AND business_id = ? FOR UPDATE', [$saleId, BusinessContext::id()]) ?? throw new DomainException('Distributor sale not found.');
            if ($s['status'] !== 'completed') {
                throw new DomainException('This sale was voided.');
            }
            $total = Money::toCents((string) $s['total']);
            $paid = Money::toCents((string) $s['amount_paid']);
            if ($pay['amount'] > $total - $paid) {
                throw new DomainException('Only ' . peso(Money::fromCents($total - $paid)) . ' is still due on this sale.');
            }
            $nowUtc = $this->nowUtc();
            $id = $db->insert('distributor_sale_payments', [
                'business_id' => BusinessContext::id(),
                'distributor_sale_id' => $saleId,
                'payment_date' => $nowUtc,
                'payment_method' => $pay['method'],
                'amount' => Money::fromCents($pay['amount']),
                'reference_no' => $pay['reference'],
                'remarks' => $remarks !== '' ? $remarks : null,
                'created_by' => $actorId,
                'created_at' => $nowUtc,
            ]);
            $newPaid = $paid + $pay['amount'];
            $db->execute('UPDATE distributor_sales SET amount_paid = ?, payment_status = ? WHERE id = ? AND business_id = ?',
                [Money::fromCents($newPaid), SaleService::paymentStatus($total, $newPaid), $saleId, BusinessContext::id()]);
            AuditService::log('distributor_sale.payment_recorded', 'distributor_sales', $saleId, ['amount_paid' => $s['amount_paid']], [
                'amount_paid' => Money::fromCents($newPaid), 'payment_id' => $id, 'amount' => Money::fromCents($pay['amount']), 'method' => $pay['method'],
            ], $db, $actorId);
            return $id;
        });
    }

    public function reversePayment(int $saleId, int $paymentId, string $reason, int $actorId): void
    {
        $reason = $this->checkReason($reason, 'reversal_reason');
        $this->db->transaction(function (Database $db) use ($saleId, $paymentId, $reason, $actorId): void {
            $s = $db->fetch('SELECT * FROM distributor_sales WHERE id = ? AND business_id = ? FOR UPDATE', [$saleId, BusinessContext::id()]) ?? throw new DomainException('Distributor sale not found.');
            $p = $db->fetch('SELECT * FROM distributor_sale_payments WHERE id = ? AND distributor_sale_id = ? AND business_id = ? FOR UPDATE', [$paymentId, $saleId, BusinessContext::id()])
                ?? throw new DomainException('Collection not found on this sale.');
            if ($p['status'] !== 'posted') {
                throw new DomainException('This collection was already reversed.');
            }
            $this->reverseRow($db, $s, $p, $reason, $actorId);
        });
    }

    /** @param array<string, mixed> $s sale row (locked) @param array<string, mixed> $p payment row (locked) */
    private function reverseRow(Database $db, array $s, array $p, string $reason, int $actorId): void
    {
        $nowUtc = $this->nowUtc();
        $db->execute("UPDATE distributor_sale_payments SET status = 'reversed', reversed_by = ?, reversed_at = ?, reversal_reason = ? WHERE id = ? AND business_id = ?",
            [$actorId, $nowUtc, $reason, (int) $p['id'], BusinessContext::id()]);
        if ($s['status'] === 'completed') {
            $total = Money::toCents((string) $s['total']);
            $paid = Money::toCents((string) $s['amount_paid']) - Money::toCents((string) $p['amount']);
            $db->execute('UPDATE distributor_sales SET amount_paid = ?, payment_status = ? WHERE id = ? AND business_id = ?',
                [Money::fromCents($paid), SaleService::paymentStatus($total, $paid), (int) $s['id'], BusinessContext::id()]);
            $s['amount_paid'] = Money::fromCents($paid);
        }
        AuditService::log('distributor_sale.payment_reversed', 'distributor_sales', (int) $s['id'], ['payment_id' => (int) $p['id'], 'status' => 'posted'], [
            'status' => 'reversed', 'amount' => $p['amount'], 'reason' => $reason,
        ], $db, $actorId);
    }

    private function checkReason(string $reason, string $field): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new ValidationException([$field => ['Give a reason (3 to 500 characters).']], [$field => $reason]);
        }
        return $reason;
    }

    // =================================================================
    // Void
    // =================================================================

    /** Voids a downstream sale: the units go back into the distributor's stock at the frozen cost; collections are reversed. */
    public function void(int $saleId, string $reason, int $actorId): void
    {
        $reason = $this->checkReason($reason, 'void_reason');
        $this->db->transaction(function (Database $db) use ($saleId, $reason, $actorId): void {
            $s = $db->fetch('SELECT * FROM distributor_sales WHERE id = ? AND business_id = ? FOR UPDATE', [$saleId, BusinessContext::id()]) ?? throw new DomainException('Distributor sale not found.');
            if ($s['status'] === 'voided') {
                throw new DomainException('This sale was already voided.');
            }
            $payments = $db->fetchAll("SELECT * FROM distributor_sale_payments WHERE business_id = ? AND distributor_sale_id = ? AND status = 'posted' ORDER BY id FOR UPDATE", [BusinessContext::id(), $saleId]);
            foreach ($payments as $p) {
                $this->reverseRow($db, $s, $p, 'Sale voided: ' . $reason, $actorId);
                $s['amount_paid'] = Money::fromCents(Money::toCents((string) $s['amount_paid']) - Money::toCents((string) $p['amount']));
            }
            $lines = $db->fetchAll('SELECT id, product_id, qty, unit_cost FROM distributor_sale_items WHERE business_id = ? AND distributor_sale_id = ? ORDER BY product_id', [BusinessContext::id(), $saleId]);
            $nowUtc = $this->nowUtc();
            foreach ($lines as $l) {
                $db->insert('distributor_inventory_movements', [
                    'business_id' => BusinessContext::id(),
                    'distributor_id' => (int) $s['distributor_id'],
                    'product_id' => (int) $l['product_id'],
                    'movement_type' => 'void_return',
                    'qty_change' => (int) $l['qty'],
                    'unit_cost' => $l['unit_cost'],
                    'source_type' => 'distributor_sale_items',
                    'source_id' => (int) $l['id'],
                    'reason' => mb_substr("Void of {$s['sale_number']}: {$reason}", 0, 255),
                    'created_by' => $actorId,
                    'created_at' => $nowUtc,
                ]);
            }
            $db->execute("UPDATE distributor_sales SET status = 'voided', voided_by = ?, voided_at = ?, void_reason = ? WHERE id = ? AND business_id = ?",
                [$actorId, $nowUtc, $reason, $saleId, BusinessContext::id()]);
            AuditService::log('distributor_sale.voided', 'distributor_sales', $saleId, ['status' => 'completed'], [
                'status' => 'voided', 'sale_number' => $s['sale_number'], 'reason' => $reason, 'total' => $s['total'],
                'payments_reversed' => array_map(static fn ($p) => ['id' => (int) $p['id'], 'amount' => $p['amount']], $payments),
            ], $db, $actorId);
        });
    }

    // =================================================================
    // Distributor stock adjustments (damage, loss, count corrections)
    // =================================================================

    /** @param array<string, mixed> $input distributor_id, product_id, type (adjustment_in|adjustment_out), qty, reason */
    public function adjust(array $input, int $actorId): int
    {
        $errors = [];
        $did = trim((string) ($input['distributor_id'] ?? ''));
        $pid = trim((string) ($input['product_id'] ?? ''));
        $type = trim((string) ($input['type'] ?? ''));
        $qty = trim((string) ($input['qty'] ?? ''));
        $reason = trim((string) ($input['reason'] ?? ''));
        if (!ctype_digit($did)) {
            $errors['distributor_id'][] = 'Choose the distributor.';
        }
        if (!ctype_digit($pid)) {
            $errors['product_id'][] = 'Choose the product.';
        }
        if (!in_array($type, ['adjustment_in', 'adjustment_out'], true)) {
            $errors['type'][] = 'Choose add or remove.';
        }
        if (!preg_match('/^\d+$/', $qty) || (int) $qty < 1 || (int) $qty > self::MAX_QTY) {
            $errors['qty'][] = 'Quantity must be a whole number of at least 1.';
        }
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 255) {
            $errors['reason'][] = 'Give the reason (3 to 255 characters), e.g. "2 bottles damaged in transit".';
        }
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        return $this->db->transaction(function (Database $db) use ($did, $pid, $type, $qty, $reason, $actorId): int {
            $d = $db->fetch('SELECT id, name, distributor_type FROM distributors WHERE id = ? AND business_id = ? FOR UPDATE', [(int) $did, BusinessContext::id()]) ?? throw new DomainException('Distributor not found.');
            if ($d['distributor_type'] !== 'distributor') {
                throw new DomainException('Only registered distributors hold distributor stock.');
            }
            $row = $db->fetch('SELECT qty, avg_cost FROM distributor_inventory WHERE business_id = ? AND distributor_id = ? AND product_id = ? FOR UPDATE', [BusinessContext::id(), (int) $did, (int) $pid]);
            if ($row === null) {
                throw new DomainException('This distributor has never received this product from ' . BusinessContext::name() . '. Stock can only originate from ' . BusinessContext::name() . ' sales.');
            }
            $n = (int) $qty;
            if ($type === 'adjustment_out' && $n > (int) $row['qty']) {
                throw new DomainException("Only {$row['qty']} held; cannot remove {$n}.");
            }
            $id = $db->insert('distributor_inventory_movements', [
                'business_id' => BusinessContext::id(),
                'distributor_id' => (int) $did,
                'product_id' => (int) $pid,
                'movement_type' => $type,
                'qty_change' => $type === 'adjustment_in' ? $n : -$n,
                // A count correction upward is valued at the current average, so it never changes the average.
                'unit_cost' => $row['avg_cost'],
                'reason' => $reason,
                'created_by' => $actorId,
                'created_at' => $this->nowUtc(),
            ]);
            AuditService::log('distributor_stock.adjusted', 'distributors', (int) $did, ['qty' => (int) $row['qty']], [
                'product_id' => (int) $pid, 'type' => $type, 'qty' => $type === 'adjustment_in' ? $n : -$n, 'reason' => $reason, 'movement_id' => $id,
            ], $db, $actorId);
            return $id;
        });
    }

    // =================================================================
    // Reading
    // =================================================================

    /** @return array{0: ?string, 1: ?string} UTC bounds for Manila dates (inclusive from, inclusive to) */
    public function bounds(?string $from, ?string $to): array
    {
        $tz = new DateTimeZone($this->timezone);
        $utc = new DateTimeZone('UTC');
        $conv = static function (?string $d, bool $end) use ($tz, $utc): ?string {
            if ($d === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                return null;
            }
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d, $tz);
            if ($dt === false || $dt->format('Y-m-d') !== $d) {
                return null;
            }
            return ($end ? $dt->modify('+1 day') : $dt)->setTimezone($utc)->format('Y-m-d H:i:s');
        };
        return [$conv($from, false), $conv($to, true)];
    }

    /**
     * @param array<string, string> $f q, distributor, product, payment (unpaid|partial|paid), status (completed|voided), from, to
     * @return array{0: string, 1: list<mixed>}
     */
    private function where(array $f): array
    {
        $where = ['s.business_id = ?'];
        $params = [BusinessContext::id()];
        if (($f['q'] ?? '') !== '') {
            $where[] = '(s.sale_number LIKE ? OR s.customer_name LIKE ? OR s.seller_name LIKE ?)';
            $like = '%' . addcslashes($f['q'], '%_\\') . '%';
            array_push($params, $like, $like, $like);
        }
        if (ctype_digit((string) ($f['distributor'] ?? ''))) {
            $where[] = 's.distributor_id = ?';
            $params[] = (int) $f['distributor'];
        }
        if (ctype_digit((string) ($f['product'] ?? ''))) {
            $where[] = 'EXISTS (SELECT 1 FROM distributor_sale_items x WHERE x.distributor_sale_id = s.id AND x.product_id = ?)';
            $params[] = (int) $f['product'];
        }
        if (in_array($f['payment'] ?? '', ['unpaid', 'partial', 'paid'], true)) {
            $where[] = 's.payment_status = ?';
            $params[] = $f['payment'];
        }
        if (in_array($f['status'] ?? '', ['completed', 'voided'], true)) {
            $where[] = 's.status = ?';
            $params[] = $f['status'];
        }
        [$fromUtc, $toUtc] = $this->bounds($f['from'] ?? null, $f['to'] ?? null);
        if ($fromUtc !== null) {
            $where[] = 's.sale_date >= ?';
            $params[] = $fromUtc;
        }
        if ($toUtc !== null) {
            $where[] = 's.sale_date < ?';
            $params[] = $toUtc;
        }
        return [implode(' AND ', $where), $params];
    }

    /** @param array<string, string> $f @return array<string, mixed> */
    public function search(array $f, int $page = 1, int $perPage = 20): array
    {
        [$where, $params] = $this->where($f);
        $t = $this->db->fetch(
            "SELECT COUNT(*) AS n,
                    COALESCE(SUM(CASE WHEN s.status = 'completed' THEN s.total END), 0) AS revenue,
                    COALESCE(SUM(CASE WHEN s.status = 'completed' THEN s.cost_total END), 0) AS cost,
                    COALESCE(SUM(CASE WHEN s.status = 'completed' THEN s.gross_profit END), 0) AS profit,
                    COALESCE(SUM(CASE WHEN s.status = 'completed' THEN s.amount_paid END), 0) AS collected,
                    COALESCE(SUM(CASE WHEN s.status = 'completed' THEN s.balance_due END), 0) AS receivable
               FROM distributor_sales s WHERE {$where}", $params
        ) ?? [];
        $total = (int) ($t['n'] ?? 0);
        $perPage = min(100, max(5, $perPage));
        $last = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $last);
        $offset = ($page - 1) * $perPage;
        $rows = $this->db->fetchAll(
            "SELECT s.*, d.name AS distributor_name, u.full_name AS encoded_by_name,
                    (SELECT COALESCE(SUM(i.qty), 0) FROM distributor_sale_items i WHERE i.distributor_sale_id = s.id) AS units
               FROM distributor_sales s
               JOIN distributors d ON d.id = s.distributor_id
               JOIN users u ON u.id = s.encoded_by
              WHERE {$where}
              ORDER BY s.sale_date DESC, s.id DESC LIMIT {$perPage} OFFSET {$offset}",
            $params
        );
        return ['data' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $last, 'totals' => $t];
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetch(
            'SELECT s.*, d.name AS distributor_name, d.contact_person AS distributor_contact, d.phone AS distributor_phone,
                    u.full_name AS encoded_by_name, v.full_name AS voided_by_name
               FROM distributor_sales s
               JOIN distributors d ON d.id = s.distributor_id
               JOIN users u ON u.id = s.encoded_by
               LEFT JOIN users v ON v.id = s.voided_by
              WHERE s.id = ? AND s.business_id = ?',
            [$id, BusinessContext::id()]
        );
    }

    /** @return list<array<string, mixed>> */
    public function items(int $saleId): array
    {
        return $this->db->fetchAll(
            'SELECT i.*, p.sku, p.name, p.unit FROM distributor_sale_items i JOIN products p ON p.id = i.product_id
              WHERE i.distributor_sale_id = ? AND i.business_id = ? ORDER BY i.id',
            [$saleId, BusinessContext::id()]
        );
    }

    /** @return list<array<string, mixed>> */
    public function payments(int $saleId): array
    {
        return $this->db->fetchAll(
            'SELECT p.*, u.full_name AS created_by_name, r.full_name AS reversed_by_name
               FROM distributor_sale_payments p
               JOIN users u ON u.id = p.created_by
               LEFT JOIN users r ON r.id = p.reversed_by
              WHERE p.distributor_sale_id = ? AND p.business_id = ? ORDER BY p.id',
            [$saleId, BusinessContext::id()]
        );
    }

    /** Registered, active distributors (the only ones with their own stock). @return list<array<string, mixed>> */
    public function distributorOptions(bool $activeOnly = true): array
    {
        return $this->db->fetchAll(
            "SELECT id, name, status FROM distributors WHERE business_id = ? AND distributor_type = 'distributor'" . ($activeOnly ? " AND status = 'active'" : '') . ' ORDER BY name',
            [BusinessContext::id()]
        );
    }

    /**
     * Stock held by distributors, with value at the distributor's cost and at
     * the suggested retail price.
     *
     * @param array<string, string> $f distributor, product, q, stock (in|out)
     * @return list<array<string, mixed>>
     */
    public function stock(array $f = []): array
    {
        $where = ['di.business_id = ?', "d.distributor_type = 'distributor'"];
        $params = [BusinessContext::id()];
        if (ctype_digit((string) ($f['distributor'] ?? ''))) {
            $where[] = 'di.distributor_id = ?';
            $params[] = (int) $f['distributor'];
        }
        if (ctype_digit((string) ($f['product'] ?? ''))) {
            $where[] = 'di.product_id = ?';
            $params[] = (int) $f['product'];
        }
        if (($f['q'] ?? '') !== '') {
            $where[] = '(p.name LIKE ? OR p.sku LIKE ? OR d.name LIKE ?)';
            $like = '%' . addcslashes($f['q'], '%_\\') . '%';
            array_push($params, $like, $like, $like);
        }
        if (($f['stock'] ?? '') === 'in') {
            $where[] = 'di.qty > 0';
        } elseif (($f['stock'] ?? '') === 'out') {
            $where[] = 'di.qty = 0';
        }
        return $this->db->fetchAll(
            'SELECT di.distributor_id, di.product_id, di.qty, di.avg_cost, d.name AS distributor_name, d.status AS distributor_status,
                    p.sku, p.name AS product_name, p.unit, p.selling_price,
                    ROUND(di.qty * di.avg_cost, 2) AS cost_value,
                    ROUND(di.qty * COALESCE(p.selling_price, 0), 2) AS retail_value,
                    (SELECT COALESCE(SUM(m.qty_change), 0) FROM distributor_inventory_movements m
                      WHERE m.distributor_id = di.distributor_id AND m.product_id = di.product_id AND m.movement_type IN (\'transfer_in\', \'transfer_reversal\')) AS received,
                    (SELECT COALESCE(-SUM(m.qty_change), 0) FROM distributor_inventory_movements m
                      WHERE m.distributor_id = di.distributor_id AND m.product_id = di.product_id AND m.movement_type IN (\'sale\', \'void_return\')) AS sold
               FROM distributor_inventory di
               JOIN distributors d ON d.id = di.distributor_id
               JOIN products p ON p.id = di.product_id
              WHERE ' . implode(' AND ', $where) . '
              ORDER BY d.name, p.name',
            $params
        );
    }

    /**
     * Distributor stock ledger, newest first.
     *
     * @param array<string, string> $f distributor, product, type, from, to
     * @return array<string, mixed>
     */
    public function movements(array $f, int $page = 1, int $perPage = 25): array
    {
        $where = ['m.business_id = ?'];
        $params = [BusinessContext::id()];
        foreach (['distributor' => 'm.distributor_id', 'product' => 'm.product_id'] as $k => $col) {
            if (ctype_digit((string) ($f[$k] ?? ''))) {
                $where[] = "{$col} = ?";
                $params[] = (int) $f[$k];
            }
        }
        if (in_array($f['type'] ?? '', ['transfer_in', 'transfer_reversal', 'sale', 'void_return', 'adjustment_in', 'adjustment_out'], true)) {
            $where[] = 'm.movement_type = ?';
            $params[] = $f['type'];
        }
        [$fromUtc, $toUtc] = $this->bounds($f['from'] ?? null, $f['to'] ?? null);
        if ($fromUtc !== null) {
            $where[] = 'm.created_at >= ?';
            $params[] = $fromUtc;
        }
        if ($toUtc !== null) {
            $where[] = 'm.created_at < ?';
            $params[] = $toUtc;
        }
        $sql = implode(' AND ', $where);
        $total = (int) $this->db->fetchValue("SELECT COUNT(*) FROM distributor_inventory_movements m WHERE {$sql}", $params);
        $perPage = min(100, max(5, $perPage));
        $last = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $last);
        $offset = ($page - 1) * $perPage;
        $rows = $this->db->fetchAll(
            "SELECT m.*, d.name AS distributor_name, p.sku, p.name AS product_name, u.full_name AS created_by_name,
                    so.id AS so_id, so.order_number AS so_number, ds.id AS ds_id, ds.sale_number AS ds_number
               FROM distributor_inventory_movements m
               JOIN distributors d ON d.id = m.distributor_id
               JOIN products p ON p.id = m.product_id
               JOIN users u ON u.id = m.created_by
               LEFT JOIN sales_order_items soi ON m.source_type = 'sales_order_items' AND soi.id = m.source_id
               LEFT JOIN sales_orders so ON so.id = soi.sales_order_id
               LEFT JOIN distributor_sale_items dsi ON m.source_type = 'distributor_sale_items' AND dsi.id = m.source_id
               LEFT JOIN distributor_sales ds ON ds.id = dsi.distributor_sale_id
              WHERE {$sql}
              ORDER BY m.created_at DESC, m.id DESC LIMIT {$perPage} OFFSET {$offset}",
            $params
        );
        return ['data' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $last];
    }

    /**
     * Products a distributor can sell now (held > 0), for the sale form.
     *
     * @return list<array<string, mixed>>
     */
    public function sellable(): array
    {
        return $this->db->fetchAll(
            "SELECT di.distributor_id, di.product_id, di.qty, di.avg_cost, p.sku, p.name, p.unit, p.selling_price
               FROM distributor_inventory di
               JOIN distributors d ON d.id = di.distributor_id
               JOIN products p ON p.id = di.product_id
              WHERE di.business_id = ? AND di.qty > 0 AND d.status = 'active' AND d.distributor_type = 'distributor'
              ORDER BY d.name, p.name",
            [BusinessContext::id()]
        );
    }

    /**
     * Per-distributor performance of downstream sales over a period.
     *
     * @return list<array<string, mixed>>
     */
    public function performance(?string $from, ?string $to, ?int $distributorId = null): array
    {
        [$fromUtc, $toUtc] = $this->bounds($from, $to);
        $cond = "s.status = 'completed'";
        $params = [];
        if ($fromUtc !== null) {
            $cond .= ' AND s.sale_date >= ?';
            $params[] = $fromUtc;
        }
        if ($toUtc !== null) {
            $cond .= ' AND s.sale_date < ?';
            $params[] = $toUtc;
        }
        $dcond = '';
        if ($distributorId !== null) {
            $dcond = ' AND d.id = ?';
        }
        $rows = $this->db->fetchAll(
            "SELECT d.id, d.name,
                    COUNT(s.id) AS sales, COALESCE(SUM(s.total), 0) AS revenue, COALESCE(SUM(s.cost_total), 0) AS cost,
                    COALESCE(SUM(s.gross_profit), 0) AS profit, COALESCE(SUM(s.amount_paid), 0) AS collected,
                    COALESCE(SUM(s.balance_due), 0) AS receivable
               FROM distributors d
               LEFT JOIN distributor_sales s ON s.distributor_id = d.id AND {$cond}
              WHERE d.business_id = " . BusinessContext::id() . " AND d.distributor_type = 'distributor'{$dcond}
              GROUP BY d.id, d.name
              ORDER BY revenue DESC, d.name",
            $distributorId !== null ? array_merge($params, [$distributorId]) : $params
        );
        foreach ($rows as &$r) {
            $r['margin'] = DistributorService::margin((string) $r['profit'], (string) $r['revenue']);
        }
        return $rows;
    }
}
