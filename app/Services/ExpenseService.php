<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\UploadValidator;
use App\Exceptions\ValidationException;
use App\Support\Money;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Throwable;

/**
 * Expenses and expense categories.
 *
 * Recording an expense is one transaction: the expense row and its outgoing
 * funds entry. A supporting document (PDF or image, ≤ 5 MB, checked by
 * content) is stored outside the web root under a random name and served
 * only through an authorised route. Posted expenses are never edited in
 * amount, date, category or account (database trigger) and never deleted;
 * a mistake is reversed with a reason, which puts the money back.
 */
final class ExpenseService
{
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

    public function today(): string
    {
        return $this->now()->setTimezone(new DateTimeZone($this->timezone))->format('Y-m-d');
    }

    public static function newFormKey(): string
    {
        return bin2hex(random_bytes(32));
    }

    private function nowUtc(): string
    {
        return $this->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    // =================================================================
    // Categories (Q9: none until the business names them)
    // =================================================================

    /** @return list<array<string, mixed>> */
    public function categories(bool $activeOnly = false): array
    {
        return $this->db->fetchAll(
            "SELECT c.*, COUNT(e.id) AS expense_count, COALESCE(SUM(CASE WHEN e.status = 'posted' THEN e.amount END), 0) AS total
               FROM expense_categories c LEFT JOIN expenses e ON e.expense_category_id = c.id
              " . ($activeOnly ? 'WHERE c.is_active = 1' : '') . '
              GROUP BY c.id ORDER BY c.is_active DESC, c.name'
        );
    }

    private function categoryName(string $name, ?int $ignoreId): string
    {
        $name = trim($name);
        if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
            throw new ValidationException(['name' => ['Category name must be 2 to 80 characters, e.g. "Utilities".']], ['name' => $name]);
        }
        if ((int) $this->db->fetchValue('SELECT COUNT(*) FROM expense_categories WHERE name = ?' . ($ignoreId ? ' AND id <> ?' : ''),
            $ignoreId ? [$name, $ignoreId] : [$name]) > 0) {
            throw new ValidationException(['name' => ['This category already exists.']], ['name' => $name]);
        }
        return $name;
    }

    public function createCategory(string $name, int $actorId): int
    {
        $name = $this->categoryName($name, null);
        return $this->db->transaction(function (Database $db) use ($name, $actorId): int {
            $id = $db->insert('expense_categories', ['name' => $name, 'is_active' => 1]);
            AuditService::log('expense_category.created', 'expense_categories', $id, null, ['name' => $name], $db, $actorId);
            return $id;
        });
    }

    public function renameCategory(int $id, string $name, int $actorId): void
    {
        $name = $this->categoryName($name, $id);
        $this->db->transaction(function (Database $db) use ($id, $name, $actorId): void {
            $old = $db->fetchValue('SELECT name FROM expense_categories WHERE id = ? FOR UPDATE', [$id]) ?: throw new DomainException('Category not found.');
            if ($old === $name) {
                return;
            }
            $db->execute('UPDATE expense_categories SET name = ? WHERE id = ?', [$name, $id]);
            AuditService::log('expense_category.renamed', 'expense_categories', $id, ['name' => $old], ['name' => $name], $db, $actorId);
        });
    }

    public function setCategoryActive(int $id, bool $active, int $actorId): void
    {
        $this->db->transaction(function (Database $db) use ($id, $active, $actorId): void {
            $c = $db->fetch('SELECT is_active FROM expense_categories WHERE id = ? FOR UPDATE', [$id]) ?? throw new DomainException('Category not found.');
            if ((int) $c['is_active'] === ($active ? 1 : 0)) {
                return;
            }
            $db->execute('UPDATE expense_categories SET is_active = ? WHERE id = ?', [$active ? 1 : 0, $id]);
            AuditService::log('expense_category.status_changed', 'expense_categories', $id, ['is_active' => (int) $c['is_active']], ['is_active' => $active ? 1 : 0], $db, $actorId);
        });
    }

    // =================================================================
    // Expenses
    // =================================================================

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $file $_FILES entry (optional)
     */
    public function create(array $input, ?array $file, int $actorId): int
    {
        $errors = [];
        $s = static fn (string $k): string => trim((string) (is_scalar($input[$k] ?? null) ? $input[$k] : ''));

        $cat = $s('expense_category_id');
        if (!ctype_digit($cat) || (string) $this->db->fetchValue('SELECT is_active FROM expense_categories WHERE id = ?', [(int) $cat]) !== '1') {
            $errors['expense_category_id'][] = 'Choose a category.';
        }
        $acct = $s('financial_account_id');
        if (!ctype_digit($acct) || (string) $this->db->fetchValue('SELECT is_active FROM financial_accounts WHERE id = ?', [(int) $acct]) !== '1') {
            $errors['financial_account_id'][] = 'Choose the account the money came from.';
        }
        $date = $s('expense_date');
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($dt === false || $dt->format('Y-m-d') !== $date) {
            $errors['expense_date'][] = 'Enter the date of the expense.';
        } elseif ($date > $this->today()) {
            $errors['expense_date'][] = 'The date cannot be in the future.';
        } elseif ($date < '2000-01-01') {
            $errors['expense_date'][] = 'Check the date.';
        }
        $description = $s('description');
        if (mb_strlen($description) < 3 || mb_strlen($description) > 255) {
            $errors['description'][] = 'Describe the expense in 3 to 255 characters, e.g. "Electric bill, October".';
        }
        $amountRaw = $s('amount');
        if (!Money::isValid($amountRaw) || Money::toCents($amountRaw) <= 0) {
            $errors['amount'][] = 'Enter an amount greater than zero, e.g. 2350.00.';
        }
        $method = $s('payment_method');
        if (!array_key_exists($method, SaleService::METHODS)) {
            $errors['payment_method'][] = 'Choose how it was paid.';
        }
        $ref = $s('reference_no');
        if ($method !== '' && $method !== 'cash' && $ref === '') {
            $errors['reference_no'][] = 'A transaction reference is required for GCash, bank transfer and cheque.';
        } elseif (mb_strlen($ref) > 60) {
            $errors['reference_no'][] = 'The reference must not exceed 60 characters.';
        }
        $hasFile = $file !== null && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        $uploader = UploadValidator::profile('document');
        if ($hasFile && ($fileError = $uploader->validate($file)) !== null) {
            $errors['attachment'][] = $fileError;
        }
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }

        $stored = $hasFile ? $uploader->store($file, 'expenses') : null;
        try {
            return $this->db->transaction(function (Database $db) use ($cat, $acct, $date, $description, $amountRaw, $method, $ref, $stored, $actorId): int {
                $nowUtc = $this->nowUtc();
                $amount = Money::fromCents(Money::toCents($amountRaw));
                FinanceService::assertCanPayOut($db, (int) $acct, Money::toCents($amountRaw));
                $catName = (string) $db->fetchValue('SELECT name FROM expense_categories WHERE id = ?', [(int) $cat]);
                $id = $db->insert('expenses', [
                    'expense_category_id' => (int) $cat, 'financial_account_id' => (int) $acct, 'expense_date' => $date,
                    'description' => $description, 'amount' => $amount, 'payment_method' => $method, 'reference_no' => $ref !== '' ? $ref : null,
                    'attachment_path' => $stored['path'] ?? null, 'attachment_name' => $stored['original_name'] ?? null, 'attachment_mime' => $stored['mime'] ?? null,
                    'created_by' => $actorId, 'created_at' => $nowUtc,
                ]);
                $db->insert('funds_transactions', [
                    'financial_account_id' => (int) $acct, 'txn_date' => $date, 'direction' => 'out', 'amount' => $amount,
                    'txn_type' => 'expense', 'source_type' => 'expenses', 'source_id' => $id, 'reference_no' => $ref !== '' ? $ref : null,
                    'description' => mb_substr("{$catName}: {$description}", 0, 255), 'created_by' => $actorId, 'created_at' => $nowUtc,
                ]);
                AuditService::log('expense.posted', 'expenses', $id, null, [
                    'category' => $catName, 'amount' => $amount, 'date' => $date, 'method' => $method, 'reference_no' => $ref !== '' ? $ref : null,
                    'description' => $description, 'document' => $stored['original_name'] ?? null, 'document_sha256' => $stored['sha256'] ?? null,
                ], $db, $actorId);
                return $id;
            });
        } catch (Throwable $e) {
            if ($stored !== null) {
                @unlink(storage_path('private_uploads/' . $stored['path']));   // nothing saved: don't leave an orphan file
            }
            throw $e;
        }
    }

    public function updateDetails(int $id, array $input, int $actorId): array
    {
        $s = static fn (string $k): string => trim((string) (is_scalar($input[$k] ?? null) ? $input[$k] : ''));
        $description = $s('description');
        $reference = $s('reference_no');
        $errors = [];
        if (mb_strlen($description) < 3 || mb_strlen($description) > 255) {
            $errors['description'][] = 'Describe the expense in 3 to 255 characters, e.g. "Electric bill, October".';
        }
        if (mb_strlen($reference) > 60) {
            $errors['reference_no'][] = 'The reference must not exceed 60 characters.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        return $this->db->transaction(function (Database $db) use ($id, $description, $reference, $input, $actorId): array {
            $e = $db->fetch('SELECT description, reference_no, payment_method FROM expenses WHERE id = ? FOR UPDATE', [$id])
                ?? throw new DomainException('Expense not found.');
            if ($e['payment_method'] !== 'cash' && $reference === '') {
                throw new ValidationException(['reference_no' => ['A transaction reference is required for GCash, bank transfer and cheque.']], $input);
            }
            $newReference = $reference !== '' ? $reference : null;
            [$before, $after] = AuditService::diff(
                ['description' => (string) $e['description'], 'reference_no' => (string) ($e['reference_no'] ?? '')],
                ['description' => $description, 'reference_no' => $newReference]
            );
            if ($after === []) {
                return [];
            }
            $db->execute('UPDATE expenses SET description = ?, reference_no = ? WHERE id = ?', [$description, $newReference, $id]);
            AuditService::log('expense.details_updated', 'expenses', $id, $before, $after, $db, $actorId);
            return array_keys($after);
        });
    }

    /** Adds (or replaces) the supporting document of an expense. @param array<string, mixed>|null $file */
    public function attachDocument(int $id, ?array $file, int $actorId): void
    {
        $uploader = UploadValidator::profile('document');
        if (($error = $uploader->validate($file)) !== null) {
            throw new ValidationException(['attachment' => [$error]], []);
        }
        $e = $this->find($id) ?? throw new DomainException('Expense not found.');
        $stored = $uploader->store($file, 'expenses');
        try {
            $this->db->transaction(function (Database $db) use ($id, $e, $stored, $actorId): void {
                $db->execute('UPDATE expenses SET attachment_path = ?, attachment_name = ?, attachment_mime = ? WHERE id = ?',
                    [$stored['path'], $stored['original_name'], $stored['mime'], $id]);
                AuditService::log('expense.document_attached', 'expenses', $id, ['document' => $e['attachment_name']],
                    ['document' => $stored['original_name'], 'document_sha256' => $stored['sha256']], $db, $actorId);
            });
        } catch (Throwable $ex) {
            @unlink(storage_path('private_uploads/' . $stored['path']));
            throw $ex;
        }
        // The old file stays on disk: the audit trail may still refer to it.
    }

    public function reverse(int $id, string $reason, int $actorId): void
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw new ValidationException(['reversal_reason' => ['Give a reason of 5 to 500 characters.']], ['reversal_reason' => $reason]);
        }
        $this->db->transaction(function (Database $db) use ($id, $reason, $actorId): void {
            $e = $db->fetch('SELECT * FROM expenses WHERE id = ? FOR UPDATE', [$id]) ?? throw new DomainException('Expense not found.');
            if ($e['status'] !== 'posted') {
                throw new DomainException('This expense was already reversed.');
            }
            $t = $db->fetch("SELECT * FROM funds_transactions WHERE source_type = 'expenses' AND source_id = ? AND txn_type = 'expense' FOR UPDATE", [$id])
                ?? throw new DomainException('The funds entry for this expense is missing. Contact the Administrator.');
            $nowUtc = $this->nowUtc();
            $db->insert('funds_transactions', [
                'financial_account_id' => (int) $t['financial_account_id'], 'txn_date' => $this->today(), 'direction' => 'in', 'amount' => $t['amount'],
                'txn_type' => 'reversal', 'source_type' => 'expenses', 'source_id' => $id, 'reference_no' => $t['reference_no'], 'reverses_id' => (int) $t['id'],
                'description' => mb_substr('Reversal: ' . $t['description'] . " ({$reason})", 0, 255), 'created_by' => $actorId, 'created_at' => $nowUtc,
            ]);
            $db->execute("UPDATE expenses SET status = 'reversed', reversed_by = ?, reversed_at = ?, reversal_reason = ? WHERE id = ?", [$actorId, $nowUtc, $reason, $id]);
            AuditService::log('expense.reversed', 'expenses', $id, ['status' => 'posted'], ['status' => 'reversed', 'amount' => $e['amount'], 'reason' => $reason], $db, $actorId);
        });
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetch(
            'SELECT e.*, c.name AS category_name, a.name AS account_name, u.full_name AS created_by_name, ru.full_name AS reversed_by_name
               FROM expenses e JOIN expense_categories c ON c.id = e.expense_category_id
               JOIN financial_accounts a ON a.id = e.financial_account_id JOIN users u ON u.id = e.created_by
               LEFT JOIN users ru ON ru.id = e.reversed_by
              WHERE e.id = ?', [$id]
        );
    }

    /** Absolute path of an expense's document, or null. */
    public function documentPath(array $expense): ?string
    {
        $rel = (string) ($expense['attachment_path'] ?? '');
        if ($rel === '' || !preg_match('#^expenses/\d{4}/\d{2}/[0-9a-f]{32}\.[a-z0-9]{2,5}$#', $rel)) {
            return null;   // only paths this service wrote: no traversal
        }
        $abs = storage_path('private_uploads/' . $rel);
        return is_file($abs) ? $abs : null;
    }

    /**
     * @param array<string, string> $f q, category, account, method, status, from, to
     * @return array<string, mixed>
     */
    public function search(array $f, int $page = 1, int $perPage = 25): array
    {
        [$w, $params] = $this->where($f);
        $totals = $this->db->fetch(
            "SELECT COUNT(*) AS n, COALESCE(SUM(CASE WHEN e.status = 'posted' THEN e.amount END), 0) AS total,
                    COALESCE(SUM(e.status = 'posted'), 0) AS posted
               FROM expenses e JOIN expense_categories c ON c.id = e.expense_category_id WHERE {$w}", $params
        ) ?? [];
        $total = (int) ($totals['n'] ?? 0);
        $perPage = min(100, max(5, $perPage));
        $last = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $last);
        $offset = ($page - 1) * $perPage;
        $rows = $this->db->fetchAll(
            "SELECT e.id, e.expense_date, e.description, e.amount, e.payment_method, e.reference_no, e.status, e.attachment_name,
                    c.name AS category_name, a.name AS account_name, u.full_name AS created_by_name
               FROM expenses e JOIN expense_categories c ON c.id = e.expense_category_id
               JOIN financial_accounts a ON a.id = e.financial_account_id JOIN users u ON u.id = e.created_by
              WHERE {$w} ORDER BY e.expense_date DESC, e.id DESC LIMIT {$perPage} OFFSET {$offset}", $params
        );
        return ['data' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $last, 'totals' => $totals];
    }

    /** @param array<string, string> $f @return array{0: string, 1: list<mixed>} */
    private function where(array $f): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (($f['q'] ?? '') !== '') {
            $where[] = '(e.description LIKE ? OR e.reference_no LIKE ?)';
            $like = '%' . addcslashes($f['q'], '%_\\') . '%';
            array_push($params, $like, $like);
        }
        foreach (['category' => 'e.expense_category_id', 'account' => 'e.financial_account_id'] as $k => $col) {
            if (ctype_digit((string) ($f[$k] ?? ''))) {
                $where[] = "{$col} = ?";
                $params[] = (int) $f[$k];
            }
        }
        if (array_key_exists($f['method'] ?? '', SaleService::METHODS)) {
            $where[] = 'e.payment_method = ?';
            $params[] = $f['method'];
        }
        if (in_array($f['status'] ?? '', ['posted', 'reversed'], true)) {
            $where[] = 'e.status = ?';
            $params[] = $f['status'];
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($f[$k] ?? ''))) {
                $where[] = "e.expense_date {$op} ?";
                $params[] = $f[$k];
            }
        }
        return [implode(' AND ', $where), $params];
    }

    /**
     * Expense summary: totals by category for a period (posted only), with share,
     * and the last $months months by month.
     *
     * @return array{by_category: list<array<string, mixed>>, total: string, by_month: list<array{month: string, label: string, total: string}>}
     */
    public function summary(?string $from, ?string $to, int $months = 6): array
    {
        [$w, $params] = $this->where(['from' => $from ?? '', 'to' => $to ?? '', 'status' => 'posted']);
        $rows = $this->db->fetchAll(
            "SELECT c.id, c.name, COUNT(*) AS n, SUM(e.amount) AS total
               FROM expenses e JOIN expense_categories c ON c.id = e.expense_category_id
              WHERE {$w} GROUP BY c.id, c.name ORDER BY total DESC", $params
        );
        $sum = array_sum(array_map(static fn ($r) => Money::toCents((string) $r['total']), $rows));
        foreach ($rows as &$r) {
            $r['share'] = $sum > 0 ? round(Money::toCents((string) $r['total']) / $sum * 100, 1) : 0.0;
        }
        unset($r);

        $first = (new DateTimeImmutable(substr($this->today(), 0, 8) . '01'))->modify('-' . ($months - 1) . ' months');
        $perMonth = array_column($this->db->fetchAll(
            "SELECT DATE_FORMAT(expense_date, '%Y-%m') AS ym, SUM(amount) AS total FROM expenses
              WHERE status = 'posted' AND expense_date >= ? GROUP BY ym", [$first->format('Y-m-d')]
        ), 'total', 'ym');
        $byMonth = [];
        for ($i = 0; $i < $months; $i++) {
            $m = $first->modify("+{$i} months");
            $byMonth[] = ['month' => $m->format('Y-m'), 'label' => $m->format('M Y'), 'total' => Money::fromCents(Money::toCents((string) ($perMonth[$m->format('Y-m')] ?? '0')))];
        }
        return ['by_category' => $rows, 'total' => Money::fromCents($sum), 'by_month' => $byMonth];
    }
}
