<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Validator;
use App\Exceptions\ValidationException;
use App\Support\Money;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDOException;

/**
 * Stock-in (purchases) and payments to suppliers.
 *
 * Saving a purchase is one database transaction:
 *   validate → lock supplier and products → save purchase → save lines →
 *   add stock through the ledger (one 'purchase' movement per line) →
 *   update the moving average cost → audit.
 * Any failure rolls everything back. A one-time form key (idempotency_key)
 * makes a double submission return the purchase already saved instead of
 * adding the stock twice.
 *
 * Saved purchases are never edited (database triggers refuse it). A mistake
 * is fixed by reversing the purchase, which takes the stock back out.
 *
 * Supplier payments post an outgoing funds transaction and update the
 * purchase's amount paid and payment status in the same transaction.
 */
final class PurchaseService
{
    public const PAYMENT_METHODS = ['cash' => 'Cash', 'gcash' => 'GCash', 'bank_transfer' => 'Bank transfer', 'cheque' => 'Cheque'];
    public const PAYMENT_LABELS = ['unpaid' => 'Unpaid', 'partial' => 'Partly paid', 'paid' => 'Paid'];
    public const MAX_LINES = 100;
    public const MAX_QTY = 1000000;

    /**
     * @param Closure|null $clock        returns "now" (tests)
     * @param Closure|null $beforeCommit called inside the transaction just before it commits (tests: proves rollback)
     */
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

    /** Today's date in Manila (business dates are local). */
    public function today(): string
    {
        return $this->now()->setTimezone(new DateTimeZone($this->timezone))->format('Y-m-d');
    }

    /** One-time key for the purchase form; a second submit with it saves nothing new. */
    public static function newFormKey(): string
    {
        return bin2hex(random_bytes(32));
    }

    // =================================================================
    // Validation
    // =================================================================

    /**
     * @param array<string, mixed> $input
     * @return array{header: array<string, mixed>, lines: list<array<string, mixed>>, subtotal: int, discount: int, total: int}
     */
    public function validate(array $input): array
    {
        $v = Validator::make($input, [
            'supplier_id' => 'required|integer',
            'purchase_date' => 'required|date',
            'supplier_invoice_no' => 'nullable|string|max:60',
            'remarks' => 'nullable|string|max:500',
            'idempotency_key' => ['required', 'regex:/^[0-9a-f]{64}$/'],
        ], ['supplier_id' => 'Supplier', 'purchase_date' => 'Purchase date', 'supplier_invoice_no' => 'Supplier invoice no.']);
        $errors = $v->errors();
        $d = $v->validated();

        if (isset($errors['idempotency_key'])) {
            unset($errors['idempotency_key']);
            $errors['form'][] = 'This form has expired. Reload the page and enter the purchase again.';
        }

        // Supplier must exist and be active.
        if (!isset($errors['supplier_id'])) {
            $status = $this->db->fetchValue('SELECT status FROM suppliers WHERE id = ?', [(int) $d['supplier_id']]);
            if ($status === null || $status === false) {
                $errors['supplier_id'][] = 'Choose a supplier from the list.';
            } elseif ($status !== 'active') {
                $errors['supplier_id'][] = 'This supplier is inactive. Activate it first or choose another.';
            }
        }

        // Date: not in the future, not absurdly old.
        if (!isset($errors['purchase_date'])) {
            if ($d['purchase_date'] > $this->today()) {
                $errors['purchase_date'][] = 'The purchase date cannot be in the future.';
            } elseif ($d['purchase_date'] < '2000-01-01') {
                $errors['purchase_date'][] = 'Check the purchase date.';
            }
        }

        // Lines
        $raw = is_array($input['items'] ?? null) ? $input['items'] : [];
        $lines = [];
        $seen = [];
        $productIds = [];
        foreach ($raw as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            $row = array_map(static fn ($x) => is_string($x) ? trim($x) : $x, $row);
            if (($row['product_id'] ?? '') === '' && ($row['qty'] ?? '') === '' && ($row['unit_cost'] ?? '') === '' && ($row['discount'] ?? '') === '') {
                continue;   // blank row
            }
            $k = "items.{$i}";
            $pid = (string) ($row['product_id'] ?? '');
            if (!ctype_digit($pid) || (int) $pid === 0) {
                $errors["{$k}.product_id"][] = 'Choose a product.';
            } elseif (isset($seen[$pid])) {
                $errors["{$k}.product_id"][] = 'This product is already listed. Put the whole quantity on one line.';
            } else {
                $seen[$pid] = true;
                $productIds[] = (int) $pid;
            }
            $qty = (string) ($row['qty'] ?? '');
            if (!preg_match('/^\d+$/', $qty) || (int) $qty < 1 || (int) $qty > self::MAX_QTY) {
                $errors["{$k}.qty"][] = 'Enter a whole number from 1 to ' . number_format(self::MAX_QTY) . '.';
            }
            $cost = (string) ($row['unit_cost'] ?? '');
            if (!Money::isValid($cost)) {
                $errors["{$k}.unit_cost"][] = 'Enter the unit cost, e.g. 120.50.';
            }
            $disc = (string) ($row['discount'] ?? '');
            if ($disc !== '' && !Money::isValid($disc)) {
                $errors["{$k}.discount"][] = 'Enter an amount, e.g. 50.00, or leave blank.';
            }
            $line = ['index' => $i, 'product_id' => (int) $pid, 'qty' => (int) $qty];
            if (!isset($errors["{$k}.qty"]) && !isset($errors["{$k}.unit_cost"])) {
                $line['unit_cost'] = Money::toCents($cost);
                $line['discount'] = $disc === '' || !Money::isValid($disc) ? 0 : Money::toCents($disc);
                $gross = $line['qty'] * $line['unit_cost'];
                if ($line['discount'] > $gross) {
                    $errors["{$k}.discount"][] = 'The discount is more than the line amount (' . peso(Money::fromCents($gross)) . ').';
                }
                $line['line_total'] = $gross - $line['discount'];
            }
            $lines[] = $line;
        }
        if (count($lines) === 0) {
            $errors['items'][] = 'Add at least one product.';
        } elseif (count($lines) > self::MAX_LINES) {
            $errors['items'][] = 'A purchase can have at most ' . self::MAX_LINES . ' lines.';
        }

        // Products must exist and not be inactive.
        if ($productIds !== []) {
            $marks = implode(',', array_fill(0, count($productIds), '?'));
            $rows = $this->db->fetchAll("SELECT id, name, status FROM products WHERE id IN ({$marks})", $productIds);
            $byId = array_column($rows, null, 'id');
            foreach ($lines as $line) {
                $p = $byId[$line['product_id']] ?? null;
                $k = "items.{$line['index']}.product_id";
                if ($line['product_id'] === 0 || isset($errors[$k])) {
                    continue;
                }
                if ($p === null) {
                    $errors[$k][] = 'This product does not exist.';
                } elseif ($p['status'] === 'inactive') {
                    $errors[$k][] = $p['name'] . ' is inactive. Reactivate it before receiving stock.';
                }
            }
        }

        $subtotal = array_sum(array_map(static fn ($l) => $l['line_total'] ?? 0, $lines));
        $discRaw = trim((string) ($input['discount'] ?? ''));
        $discount = 0;
        if ($discRaw !== '') {
            if (!Money::isValid($discRaw)) {
                $errors['discount'][] = 'Enter an amount, e.g. 100.00, or leave blank.';
            } else {
                $discount = Money::toCents($discRaw);
                if ($discount > $subtotal) {
                    $errors['discount'][] = 'The discount is more than the subtotal.';
                }
            }
        }

        // Same supplier invoice entered twice (not counting reversed purchases).
        $invoice = isset($d['supplier_invoice_no']) && $d['supplier_invoice_no'] !== '' ? (string) $d['supplier_invoice_no'] : null;
        if ($invoice !== null && !isset($errors['supplier_id'])) {
            $dupe = $this->db->fetchValue(
                "SELECT po_number FROM purchases WHERE supplier_id = ? AND supplier_invoice_no = ? AND status = 'completed' LIMIT 1",
                [(int) $d['supplier_id'], $invoice]
            );
            if ($dupe) {
                $errors['supplier_invoice_no'][] = "This supplier invoice is already recorded as {$dupe}.";
            }
        }

        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }

        return [
            'header' => [
                'supplier_id' => (int) $d['supplier_id'],
                'purchase_date' => (string) $d['purchase_date'],
                'supplier_invoice_no' => $invoice,
                'remarks' => isset($d['remarks']) && $d['remarks'] !== '' ? (string) $d['remarks'] : null,
                'idempotency_key' => (string) $d['idempotency_key'],
            ],
            'lines' => $lines,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'total' => $subtotal - $discount,
        ];
    }

    // =================================================================
    // Create
    // =================================================================

    /**
     * Saves a purchase and adds the stock.
     *
     * @param array<string, mixed> $input
     * @return array{id: int, duplicate: bool}
     */
    public function create(array $input, int $actorId): array
    {
        $key = (string) ($input['idempotency_key'] ?? '');
        if (($existing = $this->byKey($key)) !== null) {
            return ['id' => $existing, 'duplicate' => true];
        }
        $v = $this->validate($input);

        for ($attempt = 1; ; $attempt++) {
            try {
                $id = $this->db->transaction(fn (Database $db): int => $this->save($db, $v, $actorId));
                return ['id' => $id, 'duplicate' => false];
            } catch (PDOException $e) {
                $msg = $e->getMessage();
                if (str_contains($msg, 'uq_purchases_idempotency') && ($existing = $this->byKey($key)) !== null) {
                    return ['id' => $existing, 'duplicate' => true];   // the other submission won the race
                }
                if ((str_contains($msg, 'uq_purchases_business_po_number') || str_contains($msg, 'uq_purchases_po_number')) && $attempt < 5) {
                    continue;   // two purchases took the same number at once: take the next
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
        $id = $this->db->fetchValue('SELECT id FROM purchases WHERE idempotency_key = ?', [$key]);
        return $id ? (int) $id : null;
    }

    /** @param array{header: array<string, mixed>, lines: list<array<string, mixed>>, subtotal: int, discount: int, total: int} $v */
    private function save(Database $db, array $v, int $actorId): int
    {
        $h = $v['header'];
        $supplier = $db->fetch('SELECT id, name, status FROM suppliers WHERE id = ? FOR UPDATE', [$h['supplier_id']]);
        if ($supplier === null || $supplier['status'] !== 'active') {
            throw new DomainException('The supplier was deactivated while you were entering the purchase. Choose another supplier.');
        }

        // Lock the products in id order (same order everywhere avoids deadlocks).
        $ids = array_column($v['lines'], 'product_id');
        sort($ids);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $products = array_column($db->fetchAll(
            "SELECT p.id, p.sku, p.barcode, p.name, p.unit, p.status, p.stock_qty, p.avg_cost, c.name AS category_name
               FROM products p LEFT JOIN product_categories c ON c.id = p.category_id
              WHERE p.id IN ({$marks}) ORDER BY p.id FOR UPDATE", $ids
        ), null, 'id');
        foreach ($ids as $pid) {
            if (!isset($products[$pid]) || $products[$pid]['status'] === 'inactive') {
                throw new DomainException('A product on this purchase was deactivated meanwhile. Check the lines and save again.');
            }
        }

        $nowUtc = $this->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $po = $this->nextPoNumber($db);
        $purchaseId = $db->insert('purchases', [
            'po_number' => $po,
            'supplier_id' => $h['supplier_id'],
            'supplier_invoice_no' => $h['supplier_invoice_no'],
            'purchase_date' => $h['purchase_date'],
            'subtotal' => Money::fromCents($v['subtotal']),
            'discount' => Money::fromCents($v['discount']),
            'total' => Money::fromCents($v['total']),
            'amount_paid' => '0.00',
            'payment_status' => $v['total'] === 0 ? 'paid' : 'unpaid',
            'status' => 'completed',
            'remarks' => $h['remarks'],
            'idempotency_key' => $h['idempotency_key'],
            'created_by' => $actorId,
            'created_at' => $nowUtc,
        ]);

        $summary = [];
        foreach ($v['lines'] as $line) {
            $p = $products[$line['product_id']];
            $itemId = $db->insert('purchase_items', [
                'purchase_id' => $purchaseId,
                'product_id' => $line['product_id'],
                // Product as it was when received (renaming it later never rewrites this document).
                'product_sku' => (string) $p['sku'],
                'product_barcode' => $p['barcode'],
                'product_name' => (string) $p['name'],
                'product_category' => $p['category_name'],
                'product_unit' => $p['unit'],
                'qty' => $line['qty'],
                'unit_cost' => Money::fromCents($line['unit_cost']),
                'discount' => Money::fromCents($line['discount']),
                'line_total' => Money::fromCents($line['line_total']),
                'created_at' => $nowUtc,
            ]);
            $cost = self::effectiveUnitCost($line['line_total'], $line['qty'], $v['subtotal'], $v['total']);
            $db->insert('inventory_movements', [
                'product_id' => $line['product_id'],
                'movement_type' => 'purchase',
                'qty_change' => $line['qty'],
                'unit_cost' => number_format($cost, 4, '.', ''),
                'source_type' => 'purchase_items',
                'source_id' => $itemId,
                'reason' => "Stock-in {$po}",
                'created_by' => $actorId,
                'created_at' => $nowUtc,
            ]);
            $newAvg = InventoryService::weightedAverage((int) $p['stock_qty'], (string) $p['avg_cost'], $line['qty'], $cost);
            $db->execute('UPDATE products SET avg_cost = ? WHERE id = ?', [number_format($newAvg, 4, '.', ''), $line['product_id']]);
            $summary[] = ['product' => $p['sku'] . ' ' . $p['name'], 'qty' => $line['qty'], 'unit_cost' => Money::fromCents($line['unit_cost']),
                'stock_after' => (int) $p['stock_qty'] + $line['qty'], 'avg_cost' => round($newAvg, 4)];
        }

        AuditService::log('purchase.created', 'purchases', $purchaseId, null, [
            'po_number' => $po,
            'supplier' => $supplier['name'],
            'purchase_date' => $h['purchase_date'],
            'supplier_invoice_no' => $h['supplier_invoice_no'],
            'total' => Money::fromCents($v['total']),
            'lines' => $summary,
        ], $db, $actorId);

        if ($this->beforeCommit) {
            ($this->beforeCommit)($purchaseId);
        }
        return $purchaseId;
    }

    /**
     * Cost per unit that goes into the average: the line amount after its own
     * discount, less its share of the whole-purchase discount, divided by qty.
     */
    public static function effectiveUnitCost(int $lineTotalCents, int $qty, int $subtotalCents, int $totalCents): float
    {
        if ($qty <= 0 || $subtotalCents <= 0) {
            return 0.0;
        }
        // line x (total / subtotal) / qty, in 1/10,000 pesos: cents x 100 = units4. Exact integers.
        $num = $lineTotalCents * $totalCents * 100;
        if (!is_int($num)) {
            // Beyond 64-bit integers (purchases of many millions): float, still to 4 decimals.
            return round($lineTotalCents * ($totalCents / $subtotalCents) / $qty / 100, 4);
        }
        return Money::divRound($num, $subtotalCents * $qty) / 10000;
    }

    /** PO-YYYYMMDD-0001, numbered per Manila day of entry. */
    private function nextPoNumber(Database $db): string
    {
        $setting = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) SettingsService::get('sales.purchase_prefix', 'PO'))) ?: 'PO';
        $prefix = $setting . '-' . str_replace('-', '', $this->today()) . '-';
        $last = $db->fetchValue('SELECT po_number FROM purchases WHERE po_number LIKE ? ORDER BY CHAR_LENGTH(po_number) DESC, po_number DESC LIMIT 1 FOR UPDATE', [$prefix . '%']);
        $n = $last ? (int) substr((string) $last, strlen($prefix)) + 1 : 1;
        return $prefix . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    }

    // =================================================================
    // Reverse
    // =================================================================

    /** Takes the purchase's stock back out and marks it reversed. */
    public function reverse(int $id, string $reason, int $actorId): void
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw new ValidationException(['reversal_reason' => ['Give a reason of 5 to 500 characters, e.g. "Entered twice".']], ['reversal_reason' => $reason]);
        }
        $this->db->transaction(function (Database $db) use ($id, $reason, $actorId): void {
            $p = $db->fetch('SELECT * FROM purchases WHERE id = ? FOR UPDATE', [$id]) ?? throw new DomainException('Purchase not found.');
            if ($p['status'] === 'reversed') {
                throw new DomainException('This purchase was already reversed.');
            }
            $paid = (int) $db->fetchValue("SELECT COUNT(*) FROM supplier_payments WHERE purchase_id = ? AND status = 'posted'", [$id]);
            if ($paid > 0) {
                throw new DomainException('This purchase has supplier payments recorded. Finance must reverse those payments before the purchase can be reversed.');
            }
            $lines = $db->fetchAll(
                "SELECT i.id, i.product_id, i.qty, i.product_sku AS sku, i.product_name AS name, p.stock_qty, p.avg_cost,
                        (SELECT m.unit_cost FROM inventory_movements m WHERE m.source_type = 'purchase_items' AND m.source_id = i.id AND m.movement_type = 'purchase' LIMIT 1) AS moved_cost
                   FROM purchase_items i JOIN products p ON p.id = i.product_id
                  WHERE i.purchase_id = ? ORDER BY p.id FOR UPDATE",
                [$id]
            );
            $short = [];
            foreach ($lines as $l) {
                if ((int) $l['stock_qty'] < (int) $l['qty']) {
                    $short[] = "{$l['name']} (received {$l['qty']}, only {$l['stock_qty']} left)";
                }
            }
            if ($short !== []) {
                throw new DomainException('Cannot reverse: some of the stock has already been sold or removed: ' . implode('; ', $short) . '. Record a stock adjustment instead.');
            }
            $nowUtc = $this->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            foreach ($lines as $l) {
                $cost = (float) ($l['moved_cost'] ?? 0);
                $db->insert('inventory_movements', [
                    'product_id' => (int) $l['product_id'],
                    'movement_type' => 'purchase_reversal',
                    'qty_change' => -(int) $l['qty'],
                    'unit_cost' => number_format($cost, 4, '.', ''),
                    'source_type' => 'purchase_items',
                    'source_id' => (int) $l['id'],
                    'reason' => mb_substr("Reversal of {$p['po_number']}: {$reason}", 0, 255),
                    'created_by' => $actorId,
                    'created_at' => $nowUtc,
                ]);
                $avg = self::averageAfterRemoval((int) $l['stock_qty'], (string) $l['avg_cost'], (int) $l['qty'], (string) ($l['moved_cost'] ?? '0'));
                $db->execute('UPDATE products SET avg_cost = ? WHERE id = ?', [number_format($avg, 4, '.', ''), (int) $l['product_id']]);
            }
            $db->execute(
                "UPDATE purchases SET status = 'reversed', reversed_by = ?, reversed_at = ?, reversal_reason = ? WHERE id = ?",
                [$actorId, $nowUtc, $reason, $id]
            );
            AuditService::log('purchase.reversed', 'purchases', $id, ['status' => 'completed'], [
                'status' => 'reversed', 'po_number' => $p['po_number'], 'reason' => $reason,
                'lines' => array_map(static fn ($l) => ['product' => $l['sku'] . ' ' . $l['name'], 'qty' => -(int) $l['qty']], $lines),
            ], $db, $actorId);
        });
    }

    /** Average cost after taking units out at the cost they came in at. */
    public static function averageAfterRemoval(int $stock, float|string $avg, int $qty, float|string $unitCost): float
    {
        $avg4 = Money::toUnits4($avg);
        $remaining = $stock - $qty;
        if ($remaining <= 0) {
            return $avg4 / 10000;   // nothing left: keep the last known average
        }
        return max(0, Money::divRound($stock * $avg4 - $qty * Money::toUnits4($unitCost), $remaining)) / 10000;
    }

    // =================================================================
    // Supplier payments
    // =================================================================

    /** @param array<string, mixed> $input */
    public function recordPayment(int $purchaseId, array $input, int $actorId): int
    {
        $v = Validator::make($input, [
            'financial_account_id' => 'required|integer',
            'payment_method' => 'required|in:' . implode(',', array_keys(self::PAYMENT_METHODS)),
            'payment_date' => 'required|date',
            'reference_no' => 'nullable|string|max:60',
            'remarks' => 'nullable|string|max:255',
        ], ['financial_account_id' => 'Paid from', 'payment_method' => 'Method', 'payment_date' => 'Payment date', 'reference_no' => 'Reference no.']);
        $errors = $v->errors();
        $d = $v->validated();
        $amountRaw = trim((string) ($input['amount'] ?? ''));
        if (!Money::isValid($amountRaw) || Money::toCents($amountRaw) <= 0) {
            $errors['amount'][] = 'Enter the amount paid, e.g. 5000.00.';
        }
        if (!isset($errors['financial_account_id'])) {
            $active = $this->db->fetchValue('SELECT is_active FROM financial_accounts WHERE id = ?', [(int) $d['financial_account_id']]);
            if ((string) $active !== '1') {
                $errors['financial_account_id'][] = 'Choose an active account.';
            }
        }
        if (!isset($errors['payment_date']) && $d['payment_date'] > $this->today()) {
            $errors['payment_date'][] = 'The payment date cannot be in the future.';
        }
        if (in_array($d['payment_method'] ?? '', ['gcash', 'bank_transfer', 'cheque'], true) && trim((string) ($d['reference_no'] ?? '')) === '') {
            $errors['reference_no'][] = 'A reference number is required for GCash, bank transfer and cheque payments.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        $amount = Money::toCents($amountRaw);

        return $this->db->transaction(function (Database $db) use ($purchaseId, $d, $amount, $actorId, $input): int {
            $p = $db->fetch('SELECT p.*, s.name AS supplier_name FROM purchases p JOIN suppliers s ON s.id = p.supplier_id WHERE p.id = ? FOR UPDATE', [$purchaseId])
                ?? throw new DomainException('Purchase not found.');
            if ($p['status'] !== 'completed') {
                throw new DomainException('Payments cannot be recorded on a reversed purchase.');
            }
            if ($d['payment_date'] < $p['purchase_date']) {
                throw new ValidationException(['payment_date' => ['The payment date cannot be before the purchase date (' . $p['purchase_date'] . ').']], $input);
            }
            $total = Money::toCents((string) $p['total']);
            $paid = Money::toCents((string) $p['amount_paid']);
            $balance = $total - $paid;
            if ($balance <= 0) {
                throw new DomainException('This purchase is already fully paid.');
            }
            if ($amount > $balance) {
                throw new ValidationException(['amount' => ['That is more than the ' . peso(Money::fromCents($balance)) . ' still owed on this purchase.']], $input);
            }
            FinanceService::assertCanPayOut($db, (int) $d['financial_account_id'], $amount);
            $nowUtc = $this->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $ref = trim((string) ($d['reference_no'] ?? '')) ?: null;
            $paymentId = $db->insert('supplier_payments', [
                'supplier_id' => (int) $p['supplier_id'],
                'purchase_id' => $purchaseId,
                'financial_account_id' => (int) $d['financial_account_id'],
                'payment_date' => $d['payment_date'],
                'amount' => Money::fromCents($amount),
                'payment_method' => $d['payment_method'],
                'reference_no' => $ref,
                'remarks' => trim((string) ($d['remarks'] ?? '')) ?: null,
                'created_by' => $actorId,
                'created_at' => $nowUtc,
            ]);
            $db->insert('funds_transactions', [
                'financial_account_id' => (int) $d['financial_account_id'],
                'txn_date' => $d['payment_date'],
                'direction' => 'out',
                'amount' => Money::fromCents($amount),
                'txn_type' => 'supplier_payment',
                'source_type' => 'supplier_payments',
                'source_id' => $paymentId,
                'reference_no' => $ref,
                'description' => mb_substr("Payment to {$p['supplier_name']} for {$p['po_number']}", 0, 255),
                'created_by' => $actorId,
                'created_at' => $nowUtc,
            ]);
            $newPaid = $paid + $amount;
            $status = self::paymentStatus($total, $newPaid);
            $db->execute('UPDATE purchases SET amount_paid = ?, payment_status = ? WHERE id = ?', [Money::fromCents($newPaid), $status, $purchaseId]);
            AuditService::log('supplier_payment.posted', 'supplier_payments', $paymentId, null, [
                'po_number' => $p['po_number'], 'amount' => Money::fromCents($amount), 'method' => $d['payment_method'],
                'payment_date' => $d['payment_date'], 'reference_no' => $ref,
                'purchase_paid' => Money::fromCents($newPaid), 'payment_status' => $status,
            ], $db, $actorId);
            return $paymentId;
        });
    }

    public function reversePayment(int $purchaseId, int $paymentId, string $reason, int $actorId): void
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw new ValidationException(['reversal_reason' => ['Give a reason of 5 to 500 characters.']], ['reversal_reason' => $reason]);
        }
        $this->db->transaction(function (Database $db) use ($purchaseId, $paymentId, $reason, $actorId): void {
            $p = $db->fetch('SELECT * FROM purchases WHERE id = ? FOR UPDATE', [$purchaseId]) ?? throw new DomainException('Purchase not found.');
            $pay = $db->fetch('SELECT * FROM supplier_payments WHERE id = ? AND purchase_id = ? FOR UPDATE', [$paymentId, $purchaseId])
                ?? throw new DomainException('Payment not found on this purchase.');
            if ($pay['status'] !== 'posted') {
                throw new DomainException('This payment was already reversed.');
            }
            $txn = $db->fetch(
                "SELECT id, financial_account_id, amount FROM funds_transactions WHERE source_type = 'supplier_payments' AND source_id = ? AND txn_type = 'supplier_payment' FOR UPDATE",
                [$paymentId]
            ) ?? throw new DomainException('The funds entry for this payment is missing. Contact the Administrator.');
            $nowUtc = $this->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $db->insert('funds_transactions', [
                'financial_account_id' => (int) $txn['financial_account_id'],
                'txn_date' => $this->today(),
                'direction' => 'in',
                'amount' => $txn['amount'],
                'txn_type' => 'reversal',
                'source_type' => 'supplier_payments',
                'source_id' => $paymentId,
                'reference_no' => $pay['reference_no'],
                'description' => mb_substr("Reversal of payment for {$p['po_number']}: {$reason}", 0, 255),
                'reverses_id' => (int) $txn['id'],
                'created_by' => $actorId,
                'created_at' => $nowUtc,
            ]);
            $db->execute(
                "UPDATE supplier_payments SET status = 'reversed', reversed_by = ?, reversed_at = ?, reversal_reason = ? WHERE id = ?",
                [$actorId, $nowUtc, $reason, $paymentId]
            );
            $total = Money::toCents((string) $p['total']);
            $newPaid = Money::toCents((string) $p['amount_paid']) - Money::toCents((string) $pay['amount']);
            $status = self::paymentStatus($total, $newPaid);
            $db->execute('UPDATE purchases SET amount_paid = ?, payment_status = ? WHERE id = ?', [Money::fromCents($newPaid), $status, $purchaseId]);
            AuditService::log('supplier_payment.reversed', 'supplier_payments', $paymentId, ['status' => 'posted'], [
                'status' => 'reversed', 'po_number' => $p['po_number'], 'amount' => $pay['amount'], 'reason' => $reason,
                'purchase_paid' => Money::fromCents($newPaid), 'payment_status' => $status,
            ], $db, $actorId);
        });
    }

    public static function paymentStatus(int $totalCents, int $paidCents): string
    {
        if ($paidCents <= 0) {
            return $totalCents === 0 ? 'paid' : 'unpaid';
        }
        return $paidCents >= $totalCents ? 'paid' : 'partial';
    }

    // =================================================================
    // Reading
    // =================================================================

    /**
     * @param array<string, string> $f q, supplier, status, payment, from, to
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int, last_page: int, totals: array<string, mixed>}
     */
    public function search(array $f, int $page = 1, int $perPage = 20): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (($f['q'] ?? '') !== '') {
            $where[] = '(p.po_number LIKE ? OR p.supplier_invoice_no LIKE ? OR s.name LIKE ?)';
            $like = '%' . addcslashes($f['q'], '%_\\') . '%';
            array_push($params, $like, $like, $like);
        }
        if (ctype_digit((string) ($f['supplier'] ?? ''))) {
            $where[] = 'p.supplier_id = ?';
            $params[] = (int) $f['supplier'];
        }
        if (in_array($f['status'] ?? '', ['completed', 'reversed'], true)) {
            $where[] = 'p.status = ?';
            $params[] = $f['status'];
        }
        if (array_key_exists($f['payment'] ?? '', self::PAYMENT_LABELS)) {
            $where[] = "p.payment_status = ? AND p.status = 'completed'";
            $params[] = $f['payment'];
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($f[$k] ?? ''))) {
                $where[] = "p.purchase_date {$op} ?";
                $params[] = $f[$k];
            }
        }
        $w = implode(' AND ', $where);
        $totals = $this->db->fetch(
            "SELECT COUNT(*) AS purchases,
                    COALESCE(SUM(CASE WHEN p.status = 'completed' THEN p.total END), 0) AS amount,
                    COALESCE(SUM(CASE WHEN p.status = 'completed' THEN p.total - p.amount_paid END), 0) AS balance
               FROM purchases p JOIN suppliers s ON s.id = p.supplier_id WHERE {$w}",
            $params
        ) ?? [];
        $total = (int) ($totals['purchases'] ?? 0);
        $perPage = min(100, max(5, $perPage));
        $last = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $last);
        $offset = ($page - 1) * $perPage;
        $rows = $this->db->fetchAll(
            "SELECT p.id, p.po_number, p.purchase_date, p.supplier_invoice_no, p.total, p.amount_paid, p.payment_status, p.status,
                    s.id AS supplier_id, s.name AS supplier_name, u.full_name AS created_by_name,
                    (SELECT COUNT(*) FROM purchase_items i WHERE i.purchase_id = p.id) AS line_count,
                    (SELECT COALESCE(SUM(i.qty), 0) FROM purchase_items i WHERE i.purchase_id = p.id) AS units
               FROM purchases p
               JOIN suppliers s ON s.id = p.supplier_id
               JOIN users u ON u.id = p.created_by
              WHERE {$w}
              ORDER BY p.purchase_date DESC, p.id DESC
              LIMIT {$perPage} OFFSET {$offset}",
            $params
        );
        return ['data' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $last, 'totals' => $totals];
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetch(
            "SELECT p.*, s.name AS supplier_name, s.contact_person AS supplier_contact, s.phone AS supplier_phone, s.address AS supplier_address,
                    cu.full_name AS created_by_name, ru.full_name AS reversed_by_name
               FROM purchases p
               JOIN suppliers s ON s.id = p.supplier_id
               JOIN users cu ON cu.id = p.created_by
               LEFT JOIN users ru ON ru.id = p.reversed_by
              WHERE p.id = ?",
            [$id]
        );
    }

    /** @return list<array<string, mixed>> */
    public function items(int $purchaseId): array
    {
        return $this->db->fetchAll(
            "SELECT i.*, i.product_sku AS sku, i.product_unit AS unit, p.name AS current_product_name,
                    (SELECT m.unit_cost FROM inventory_movements m WHERE m.source_type = 'purchase_items' AND m.source_id = i.id AND m.movement_type = 'purchase' LIMIT 1) AS effective_cost
               FROM purchase_items i JOIN products p ON p.id = i.product_id
              WHERE i.purchase_id = ? ORDER BY i.id",
            [$purchaseId]
        );
    }

    /** @return list<array<string, mixed>> */
    public function payments(int $purchaseId): array
    {
        return $this->db->fetchAll(
            "SELECT sp.*, a.name AS account_name, u.full_name AS created_by_name, ru.full_name AS reversed_by_name
               FROM supplier_payments sp
               JOIN financial_accounts a ON a.id = sp.financial_account_id
               JOIN users u ON u.id = sp.created_by
               LEFT JOIN users ru ON ru.id = sp.reversed_by
              WHERE sp.purchase_id = ? ORDER BY sp.id",
            [$purchaseId]
        );
    }

    /** @return array{purchases: int, amount: string, paid: string, deposits: string, balance: string, recent: list<array<string, mixed>>} */
    public function supplierSummary(int $supplierId): array
    {
        $t = $this->db->fetch(
            "SELECT COUNT(*) AS purchases, COALESCE(SUM(total), 0) AS amount, COALESCE(SUM(amount_paid), 0) AS paid
               FROM purchases WHERE supplier_id = ? AND status = 'completed'",
            [$supplierId]
        ) ?? [];
        $recent = $this->db->fetchAll(
            "SELECT p.id, p.po_number, p.purchase_date, p.supplier_invoice_no, p.total, p.amount_paid, p.payment_status, p.status,
                    (SELECT COALESCE(SUM(i.qty), 0) FROM purchase_items i WHERE i.purchase_id = p.id) AS units
               FROM purchases p WHERE p.supplier_id = ? ORDER BY p.purchase_date DESC, p.id DESC LIMIT 10",
            [$supplierId]
        );
        $amount = Money::toCents((string) ($t['amount'] ?? '0'));
        $paid = Money::toCents((string) ($t['paid'] ?? '0'));
        // Deposits not tied to one purchase (workbook "BALANCE TO SUPPLIER") also reduce what is owed.
        $deposits = Money::toCents((string) $this->db->fetchValue(
            "SELECT COALESCE(SUM(amount), 0) FROM supplier_payments WHERE supplier_id = ? AND purchase_id IS NULL AND status = 'posted'", [$supplierId]
        ));
        return ['purchases' => (int) ($t['purchases'] ?? 0), 'amount' => Money::fromCents($amount), 'paid' => Money::fromCents($paid),
            'deposits' => Money::fromCents($deposits), 'balance' => Money::fromCents($amount - $paid - $deposits), 'recent' => $recent];
    }

    /** Products that can be received (draft or active). @return list<array<string, mixed>> */
    public function productOptions(): array
    {
        return $this->db->fetchAll(
            "SELECT id, sku, name, unit, status, stock_qty, cost_price, avg_cost FROM products WHERE status <> 'inactive' ORDER BY name"
        );
    }

    /** @return list<array<string, mixed>> */
    public function accountOptions(): array
    {
        return $this->db->fetchAll('SELECT id, name, account_type FROM financial_accounts WHERE is_active = 1 ORDER BY name');
    }
}
