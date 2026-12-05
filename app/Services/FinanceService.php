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

/**
 * Financial accounts and the funds ledger (funds_transactions).
 *
 * The ledger is append-only (database triggers refuse edits and deletes).
 * An account's balance is simply Σ in − Σ out of its rows; a correction is a
 * new 'reversal' row in the opposite direction that points at the original
 * (only once: unique reverses_id).
 *
 * Rows come from documents (sale and distributor payments, supplier payments,
 * expenses: reversed from their own pages) or are entered here: opening
 * balances, owner capital, other income, withdrawals, adjustments, transfers
 * between accounts and supplier deposits.
 */
final class FinanceService
{
    public const TYPE_LABELS = [
        'opening_balance' => 'Opening balance',
        'sale_payment' => 'Sale payment',
        'distributor_payment' => 'Distributor payment on account',
        'supplier_payment' => 'Payment to supplier',
        'expense' => 'Expense',
        'transfer' => 'Transfer',
        'capital' => 'Owner capital',
        'withdrawal' => 'Owner withdrawal',
        'adjustment' => 'Adjustment / other income',
        'reversal' => 'Reversal',
    ];

    /** Manual entry kinds → [txn_type, direction, source_type]. */
    public const ENTRY_KINDS = [
        'capital' => ['capital', 'in', 'manual', 'Owner capital (money put into the business)'],
        'income' => ['adjustment', 'in', 'other_income', 'Other income (e.g. interest, refund received)'],
        'withdrawal' => ['withdrawal', 'out', 'manual', 'Owner withdrawal (money taken out)'],
        'adjustment_in' => ['adjustment', 'in', 'adjustment', 'Correction: add to the balance (e.g. cash count over)'],
        'adjustment_out' => ['adjustment', 'out', 'adjustment', 'Correction: deduct from the balance (e.g. cash count short)'],
    ];

    /** Types that can be reversed from the funds page (others from their own document). */
    public const REVERSIBLE_HERE = ['opening_balance', 'capital', 'withdrawal', 'adjustment', 'transfer'];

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
    // Accounts
    // =================================================================

    /** @return list<array<string, mixed>> with balance, this month's in/out and last activity */
    public function accounts(bool $activeOnly = false): array
    {
        $monthStart = substr($this->today(), 0, 8) . '01';
        $rows = $this->db->fetchAll(
            "SELECT a.*,
                    COALESCE(SUM(CASE WHEN t.direction = 'in' THEN t.amount ELSE -t.amount END), 0) AS balance,
                    COALESCE(SUM(CASE WHEN t.direction = 'in' AND t.txn_date >= ? THEN t.amount END), 0) AS month_in,
                    COALESCE(SUM(CASE WHEN t.direction = 'out' AND t.txn_date >= ? THEN t.amount END), 0) AS month_out,
                    MAX(t.txn_date) AS last_txn,
                    SUM(t.txn_type = 'opening_balance' AND NOT EXISTS (SELECT 1 FROM funds_transactions r WHERE r.reverses_id = t.id)) AS has_opening
               FROM financial_accounts a
               LEFT JOIN funds_transactions t ON t.financial_account_id = a.id
              " . ($activeOnly ? 'WHERE a.is_active = 1' : '') . "
              GROUP BY a.id
              ORDER BY a.is_active DESC, a.id",
            [$monthStart, $monthStart]
        );
        foreach ($rows as &$r) {
            $r['balance'] = Money::fromCents(Money::toCents((string) $r['balance']));
        }
        unset($r);
        return $rows;
    }

    /**
     * Refuses a payment out that would take an account below zero, unless the
     * setting finance.allow_negative_balance allows it. Locks the account row
     * first, so two payments at the same moment cannot both pass the check.
     * Applies to money the business chooses to pay out (expenses, supplier
     * payments and deposits, withdrawals and other manual entries, transfers).
     * Corrections (reversals and voids) are never blocked: undoing a recorded
     * receipt must always be possible.
     */
    public static function assertCanPayOut(Database $db, int $accountId, int $amountCents): void
    {
        if (SettingsService::bool('finance.allow_negative_balance', true)) {
            return;
        }
        $acct = $db->fetch('SELECT id, name FROM financial_accounts WHERE id = ? FOR UPDATE', [$accountId]);
        if ($acct === null) {
            throw new DomainException('Account not found.');
        }
        $balance = Money::toCents((string) $db->fetchValue(
            "SELECT COALESCE(SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END), 0) FROM funds_transactions WHERE financial_account_id = ?",
            [$accountId]
        ));
        if ($balance < $amountCents) {
            throw new DomainException("{$acct['name']} has " . peso(Money::fromCents($balance)) . '; paying ' . peso(Money::fromCents($amountCents))
                . ' would make it negative. Record the money coming in first (opening balance, deposit or transfer), or choose another account.');
        }
    }

    public function balance(int $accountId, ?string $asOf = null): string
    {
        $sql = "SELECT COALESCE(SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END), 0) FROM funds_transactions WHERE financial_account_id = ?";
        $params = [$accountId];
        if ($asOf !== null) {
            $sql .= ' AND txn_date <= ?';
            $params[] = $asOf;
        }
        return Money::fromCents(Money::toCents((string) $this->db->fetchValue($sql, $params)));
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function validateAccount(array $input, ?int $ignoreId = null): array
    {
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $type = (string) ($input['account_type'] ?? '');
        $last4 = trim((string) ($input['account_last4'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
            $errors['name'][] = 'Give the account a name of 2 to 80 characters, e.g. "BDO Savings".';
        } elseif ((int) $this->db->fetchValue('SELECT COUNT(*) FROM financial_accounts WHERE name = ?' . ($ignoreId ? ' AND id <> ?' : ''),
            $ignoreId ? [$name, $ignoreId] : [$name]) > 0) {
            $errors['name'][] = 'An account with this name already exists.';
        }
        if (!in_array($type, ['cash', 'bank', 'ewallet'], true)) {
            $errors['account_type'][] = 'Choose cash, bank or e-wallet.';
        }
        if ($last4 !== '' && !preg_match('/^\d{4}$/', $last4)) {
            $errors['account_last4'][] = 'Only the last 4 digits (never the full account number).';
        }
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        return ['name' => $name, 'account_type' => $type, 'account_last4' => $last4 !== '' ? $last4 : null];
    }

    /** @param array<string, mixed> $input */
    public function createAccount(array $input, int $actorId): int
    {
        $data = $this->validateAccount($input);
        return $this->db->transaction(function (Database $db) use ($data, $actorId): int {
            $id = $db->insert('financial_accounts', $data + ['is_active' => 1]);
            AuditService::log('account.created', 'financial_accounts', $id, null, $data, $db, $actorId);
            return $id;
        });
    }

    /** @param array<string, mixed> $input */
    public function updateAccount(int $id, array $input, int $actorId): void
    {
        $data = $this->validateAccount($input, $id);
        $this->db->transaction(function (Database $db) use ($id, $data, $actorId): void {
            $before = $db->fetch('SELECT name, account_type, account_last4 FROM financial_accounts WHERE id = ? FOR UPDATE', [$id])
                ?? throw new DomainException('Account not found.');
            [$old, $new] = AuditService::diff($before, $data);
            if ($new === []) {
                return;
            }
            $sets = implode(', ', array_map(static fn ($c) => "`{$c}` = :{$c}", array_keys($new)));
            $db->execute("UPDATE financial_accounts SET {$sets} WHERE id = :id", $new + ['id' => $id]);
            AuditService::log('account.updated', 'financial_accounts', $id, $old, $new, $db, $actorId);
        });
    }

    public function setAccountActive(int $id, bool $active, int $actorId): void
    {
        $this->db->transaction(function (Database $db) use ($id, $active, $actorId): void {
            $a = $db->fetch('SELECT is_active FROM financial_accounts WHERE id = ? FOR UPDATE', [$id]) ?? throw new DomainException('Account not found.');
            if ((int) $a['is_active'] === ($active ? 1 : 0)) {
                return;
            }
            if (!$active && Money::toCents($this->balance($id)) !== 0) {
                throw new DomainException('This account still has a balance of ' . peso($this->balance($id)) . '. Transfer it to another account first.');
            }
            $db->execute('UPDATE financial_accounts SET is_active = ? WHERE id = ?', [$active ? 1 : 0, $id]);
            AuditService::log('account.status_changed', 'financial_accounts', $id, ['is_active' => (int) $a['is_active']], ['is_active' => $active ? 1 : 0], $db, $actorId);
        });
    }

    // =================================================================
    // Shared validation
    // =================================================================

    /**
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private function amount(array $input, array &$errors, string $field = 'amount'): int
    {
        $raw = trim((string) ($input[$field] ?? ''));
        if (!Money::isValid($raw) || Money::toCents($raw) <= 0) {
            $errors[$field][] = 'Enter an amount greater than zero, e.g. 1500.00.';
            return 0;
        }
        if (Money::toCents($raw) > 99999999999) {
            $errors[$field][] = 'This amount is too large.';
        }
        return Money::toCents($raw);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private function businessDate(array $input, array &$errors, string $field = 'txn_date'): string
    {
        $d = trim((string) ($input[$field] ?? ''));
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
        if ($dt === false || $dt->format('Y-m-d') !== $d) {
            $errors[$field][] = 'Enter a valid date.';
        } elseif ($d > $this->today()) {
            $errors[$field][] = 'The date cannot be in the future.';
        } elseif ($d < '2000-01-01') {
            $errors[$field][] = 'Check the date.';
        }
        return $d;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private function activeAccount(array $input, array &$errors, string $field = 'financial_account_id'): int
    {
        $v = trim((string) ($input[$field] ?? ''));
        $ok = ctype_digit($v) && (string) $this->db->fetchValue('SELECT is_active FROM financial_accounts WHERE id = ?', [(int) $v]) === '1';
        if (!$ok) {
            $errors[$field][] = 'Choose an active account.';
            return 0;
        }
        return (int) $v;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private function text(array $input, array &$errors, string $field, int $min, int $max, string $label): ?string
    {
        $v = trim((string) ($input[$field] ?? ''));
        if ($v === '' && $min === 0) {
            return null;
        }
        if (mb_strlen($v) < $min || mb_strlen($v) > $max) {
            $errors[$field][] = "{$label} must be {$min} to {$max} characters.";
        }
        return $v;
    }

    /** @param array<string, mixed> $row */
    private function insertTxn(Database $db, array $row, int $actorId): int
    {
        return $db->insert('funds_transactions', $row + ['created_by' => $actorId, 'created_at' => $this->nowUtc()]);
    }

    // =================================================================
    // Manual entries
    // =================================================================

    /** Opening balance of an account, once (Q7: the business gives the date). @param array<string, mixed> $input */
    public function recordOpeningBalance(int $accountId, array $input, int $actorId): int
    {
        $errors = [];
        $amount = $this->amount($input, $errors);
        $date = $this->businessDate($input, $errors);
        $note = $this->text($input, $errors, 'description', 0, 200, 'Note');
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        return $this->db->transaction(function (Database $db) use ($accountId, $amount, $date, $note, $actorId): int {
            $a = $db->fetch('SELECT id, name, is_active FROM financial_accounts WHERE id = ? FOR UPDATE', [$accountId]) ?? throw new DomainException('Account not found.');
            if ((int) $a['is_active'] !== 1) {
                throw new DomainException('This account is inactive.');
            }
            $has = (int) $db->fetchValue(
                "SELECT COUNT(*) FROM funds_transactions t WHERE t.financial_account_id = ? AND t.txn_type = 'opening_balance'
                    AND NOT EXISTS (SELECT 1 FROM funds_transactions r WHERE r.reverses_id = t.id)", [$accountId]
            );
            if ($has > 0) {
                throw new DomainException('This account already has an opening balance. Reverse it first to enter a different one.');
            }
            $earlier = $db->fetchValue('SELECT MIN(txn_date) FROM funds_transactions WHERE financial_account_id = ?', [$accountId]);
            if ($earlier && $date > (string) $earlier) {
                throw new ValidationException(['txn_date' => ["The opening balance must be dated on or before the account's first transaction ({$earlier})."]],
                    ['amount' => Money::fromCents($amount), 'txn_date' => $date]);
            }
            $id = $this->insertTxn($db, [
                'financial_account_id' => $accountId, 'txn_date' => $date, 'direction' => 'in', 'amount' => Money::fromCents($amount),
                'txn_type' => 'opening_balance', 'source_type' => 'manual',
                'description' => mb_substr('Opening balance of ' . $a['name'] . ($note ? ' — ' . $note : ''), 0, 255),
            ], $actorId);
            AuditService::log('funds.opening_balance', 'funds_transactions', $id, null,
                ['account' => $a['name'], 'amount' => Money::fromCents($amount), 'date' => $date], $db, $actorId);
            return $id;
        });
    }

    /** Capital, other income, withdrawal or correction. @param array<string, mixed> $input */
    public function recordEntry(array $input, int $actorId): int
    {
        $errors = [];
        $kind = (string) ($input['kind'] ?? '');
        if (!array_key_exists($kind, self::ENTRY_KINDS)) {
            $errors['kind'][] = 'Choose what kind of entry this is.';
        }
        $account = $this->activeAccount($input, $errors);
        $amount = $this->amount($input, $errors);
        $date = $this->businessDate($input, $errors);
        $description = $this->text($input, $errors, 'description', 3, 200, 'Description');
        $ref = $this->text($input, $errors, 'reference_no', 0, 60, 'Reference');
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        [$type, $dir, $source] = self::ENTRY_KINDS[$kind];
        return $this->db->transaction(function (Database $db) use ($account, $amount, $date, $description, $ref, $type, $dir, $source, $kind, $actorId): int {
            $db->fetch('SELECT id FROM financial_accounts WHERE id = ? FOR UPDATE', [$account]);
            if ($dir === 'out') {
                self::assertCanPayOut($db, $account, $amount);
            }
            $id = $this->insertTxn($db, [
                'financial_account_id' => $account, 'txn_date' => $date, 'direction' => $dir, 'amount' => Money::fromCents($amount),
                'txn_type' => $type, 'source_type' => $source, 'reference_no' => $ref, 'description' => (string) $description,
            ], $actorId);
            AuditService::log('funds.entry', 'funds_transactions', $id, null, [
                'kind' => $kind, 'account_id' => $account, 'direction' => $dir, 'amount' => Money::fromCents($amount), 'date' => $date, 'description' => $description,
            ], $db, $actorId);
            return $id;
        });
    }

    /** Moves money between two accounts (two linked rows). @param array<string, mixed> $input @return array{0: int, 1: int} */
    public function transfer(array $input, int $actorId): array
    {
        $errors = [];
        $from = $this->activeAccount($input, $errors, 'from_account_id');
        $to = $this->activeAccount($input, $errors, 'to_account_id');
        if ($from !== 0 && $from === $to) {
            $errors['to_account_id'][] = 'Choose a different account to transfer to.';
        }
        $amount = $this->amount($input, $errors);
        $date = $this->businessDate($input, $errors);
        $note = $this->text($input, $errors, 'description', 0, 150, 'Note');
        $ref = $this->text($input, $errors, 'reference_no', 0, 60, 'Reference');
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        return $this->db->transaction(function (Database $db) use ($from, $to, $amount, $date, $note, $ref, $actorId): array {
            $names = array_column($db->fetchAll('SELECT id, name FROM financial_accounts WHERE id IN (?, ?) ORDER BY id FOR UPDATE', [$from, $to]), 'name', 'id');
            self::assertCanPayOut($db, $from, $amount);
            $out = $this->insertTxn($db, [
                'financial_account_id' => $from, 'txn_date' => $date, 'direction' => 'out', 'amount' => Money::fromCents($amount),
                'txn_type' => 'transfer', 'source_type' => 'transfer', 'reference_no' => $ref,
                'description' => mb_substr("Transfer to {$names[$to]}" . ($note ? " — {$note}" : ''), 0, 255),
            ], $actorId);
            $in = $this->insertTxn($db, [
                'financial_account_id' => $to, 'txn_date' => $date, 'direction' => 'in', 'amount' => Money::fromCents($amount),
                'txn_type' => 'transfer', 'source_type' => 'transfer', 'source_id' => $out, 'reference_no' => $ref,
                'description' => mb_substr("Transfer from {$names[$from]}" . ($note ? " — {$note}" : ''), 0, 255),
            ], $actorId);
            AuditService::log('funds.transfer', 'funds_transactions', $out, null, [
                'from' => $names[$from], 'to' => $names[$to], 'amount' => Money::fromCents($amount), 'date' => $date, 'in_id' => $in,
            ], $db, $actorId);
            return [$out, $in];
        });
    }

    /** Reverses a manual entry (a transfer reverses both legs). */
    public function reverse(int $txnId, string $reason, int $actorId): void
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 200) {
            throw new ValidationException(['reversal_reason' => ['Give a reason of 5 to 200 characters.']], ['reversal_reason' => $reason]);
        }
        $this->db->transaction(function (Database $db) use ($txnId, $reason, $actorId): void {
            $t = $db->fetch('SELECT * FROM funds_transactions WHERE id = ? FOR UPDATE', [$txnId]) ?? throw new DomainException('Transaction not found.');
            if (!in_array($t['txn_type'], self::REVERSIBLE_HERE, true)) {
                throw new DomainException($t['txn_type'] === 'reversal'
                    ? 'A reversal cannot itself be reversed. Record a new entry instead.'
                    : 'This transaction comes from a ' . strtolower(self::TYPE_LABELS[$t['txn_type']] ?? 'document') . '. Reverse it from that page.');
            }
            $legs = [$t];
            if ($t['txn_type'] === 'transfer') {
                $other = $t['source_id'] !== null
                    ? $db->fetch('SELECT * FROM funds_transactions WHERE id = ? FOR UPDATE', [(int) $t['source_id']])
                    : $db->fetch("SELECT * FROM funds_transactions WHERE txn_type = 'transfer' AND source_id = ? FOR UPDATE", [$txnId]);
                if ($other !== null) {
                    $legs[] = $other;
                }
            }
            foreach ($legs as $leg) {
                if ((int) $db->fetchValue('SELECT COUNT(*) FROM funds_transactions WHERE reverses_id = ?', [(int) $leg['id']]) > 0) {
                    throw new DomainException('This transaction was already reversed.');
                }
            }
            foreach ($legs as $leg) {
                $this->insertTxn($db, [
                    'financial_account_id' => (int) $leg['financial_account_id'], 'txn_date' => $this->today(),
                    'direction' => $leg['direction'] === 'in' ? 'out' : 'in', 'amount' => $leg['amount'],
                    'txn_type' => 'reversal', 'source_type' => $leg['source_type'], 'source_id' => $leg['source_id'],
                    'reference_no' => $leg['reference_no'], 'reverses_id' => (int) $leg['id'],
                    'description' => mb_substr('Reversal: ' . $leg['description'] . ' (' . $reason . ')', 0, 255),
                ], $actorId);
            }
            AuditService::log('funds.reversed', 'funds_transactions', $txnId, ['description' => $t['description'], 'amount' => $t['amount']],
                ['reason' => $reason, 'legs' => array_map(static fn ($l) => (int) $l['id'], $legs)], $db, $actorId);
        });
    }

    // =================================================================
    // Supplier deposits (not tied to one purchase: the workbook's BALANCE TO SUPPLIER)
    // =================================================================

    /** @param array<string, mixed> $input */
    public function supplierDeposit(array $input, int $actorId): int
    {
        $errors = [];
        $sid = trim((string) ($input['supplier_id'] ?? ''));
        $supplier = ctype_digit($sid) ? $this->db->fetch('SELECT id, name, status FROM suppliers WHERE id = ?', [(int) $sid]) : null;
        if ($supplier === null || $supplier['status'] !== 'active') {
            $errors['supplier_id'][] = 'Choose an active supplier.';
        }
        $account = $this->activeAccount($input, $errors);
        $amount = $this->amount($input, $errors);
        $date = $this->businessDate($input, $errors, 'payment_date');
        $method = (string) ($input['payment_method'] ?? '');
        if (!array_key_exists($method, SaleService::METHODS)) {
            $errors['payment_method'][] = 'Choose a payment method.';
        }
        $ref = $this->text($input, $errors, 'reference_no', 0, 60, 'Reference');
        if ($method !== 'cash' && $method !== '' && $ref === null) {
            $errors['reference_no'][] = 'A reference number is required for GCash, bank transfer and cheque.';
        }
        $remarks = $this->text($input, $errors, 'remarks', 0, 255, 'Remarks');
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        return $this->db->transaction(function (Database $db) use ($supplier, $account, $amount, $date, $method, $ref, $remarks, $actorId): int {
            self::assertCanPayOut($db, $account, $amount);
            $nowUtc = $this->nowUtc();
            $pid = $db->insert('supplier_payments', [
                'supplier_id' => (int) $supplier['id'], 'purchase_id' => null, 'financial_account_id' => $account, 'payment_date' => $date,
                'amount' => Money::fromCents($amount), 'payment_method' => $method, 'reference_no' => $ref, 'remarks' => $remarks,
                'created_by' => $actorId, 'created_at' => $nowUtc,
            ]);
            $this->insertTxn($db, [
                'financial_account_id' => $account, 'txn_date' => $date, 'direction' => 'out', 'amount' => Money::fromCents($amount),
                'txn_type' => 'supplier_payment', 'source_type' => 'supplier_payments', 'source_id' => $pid, 'reference_no' => $ref,
                'description' => mb_substr("Deposit to supplier {$supplier['name']}" . ($remarks ? " — {$remarks}" : ''), 0, 255),
            ], $actorId);
            AuditService::log('supplier_deposit.posted', 'supplier_payments', $pid, null, [
                'supplier' => $supplier['name'], 'amount' => Money::fromCents($amount), 'method' => $method, 'date' => $date, 'reference_no' => $ref,
            ], $db, $actorId);
            return $pid;
        });
    }

    public function reverseSupplierDeposit(int $paymentId, string $reason, int $actorId): void
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 200) {
            throw new ValidationException(['reversal_reason' => ['Give a reason of 5 to 200 characters.']], ['reversal_reason' => $reason]);
        }
        $this->db->transaction(function (Database $db) use ($paymentId, $reason, $actorId): void {
            $p = $db->fetch('SELECT * FROM supplier_payments WHERE id = ? AND purchase_id IS NULL FOR UPDATE', [$paymentId])
                ?? throw new DomainException('Supplier deposit not found. Payments on a purchase are reversed from that purchase.');
            if ($p['status'] !== 'posted') {
                throw new DomainException('This deposit was already reversed.');
            }
            $t = $db->fetch("SELECT * FROM funds_transactions WHERE source_type = 'supplier_payments' AND source_id = ? AND txn_type = 'supplier_payment' FOR UPDATE", [$paymentId])
                ?? throw new DomainException('The funds entry for this deposit is missing. Contact the Administrator.');
            $nowUtc = $this->nowUtc();
            $this->insertTxn($db, [
                'financial_account_id' => (int) $t['financial_account_id'], 'txn_date' => $this->today(), 'direction' => 'in', 'amount' => $t['amount'],
                'txn_type' => 'reversal', 'source_type' => 'supplier_payments', 'source_id' => $paymentId, 'reference_no' => $t['reference_no'],
                'reverses_id' => (int) $t['id'], 'description' => mb_substr('Reversal: ' . $t['description'] . " ({$reason})", 0, 255),
            ], $actorId);
            $db->execute("UPDATE supplier_payments SET status = 'reversed', reversed_by = ?, reversed_at = ?, reversal_reason = ? WHERE id = ?",
                [$actorId, $nowUtc, $reason, $paymentId]);
            AuditService::log('supplier_deposit.reversed', 'supplier_payments', $paymentId, ['status' => 'posted'],
                ['status' => 'reversed', 'amount' => $p['amount'], 'reason' => $reason], $db, $actorId);
        });
    }

    /** @return list<array<string, mixed>> */
    public function supplierDeposits(int $limit = 20): array
    {
        return $this->db->fetchAll(
            "SELECT sp.*, s.name AS supplier_name, a.name AS account_name, u.full_name AS created_by_name
               FROM supplier_payments sp JOIN suppliers s ON s.id = sp.supplier_id
               JOIN financial_accounts a ON a.id = sp.financial_account_id JOIN users u ON u.id = sp.created_by
              WHERE sp.purchase_id IS NULL ORDER BY sp.payment_date DESC, sp.id DESC LIMIT " . max(1, min(200, $limit))
        );
    }

    // =================================================================
    // Ledger and monitoring
    // =================================================================

    /**
     * Transaction history. With an account filter each row carries the running
     * balance of that account (computed over its whole history, so it is right
     * even when a date range is applied).
     *
     * @param array<string, string> $f account, type, direction, from, to, q
     * @return array<string, mixed>
     */
    public function ledger(array $f, int $page = 1, int $perPage = 30): array
    {
        $account = ctype_digit((string) ($f['account'] ?? '')) ? (int) $f['account'] : null;
        $where = ['1 = 1'];
        $params = [];
        if ($account !== null) {
            $where[] = 't.financial_account_id = ?';
            $params[] = $account;
        }
        if (array_key_exists($f['type'] ?? '', self::TYPE_LABELS)) {
            $where[] = 't.txn_type = ?';
            $params[] = $f['type'];
        }
        if (in_array($f['direction'] ?? '', ['in', 'out'], true)) {
            $where[] = 't.direction = ?';
            $params[] = $f['direction'];
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($f[$k] ?? ''))) {
                $where[] = "t.txn_date {$op} ?";
                $params[] = $f[$k];
            }
        }
        if (($f['q'] ?? '') !== '') {
            $where[] = '(t.description LIKE ? OR t.reference_no LIKE ?)';
            $like = '%' . addcslashes($f['q'], '%_\\') . '%';
            array_push($params, $like, $like);
        }
        $w = implode(' AND ', $where);
        $totals = $this->db->fetch(
            "SELECT COUNT(*) AS n, COALESCE(SUM(CASE WHEN t.direction = 'in' THEN t.amount END), 0) AS total_in,
                    COALESCE(SUM(CASE WHEN t.direction = 'out' THEN t.amount END), 0) AS total_out
               FROM funds_transactions t WHERE {$w}", $params
        ) ?? [];
        $total = (int) ($totals['n'] ?? 0);
        $perPage = min(100, max(5, $perPage));
        $last = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $last);
        $offset = ($page - 1) * $perPage;
        $rows = $this->db->fetchAll(
            "SELECT t.*, a.name AS account_name, u.full_name AS created_by_name, rb.running_balance,
                    (SELECT r.id FROM funds_transactions r WHERE r.reverses_id = t.id LIMIT 1) AS reversed_by_txn
               FROM funds_transactions t
               JOIN financial_accounts a ON a.id = t.financial_account_id
               JOIN users u ON u.id = t.created_by
               JOIN (SELECT id, SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END)
                            OVER (PARTITION BY financial_account_id ORDER BY txn_date, id) AS running_balance
                       FROM funds_transactions) rb ON rb.id = t.id
              WHERE {$w}
              ORDER BY t.txn_date DESC, t.id DESC
              LIMIT {$perPage} OFFSET {$offset}",
            $params
        );
        $totals['net'] = Money::fromCents(Money::toCents((string) $totals['total_in']) - Money::toCents((string) $totals['total_out']));
        return ['data' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $last, 'totals' => $totals, 'by_account' => $account !== null];
    }

    /**
     * Cash position for the overview: total balance per day for the last
     * $days days (all active and inactive accounts), and this month's money
     * in and out by type.
     *
     * @return array{daily: list<array{date: string, balance: string}>, month_by_type: list<array<string, mixed>>, month_in: string, month_out: string}
     */
    public function monitor(int $days = 30): array
    {
        $today = new DateTimeImmutable($this->today());
        $start = $today->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $opening = Money::toCents((string) $this->db->fetchValue(
            "SELECT COALESCE(SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END), 0) FROM funds_transactions WHERE txn_date < ?", [$start]
        ));
        $perDay = array_column($this->db->fetchAll(
            "SELECT txn_date, SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END) AS net
               FROM funds_transactions WHERE txn_date >= ? GROUP BY txn_date", [$start]
        ), 'net', 'txn_date');
        $daily = [];
        $running = $opening;
        for ($i = 0; $i < $days; $i++) {
            $d = $today->modify('-' . ($days - 1 - $i) . ' days')->format('Y-m-d');
            $running += Money::toCents((string) ($perDay[$d] ?? '0'));
            $daily[] = ['date' => $d, 'balance' => Money::fromCents($running)];
        }
        $monthStart = substr($this->today(), 0, 8) . '01';
        $byType = $this->db->fetchAll(
            "SELECT txn_type, direction, COUNT(*) AS n, SUM(amount) AS amount FROM funds_transactions
              WHERE txn_date >= ? GROUP BY txn_type, direction ORDER BY direction, amount DESC", [$monthStart]
        );
        $in = array_sum(array_map(static fn ($r) => $r['direction'] === 'in' ? Money::toCents((string) $r['amount']) : 0, $byType));
        $out = array_sum(array_map(static fn ($r) => $r['direction'] === 'out' ? Money::toCents((string) $r['amount']) : 0, $byType));
        return ['daily' => $daily, 'month_by_type' => $byType, 'month_in' => Money::fromCents($in), 'month_out' => Money::fromCents($out)];
    }
}
