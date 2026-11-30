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

/**
 * Distributors: records, balances, payments on account and profit.
 *
 * PROFIT (Q2) is always read from the frozen sale lines, never recomputed:
 *   sales        = Σ order total            (after line and order discounts)
 *   cost         = Σ line_cost              (qty × average cost AT THE TIME of the sale)
 *   gross profit = Σ line_profit − Σ order_discount  = sales − cost
 *   margin       = gross profit ÷ sales
 * Voided sales are excluded. Changing a product's cost later changes nothing here.
 *
 * BALANCE (workbook style) = Σ completed sale totals − Σ posted payments
 * (payments on a sale and payments on account). Below zero = credit on account.
 */
final class DistributorService
{
    public const FIELDS = ['name', 'distributor_type', 'contact_person', 'phone', 'email', 'address', 'credit_allowed', 'notes'];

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

    // =================================================================
    // Records (distributors.manage: Owner, Admin)
    // =================================================================

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function validate(array $input, ?int $ignoreId = null): array
    {
        $v = Validator::make($input, [
            'name' => 'required|string|min:2|max:150',
            'distributor_type' => 'required|in:distributor,direct',
            'contact_person' => 'nullable|string|max:120',
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+()\s.-]{6,30}$/'],
            'email' => 'nullable|email|max:190',
            'address' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:2000',
        ], ['name' => 'Distributor name', 'distributor_type' => 'Type', 'contact_person' => 'Contact person']);
        $errors = $v->errors();
        $d = $v->validated();
        if (!isset($errors['name'])) {
            $dupe = $this->db->fetchValue('SELECT COUNT(*) FROM distributors WHERE name = ?' . ($ignoreId ? ' AND id <> ?' : ''),
                $ignoreId ? [trim((string) $d['name']), $ignoreId] : [trim((string) $d['name'])]);
            if ((int) $dupe > 0) {
                $errors['name'][] = 'A distributor with this name already exists.';
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        $clean = [];
        foreach (self::FIELDS as $f) {
            if ($f === 'credit_allowed') {
                $clean[$f] = in_array($input['credit_allowed'] ?? '0', ['1', 1, true, 'on'], true) ? 1 : 0;
                continue;
            }
            $val = isset($d[$f]) ? trim((string) $d[$f]) : '';
            $clean[$f] = $val === '' ? null : $val;
        }
        if ($clean['email'] !== null) {
            $clean['email'] = strtolower($clean['email']);
        }
        return $clean;
    }

    /** @param array<string, mixed> $input */
    public function create(array $input, int $actorId): int
    {
        $data = $this->validate($input);
        return $this->db->transaction(function (Database $db) use ($data, $actorId): int {
            $id = $db->insert('distributors', $data + ['status' => 'active', 'created_by' => $actorId]);
            AuditService::log('distributor.created', 'distributors', $id, null, $data, $db, $actorId);
            return $id;
        });
    }

    /** @param array<string, mixed> $input @return list<string> changed fields */
    public function update(int $id, array $input, int $actorId): array
    {
        $data = $this->validate($input, $id);
        return $this->db->transaction(function (Database $db) use ($id, $data, $actorId): array {
            $before = $db->fetch('SELECT * FROM distributors WHERE id = ? FOR UPDATE', [$id]) ?? throw new DomainException('Distributor not found.');
            [$old, $new] = AuditService::diff(array_intersect_key($before, $data), $data);
            if ($new === []) {
                return [];
            }
            $sets = implode(', ', array_map(static fn ($c) => "`{$c}` = :{$c}", array_keys($new)));
            $db->execute("UPDATE distributors SET {$sets} WHERE id = :id", $new + ['id' => $id]);
            AuditService::log('distributor.updated', 'distributors', $id, $old, $new, $db, $actorId);
            return array_keys($new);
        });
    }

    public function setStatus(int $id, string $status, int $actorId): void
    {
        if (!in_array($status, ['active', 'inactive'], true)) {
            throw new DomainException('Unknown status.');
        }
        $this->db->transaction(function (Database $db) use ($id, $status, $actorId): void {
            $row = $db->fetch('SELECT status FROM distributors WHERE id = ? FOR UPDATE', [$id]) ?? throw new DomainException('Distributor not found.');
            if ($row['status'] === $status) {
                return;
            }
            $db->execute('UPDATE distributors SET status = ? WHERE id = ?', [$status, $id]);
            AuditService::log('distributor.status_changed', 'distributors', $id, ['status' => $row['status']], ['status' => $status], $db, $actorId);
        });
    }

    // =================================================================
    // Reading: list, one distributor, balances and profit
    // =================================================================

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetch(
            'SELECT d.*, u.full_name AS created_by_name FROM distributors d LEFT JOIN users u ON u.id = d.created_by WHERE d.id = ?', [$id]
        );
    }

    /** UTC bounds for Manila dates (inclusive "to"). @return array{0: ?string, 1: ?string} */
    public function bounds(?string $from, ?string $to): array
    {
        $tz = new DateTimeZone($this->timezone);
        $utc = new DateTimeZone('UTC');
        $out = [null, null];
        foreach ([$from, $to] as $i => $date) {
            if ($date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && ($d = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz)) !== false) {
                $out[$i] = ($i === 1 ? $d->modify('+1 day') : $d)->setTimezone($utc)->format('Y-m-d H:i:s');
            }
        }
        return $out;
    }

    /**
     * Sales, cost, profit and margin per distributor for a period (all time when
     * no dates), plus all-time balance. Includes a walk-in row so the totals
     * match the whole business.
     *
     * @param array<string, string> $f q, status, type, from, to
     * @return array{rows: list<array<string, mixed>>, walk_in: array<string, mixed>, totals: array<string, mixed>}
     */
    public function overview(array $f): array
    {
        [$fromUtc, $toUtc] = $this->bounds($f['from'] ?? null, $f['to'] ?? null);
        $period = '';
        $pp = [];
        if ($fromUtc) {
            $period .= ' AND o.order_date >= ?';
            $pp[] = $fromUtc;
        }
        if ($toUtc) {
            $period .= ' AND o.order_date < ?';
            $pp[] = $toUtc;
        }
        $where = ['1 = 1'];
        $wp = [];
        if (($f['q'] ?? '') !== '') {
            $where[] = '(d.name LIKE ? OR d.contact_person LIKE ? OR d.phone LIKE ?)';
            $like = '%' . addcslashes($f['q'], '%_\\') . '%';
            array_push($wp, $like, $like, $like);
        }
        $where[] = in_array($f['status'] ?? '', ['active', 'inactive'], true) ? 'd.status = ?' : "d.status = 'active'";
        if (in_array($f['status'] ?? '', ['active', 'inactive'], true)) {
            $wp[] = $f['status'];
        }
        if (in_array($f['type'] ?? '', ['distributor', 'direct'], true)) {
            $where[] = 'd.distributor_type = ?';
            $wp[] = $f['type'];
        }
        $w = implode(' AND ', $where);

        $rows = $this->db->fetchAll(
            "SELECT d.id, d.name, d.distributor_type, d.contact_person, d.phone, d.credit_allowed, d.status,
                    COALESCE(s.orders, 0) AS orders, COALESCE(s.units, 0) AS units, COALESCE(s.sales, 0) AS sales,
                    COALESCE(s.cost, 0) AS cost, COALESCE(s.profit, 0) AS profit, s.last_sale,
                    COALESCE(b.billed, 0) - COALESCE(b.paid, 0) AS balance
               FROM distributors d
               LEFT JOIN (
                    SELECT o.distributor_id, COUNT(*) AS orders, SUM(o.total) AS sales, MAX(o.order_date) AS last_sale,
                           SUM(x.units) AS units, SUM(x.cost) AS cost, SUM(x.profit) - SUM(o.order_discount) AS profit
                      FROM sales_orders o
                      JOIN (SELECT sales_order_id, SUM(qty) AS units, SUM(line_cost) AS cost, SUM(line_profit) AS profit
                              FROM sales_order_items GROUP BY sales_order_id) x ON x.sales_order_id = o.id
                     WHERE o.status = 'completed' AND o.distributor_id IS NOT NULL {$period}
                     GROUP BY o.distributor_id
               ) s ON s.distributor_id = d.id
               LEFT JOIN (
                    SELECT dd.id AS distributor_id,
                           (SELECT COALESCE(SUM(o.total), 0) FROM sales_orders o WHERE o.distributor_id = dd.id AND o.status = 'completed') AS billed,
                           (SELECT COALESCE(SUM(p.amount), 0) FROM payments p LEFT JOIN sales_orders po ON po.id = p.sales_order_id
                             WHERE p.status = 'posted' AND (p.distributor_id = dd.id OR po.distributor_id = dd.id)) AS paid
                      FROM distributors dd
               ) b ON b.distributor_id = d.id
              WHERE {$w}
              ORDER BY d.distributor_type DESC, d.name",
            array_merge($pp, $wp)
        );
        foreach ($rows as &$r) {
            $r['margin'] = self::margin((string) $r['profit'], (string) $r['sales']);
        }
        unset($r);

        $walk = $this->db->fetch(
            "SELECT COUNT(*) AS orders, COALESCE(SUM(o.total), 0) AS sales,
                    COALESCE(SUM(x.units), 0) AS units, COALESCE(SUM(x.cost), 0) AS cost,
                    COALESCE(SUM(x.profit) - SUM(o.order_discount), 0) AS profit
               FROM sales_orders o
               JOIN (SELECT sales_order_id, SUM(qty) AS units, SUM(line_cost) AS cost, SUM(line_profit) AS profit
                       FROM sales_order_items GROUP BY sales_order_id) x ON x.sales_order_id = o.id
              WHERE o.status = 'completed' AND o.customer_type = 'walk_in' {$period}",
            $pp
        ) ?? [];
        $walk['margin'] = self::margin((string) $walk['profit'], (string) $walk['sales']);

        $sum = static fn (string $k): int => array_sum(array_map(static fn ($r) => Money::toCents((string) $r[$k]), $rows));
        $sales = $sum('sales') + Money::toCents((string) $walk['sales']);
        $cost = $sum('cost') + Money::toCents((string) $walk['cost']);
        $profit = $sum('profit') + Money::toCents((string) $walk['profit']);
        $totals = [
            'sales' => Money::fromCents($sales), 'cost' => Money::fromCents($cost), 'profit' => Money::fromCents($profit),
            'margin' => self::margin(Money::fromCents($profit), Money::fromCents($sales)),
            'receivable' => Money::fromCents(array_sum(array_map(static fn ($r) => max(0, Money::toCents((string) $r['balance'])), $rows))),
        ];
        return ['rows' => $rows, 'walk_in' => $walk, 'totals' => $totals];
    }

    /** Margin % (gross profit ÷ sales), or null when there are no sales. */
    public static function margin(string $profit, string $sales): ?float
    {
        $s = Money::toCents($sales);
        return $s === 0 ? null : round(Money::toCents($profit) / $s * 100, 1);
    }

    /** @return array<string, mixed> sales, cost, profit, margin, orders, units, discounts for a period; balance and credit all-time */
    public function summary(int $id, ?string $from = null, ?string $to = null): array
    {
        [$fromUtc, $toUtc] = $this->bounds($from, $to);
        $sql = "SELECT COUNT(*) AS orders, COALESCE(SUM(o.total), 0) AS sales, COALESCE(SUM(o.order_discount), 0) AS order_discounts,
                       COALESCE(SUM(x.units), 0) AS units, COALESCE(SUM(x.cost), 0) AS cost, COALESCE(SUM(x.profit), 0) AS line_profit,
                       COALESCE(SUM(x.gross), 0) AS gross, COALESCE(SUM(x.line_disc), 0) AS line_discounts
                  FROM sales_orders o
                  JOIN (SELECT sales_order_id, SUM(qty) AS units, SUM(line_cost) AS cost, SUM(line_profit) AS profit,
                               SUM(qty * unit_price) AS gross, SUM(discount) AS line_disc
                          FROM sales_order_items GROUP BY sales_order_id) x ON x.sales_order_id = o.id
                 WHERE o.status = 'completed' AND o.distributor_id = ?";
        $params = [$id];
        if ($fromUtc) {
            $sql .= ' AND o.order_date >= ?';
            $params[] = $fromUtc;
        }
        if ($toUtc) {
            $sql .= ' AND o.order_date < ?';
            $params[] = $toUtc;
        }
        $s = $this->db->fetch($sql, $params) ?? [];
        $profit = Money::toCents((string) $s['line_profit']) - Money::toCents((string) $s['order_discounts']);
        $s['profit'] = Money::fromCents($profit);
        $s['margin'] = self::margin($s['profit'], (string) $s['sales']);
        $s['balance'] = $this->balance($id);
        $s['open_orders'] = (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM sales_orders WHERE distributor_id = ? AND status = 'completed' AND payment_status <> 'paid'", [$id]
        );
        $s['unapplied'] = (string) $this->db->fetchValue(
            "SELECT COALESCE(SUM(amount), 0) FROM payments WHERE distributor_id = ? AND sales_order_id IS NULL AND status = 'posted'", [$id]
        );
        return $s;
    }

    /** All-time balance: completed sales − posted payments (negative = credit). */
    public function balance(int $id): string
    {
        $billed = (string) $this->db->fetchValue("SELECT COALESCE(SUM(total), 0) FROM sales_orders WHERE distributor_id = ? AND status = 'completed'", [$id]);
        $paid = (string) $this->db->fetchValue(
            "SELECT COALESCE(SUM(p.amount), 0) FROM payments p LEFT JOIN sales_orders o ON o.id = p.sales_order_id
              WHERE p.status = 'posted' AND (p.distributor_id = ? OR o.distributor_id = ?)", [$id, $id]
        );
        return Money::fromCents(Money::toCents($billed) - Money::toCents($paid));
    }

    /**
     * Profit per product for one distributor, from the frozen sale lines.
     * Order-level discounts can't be split by product; they are returned
     * separately so the table adds up to the summary.
     *
     * @return list<array<string, mixed>>
     */
    public function products(int $id, ?string $from = null, ?string $to = null): array
    {
        [$fromUtc, $toUtc] = $this->bounds($from, $to);
        $sql = "SELECT p.id, p.sku, p.name, p.unit, SUM(i.qty) AS qty,
                       SUM(i.qty * i.unit_price) AS gross, SUM(i.discount) AS discounts, SUM(i.line_total) AS sales,
                       SUM(i.line_cost) AS cost, SUM(i.line_profit) AS profit,
                       MIN(i.unit_price) AS min_price, MAX(i.unit_price) AS max_price,
                       SUM(i.line_cost) / SUM(i.qty) AS avg_unit_cost, SUM(i.line_total) / SUM(i.qty) AS avg_unit_price
                  FROM sales_order_items i
                  JOIN sales_orders o ON o.id = i.sales_order_id
                  JOIN products p ON p.id = i.product_id
                 WHERE o.status = 'completed' AND o.distributor_id = ?";
        $params = [$id];
        if ($fromUtc) {
            $sql .= ' AND o.order_date >= ?';
            $params[] = $fromUtc;
        }
        if ($toUtc) {
            $sql .= ' AND o.order_date < ?';
            $params[] = $toUtc;
        }
        $rows = $this->db->fetchAll($sql . ' GROUP BY p.id, p.sku, p.name, p.unit ORDER BY profit DESC, p.name', $params);
        foreach ($rows as &$r) {
            $r['margin'] = self::margin((string) $r['profit'], (string) $r['sales']);
        }
        unset($r);
        return $rows;
    }

    /**
     * Transaction history as a running account: sales add to the balance,
     * payments reduce it. Voided sales and reversed payments are listed but
     * count as zero. With a "from" date, the balance before it is carried in.
     *
     * @return array{opening: string, rows: list<array<string, mixed>>, closing: string}
     */
    public function ledger(int $id, ?string $from = null, ?string $to = null): array
    {
        [$fromUtc, $toUtc] = $this->bounds($from, $to);
        $entries = $this->db->fetchAll(
            "SELECT 'sale' AS kind, o.id AS ref_id, o.order_number AS reference, o.order_date AS at, o.total AS amount,
                    o.status AS state, o.payment_status, NULL AS method, NULL AS account, NULL AS sale_id, NULL AS sale_number, u.full_name AS by_name,
                    o.id AS group_id, 0 AS group_rank
               FROM sales_orders o JOIN users u ON u.id = o.created_by
              WHERE o.distributor_id = ?
             UNION ALL
             SELECT 'payment', p.id, p.reference_no, p.payment_date, p.amount, p.status, NULL, p.payment_method, a.name,
                    p.sales_order_id, so.order_number, u.full_name,
                    COALESCE(p.sales_order_id, 4294967295), 1
               FROM payments p
               LEFT JOIN sales_orders so ON so.id = p.sales_order_id
               JOIN financial_accounts a ON a.id = p.financial_account_id
               JOIN users u ON u.id = p.created_by
              WHERE p.distributor_id = ? OR so.distributor_id = ?
              ORDER BY at, group_id, group_rank, ref_id",
            [$id, $id, $id]
        );
        $opening = 0;
        $running = 0;
        $rows = [];
        foreach ($entries as $e) {
            $counts = ($e['kind'] === 'sale' && $e['state'] === 'completed') || ($e['kind'] === 'payment' && $e['state'] === 'posted');
            $delta = $counts ? ($e['kind'] === 'sale' ? 1 : -1) * Money::toCents((string) $e['amount']) : 0;
            if ($fromUtc !== null && $e['at'] < $fromUtc) {
                $opening += $delta;
                $running += $delta;
                continue;
            }
            if ($toUtc !== null && $e['at'] >= $toUtc) {
                continue;
            }
            $running += $delta;
            $e['counts'] = $counts;
            $e['debit'] = $e['kind'] === 'sale' ? (string) $e['amount'] : null;
            $e['credit'] = $e['kind'] === 'payment' ? (string) $e['amount'] : null;
            $e['balance'] = Money::fromCents($running);
            $rows[] = $e;
        }
        return ['opening' => Money::fromCents($opening), 'rows' => $rows, 'closing' => Money::fromCents($running)];
    }

    // =================================================================
    // Payments received on account (sales.create; reversal sales.void)
    // =================================================================

    /**
     * Records money received from a distributor. By default it is applied to
     * the oldest unpaid sales first (each part becomes a payment on that sale);
     * whatever is left stays on account as credit (workbook-style deposit).
     *
     * @param array<string, mixed> $input amount, payment_method, financial_account_id, reference_no, remarks, apply (1|0)
     * @return array{applied: list<array{order: string, amount: string}>, on_account: string}
     */
    public function receivePayment(int $distributorId, array $input, int $actorId, SaleService $sales): array
    {
        $errors = [];
        $amountRaw = trim((string) ($input['amount'] ?? ''));
        if (!Money::isValid($amountRaw) || Money::toCents($amountRaw) <= 0) {
            $errors['amount'][] = 'Enter the amount received, e.g. 5000.00.';
        }
        $method = trim((string) ($input['payment_method'] ?? ''));
        if (!array_key_exists($method, SaleService::allowedMethods())) {
            $errors['payment_method'][] = 'Choose a payment method.';
        }
        $acct = trim((string) ($input['financial_account_id'] ?? ''));
        if ((string) (ctype_digit($acct) ? $this->db->fetchValue('SELECT is_active FROM financial_accounts WHERE id = ?', [(int) $acct]) : '') !== '1') {
            $errors['financial_account_id'][] = 'Choose the account the money goes into.';
        }
        $ref = trim((string) ($input['reference_no'] ?? ''));
        if ($method !== 'cash' && $method !== '' && $ref === '') {
            $errors['reference_no'][] = 'A reference number is required for GCash, bank transfer and cheque.';
        } elseif ($ref !== '' && (mb_strlen($ref) > 60 || !preg_match('/^[A-Za-z0-9 .\/#-]+$/', $ref))) {
            $errors['reference_no'][] = 'The reference may contain letters, numbers, spaces and . / # - (up to 60).';
        }
        $remarks = trim((string) ($input['remarks'] ?? ''));
        if (mb_strlen($remarks) > 255) {
            $errors['remarks'][] = 'Remarks must not exceed 255 characters.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        $amount = Money::toCents($amountRaw);
        $apply = !in_array($input['apply'] ?? '1', ['0', 0, false], true);

        return $this->db->transaction(function (Database $db) use ($distributorId, $amount, $method, $acct, $ref, $remarks, $apply, $actorId, $sales): array {
            $d = $db->fetch('SELECT id, name, status FROM distributors WHERE id = ? FOR UPDATE', [$distributorId]) ?? throw new DomainException('Distributor not found.');
            if ($d['status'] !== 'active') {
                throw new DomainException('This distributor is inactive. Activate it before recording payments.');
            }
            $left = $amount;
            $applied = [];
            if ($apply) {
                $open = $db->fetchAll(
                    "SELECT id, order_number, total, amount_paid FROM sales_orders
                      WHERE distributor_id = ? AND status = 'completed' AND payment_status <> 'paid'
                      ORDER BY order_date, id FOR UPDATE",
                    [$distributorId]
                );
                foreach ($open as $o) {
                    if ($left <= 0) {
                        break;
                    }
                    $due = Money::toCents((string) $o['total']) - Money::toCents((string) $o['amount_paid']);
                    $part = min($due, $left);
                    if ($part <= 0) {
                        continue;
                    }
                    $sales->recordPayment((int) $o['id'], [
                        'amount_paid' => Money::fromCents($part), 'payment_method' => $method, 'financial_account_id' => $acct,
                        'reference_no' => $ref, 'amount_tendered' => '',
                    ], $actorId);
                    $applied[] = ['order' => (string) $o['order_number'], 'amount' => Money::fromCents($part)];
                    $left -= $part;
                }
            }
            $onAccountId = null;
            if ($left > 0) {
                $nowUtc = $this->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                $onAccountId = $db->insert('payments', [
                    'sales_order_id' => null,
                    'distributor_id' => $distributorId,
                    'financial_account_id' => (int) $acct,
                    'payment_date' => $nowUtc,
                    'payment_method' => $method,
                    'amount' => Money::fromCents($left),
                    'reference_no' => $ref !== '' ? $ref : null,
                    'remarks' => $remarks !== '' ? $remarks : null,
                    'created_by' => $actorId,
                    'created_at' => $nowUtc,
                ]);
                $db->insert('funds_transactions', [
                    'financial_account_id' => (int) $acct,
                    'txn_date' => $this->now()->setTimezone(new DateTimeZone($this->timezone))->format('Y-m-d'),
                    'direction' => 'in',
                    'amount' => Money::fromCents($left),
                    'txn_type' => 'distributor_payment',
                    'source_type' => 'payments',
                    'source_id' => $onAccountId,
                    'reference_no' => $ref !== '' ? $ref : null,
                    'description' => mb_substr("Payment on account from {$d['name']}", 0, 255),
                    'created_by' => $actorId,
                    'created_at' => $nowUtc,
                ]);
            }
            AuditService::log('distributor.payment_received', 'distributors', $distributorId, null, [
                'amount' => Money::fromCents($amount), 'method' => $method, 'reference_no' => $ref !== '' ? $ref : null,
                'applied' => $applied, 'on_account' => Money::fromCents($left), 'on_account_payment_id' => $onAccountId,
            ], $db, $actorId);
            return ['applied' => $applied, 'on_account' => Money::fromCents($left)];
        });
    }

    /** Reverses a payment received on account (not tied to a sale). */
    public function reverseAccountPayment(int $distributorId, int $paymentId, string $reason, int $actorId): void
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw new ValidationException(['reversal_reason' => ['Give a reason of 5 to 500 characters.']], ['reversal_reason' => $reason]);
        }
        $this->db->transaction(function (Database $db) use ($distributorId, $paymentId, $reason, $actorId): void {
            $p = $db->fetch('SELECT * FROM payments WHERE id = ? AND distributor_id = ? AND sales_order_id IS NULL FOR UPDATE', [$paymentId, $distributorId])
                ?? throw new DomainException('Payment on account not found. Payments on a sale are reversed from that sale.');
            if ($p['status'] !== 'posted') {
                throw new DomainException('This payment was already reversed.');
            }
            // The funds entry of an on-account payment has type distributor_payment.
            $txn = $db->fetch("SELECT id FROM funds_transactions WHERE source_type = 'payments' AND source_id = ? AND txn_type = 'distributor_payment'", [$paymentId]);
            if ($txn === null) {
                throw new DomainException('The funds entry for this payment is missing. Contact the Administrator.');
            }
            $this->reverseOnAccountFunds($db, $p, (int) $txn['id'], $reason, $actorId);
            AuditService::log('distributor.payment_reversed', 'payments', $paymentId, ['status' => 'posted'],
                ['status' => 'reversed', 'amount' => $p['amount'], 'reason' => $reason], $db, $actorId);
        });
    }

    /** @param array<string, mixed> $p */
    private function reverseOnAccountFunds(Database $db, array $p, int $txnId, string $reason, int $actorId): void
    {
        $nowUtc = $this->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $db->insert('funds_transactions', [
            'financial_account_id' => (int) $p['financial_account_id'],
            'txn_date' => $this->now()->setTimezone(new DateTimeZone($this->timezone))->format('Y-m-d'),
            'direction' => 'out',
            'amount' => $p['amount'],
            'txn_type' => 'reversal',
            'source_type' => 'payments',
            'source_id' => (int) $p['id'],
            'reference_no' => $p['reference_no'],
            'description' => mb_substr("Reversal of payment on account: {$reason}", 0, 255),
            'reverses_id' => $txnId,
            'created_by' => $actorId,
            'created_at' => $nowUtc,
        ]);
        $db->execute("UPDATE payments SET status = 'reversed', reversed_by = ?, reversed_at = ?, reversal_reason = ? WHERE id = ?",
            [$actorId, $nowUtc, $reason, (int) $p['id']]);
    }
}
