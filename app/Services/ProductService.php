<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Validator;
use App\Exceptions\ValidationException;
use DomainException;

/**
 * Product registration and editing (Phase 6).
 *
 * Rules
 *  - SKU, barcode and name are unique; a blank SKU is generated
 *    (inventory.sku_prefix + next number, e.g. NGC-0014);
 *  - a product can only be 'active' (sellable) with a unit, cost price and
 *    selling price; the database enforces the same rule;
 *  - stock is never edited here: it changes only through stock-in, sales and
 *    authorised adjustments (InventoryService), all recorded in the ledger;
 *  - every create, edit and status change is written to the audit trail with
 *    the fields that changed (before and after), which is the product history.
 */
final class ProductService
{
    public const EDITABLE = [
        'sku', 'barcode', 'name', 'description', 'category_id', 'supplier_id',
        'unit', 'cost_price', 'selling_price', 'reorder_level', 'status',
    ];

    private const LABELS = [
        'sku' => 'SKU', 'barcode' => 'Barcode', 'name' => 'Product name', 'description' => 'Description',
        'category_id' => 'Category', 'supplier_id' => 'Supplier', 'unit' => 'Unit', 'cost_price' => 'Cost price',
        'selling_price' => 'Selling price', 'reorder_level' => 'Minimum stock level', 'status' => 'Status',
    ];

    public function __construct(private Database $db)
    {
    }

    /**
     * Validates and normalises form input. Throws ValidationException with
     * field messages, the same way controllers report other form errors.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed> clean values for EDITABLE columns
     */
    public function validate(array $input, ?int $ignoreId = null): array
    {
        $v = Validator::make($input, [
            'sku' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/'],
            'barcode' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'name' => 'required|string|min:2|max:150',
            'description' => 'nullable|string|max:2000',
            'category_id' => 'nullable|integer|min:1',
            'supplier_id' => 'nullable|integer|min:1',
            'unit' => 'nullable|string|max:20',
            'cost_price' => 'nullable|decimal:2|min:0|max:9999999',
            'selling_price' => 'nullable|decimal:2|min:0|max:9999999',
            'reorder_level' => 'required|integer|min:0|max:1000000',
            'status' => 'required|in:draft,active,inactive',
        ], self::LABELS);

        $errors = $v->errors();
        $data = $v->validated();

        $clean = [];
        foreach (self::EDITABLE as $field) {
            $value = $data[$field] ?? null;
            $clean[$field] = is_string($value) && trim($value) === '' ? null : $value;
        }
        if ($clean['sku'] !== null) {
            $clean['sku'] = strtoupper((string) $clean['sku']);
        }
        if ($clean['barcode'] !== null) {
            $clean['barcode'] = strtoupper((string) $clean['barcode']);
        }
        foreach (['category_id', 'supplier_id', 'reorder_level'] as $int) {
            $clean[$int] = $clean[$int] === null ? null : (int) $clean[$int];
        }
        foreach (['cost_price', 'selling_price'] as $money) {
            $clean[$money] = $clean[$money] === null ? null : number_format((float) $clean[$money], 2, '.', '');
        }

        // Uniqueness and references (checked here, against this service's database).
        $taken = fn (string $col, mixed $val): bool => $val !== null && (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM products WHERE {$col} = ?" . ($ignoreId ? ' AND id <> ?' : ''),
            $ignoreId ? [$val, $ignoreId] : [$val]
        ) > 0;
        if (!isset($errors['sku']) && $taken('sku', $clean['sku'])) {
            $errors['sku'][] = 'Another product already uses this SKU.';
        }
        if (!isset($errors['barcode']) && $taken('barcode', $clean['barcode'])) {
            $errors['barcode'][] = 'Another product already uses this barcode.';
        }
        if (!isset($errors['name']) && $taken('name', $clean['name'])) {
            $errors['name'][] = 'A product with this name already exists.';
        }
        if ($clean['category_id'] !== null && !isset($errors['category_id'])
            && !$this->db->fetchValue('SELECT 1 FROM product_categories WHERE id = ? AND is_active = 1', [$clean['category_id']])) {
            $errors['category_id'][] = 'Choose an active category.';
        }
        if ($clean['supplier_id'] !== null && !isset($errors['supplier_id'])
            && !$this->db->fetchValue("SELECT 1 FROM suppliers WHERE id = ? AND status = 'active'", [$clean['supplier_id']])) {
            $errors['supplier_id'][] = 'Choose an active supplier.';
        }
        if (($clean['status'] ?? null) === 'active') {
            foreach (['unit' => 'a unit', 'cost_price' => 'a cost price', 'selling_price' => 'a selling price'] as $field => $what) {
                if ($clean[$field] === null && !isset($errors[$field])) {
                    $errors[$field][] = "A product needs {$what} before it can be active (sellable).";
                }
            }
        }

        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        return $clean;
    }

    /** Next free SKU such as NGC-0014. */
    public function generateSku(): string
    {
        $prefix = (string) SettingsService::get('inventory.sku_prefix', 'NGC-');
        $rows = $this->db->fetchAll('SELECT sku FROM products WHERE sku LIKE ?', [addcslashes($prefix, '%_\\') . '%']);
        $max = 0;
        foreach ($rows as $r) {
            $suffix = substr((string) $r['sku'], strlen($prefix));
            if (ctype_digit($suffix)) {
                $max = max($max, (int) $suffix);
            }
        }
        return strtoupper($prefix) . str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    /** @param array<string, mixed> $input @return int new product id */
    public function create(array $input, int $actorId): int
    {
        $data = $this->validate($input);
        $data['sku'] ??= $this->generateSku();

        return $this->db->transaction(function (Database $db) use ($data, $actorId): int {
            $id = $db->insert('products', $data + ['created_by' => $actorId, 'updated_by' => $actorId]);
            // The first price history row is written by the database (trigger trg_products_ai_price).
            AuditService::log('product.created', 'products', $id, null, array_filter($data, static fn ($v) => $v !== null), $db, $actorId);
            return $id;
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return list<string> the fields that changed (empty if nothing changed)
     */
    public function update(int $id, array $input, int $actorId): array
    {
        $data = $this->validate($input, $id);
        $reason = trim((string) (is_scalar($input['change_reason'] ?? null) ? $input['change_reason'] : ''));
        if (mb_strlen($reason) > 255) {
            throw new ValidationException(['change_reason' => ['The reason must not exceed 255 characters.']], $input);
        }

        return $this->db->transaction(function (Database $db) use ($id, $data, $actorId, $reason): array {
            $before = $db->fetch('SELECT * FROM products WHERE id = ? FOR UPDATE', [$id])
                ?? throw new DomainException('Product not found.');
            // A blank SKU on edit keeps the current one (a SKU never changes by accident).
            if (($data['sku'] ?? null) === null || $data['sku'] === '') {
                $data['sku'] = $before['sku'];
            }
            [$old, $new] = AuditService::diff(array_intersect_key($before, $data), $data);
            if ($new === []) {
                return [];
            }
            $sets = implode(', ', array_map(static fn ($c) => "`{$c}` = :{$c}", array_keys($new)));
            // New prices apply from now on; past sales and purchases keep the price and cost frozen on their
            // own lines. The database appends the price history row itself (trigger trg_products_au_price);
            // the reason travels in a session variable, cleared straight after.
            $db->execute('SET @ngc_price_reason = ?', [$reason !== '' ? mb_substr($reason, 0, 255) : null]);
            try {
                $db->execute("UPDATE products SET {$sets}, updated_by = :updated_by WHERE id = :id", $new + ['updated_by' => $actorId, 'id' => $id]);
            } finally {
                $db->execute('SET @ngc_price_reason = NULL');
            }
            if ($reason !== '') {
                $new['change_reason'] = $reason;
            }
            AuditService::log('product.updated', 'products', $id, $old, $new, $db, $actorId);
            unset($new['change_reason']);
            return array_keys($new);
        });
    }

    public function setStatus(int $id, string $status, int $actorId): void
    {
        if (!in_array($status, ['draft', 'active', 'inactive'], true)) {
            throw new DomainException('Unknown status.');
        }
        $this->db->transaction(function (Database $db) use ($id, $status, $actorId): void {
            $p = $db->fetch('SELECT * FROM products WHERE id = ? FOR UPDATE', [$id]) ?? throw new DomainException('Product not found.');
            if ($p['status'] === $status) {
                return;
            }
            if ($status === 'active' && ($p['unit'] === null || $p['cost_price'] === null || $p['selling_price'] === null)) {
                throw new DomainException('Enter the unit, cost price and selling price before making this product active.');
            }
            $db->execute('UPDATE products SET status = ?, updated_by = ? WHERE id = ?', [$status, $actorId, $id]);
            AuditService::log('product.status_changed', 'products', $id, ['status' => $p['status']], ['status' => $status], $db, $actorId);
        });
    }

    // ------------------------------------------------------------------
    // Reading
    // ------------------------------------------------------------------

    /** @return array<string, mixed>|null product with category, supplier and user names */
    public function find(int $id): ?array
    {
        return $this->db->fetch(
            'SELECT p.*, c.name AS category_name, s.name AS supplier_name,
                    cu.full_name AS created_by_name, uu.full_name AS updated_by_name
               FROM products p
               LEFT JOIN product_categories c ON c.id = p.category_id
               LEFT JOIN suppliers s ON s.id = p.supplier_id
               LEFT JOIN users cu ON cu.id = p.created_by
               LEFT JOIN users uu ON uu.id = p.updated_by
              WHERE p.id = ?',
            [$id]
        );
    }

    /**
     * @param array<string, string> $f q, category, supplier, status, stock (ok|low|out)
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int, last_page: int}
     */
    public function search(array $f, int $page = 1, int $perPage = 20): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (($f['q'] ?? '') !== '') {
            $where[] = '(p.name LIKE ? OR p.sku LIKE ? OR p.barcode = ?)';
            $like = '%' . addcslashes($f['q'], '%_\\') . '%';
            array_push($params, $like, $like, $f['q']);
        }
        if (ctype_digit((string) ($f['category'] ?? ''))) {
            $where[] = 'p.category_id = ?';
            $params[] = (int) $f['category'];
        }
        if (ctype_digit((string) ($f['supplier'] ?? ''))) {
            $where[] = 'p.supplier_id = ?';
            $params[] = (int) $f['supplier'];
        }
        if (in_array($f['status'] ?? '', ['draft', 'active', 'inactive'], true)) {
            $where[] = 'p.status = ?';
            $params[] = $f['status'];
        } elseif (($f['status'] ?? '') === '') {
            $where[] = "p.status <> 'inactive'";      // hide archived items unless asked for
        }
        $where[] = match ($f['stock'] ?? '') {
            'out' => 'p.stock_qty = 0',
            'low' => 'p.stock_qty > 0 AND p.stock_qty <= p.reorder_level',
            'ok' => 'p.stock_qty > p.reorder_level',
            default => '1 = 1',
        };
        $sqlWhere = implode(' AND ', $where);

        $total = (int) $this->db->fetchValue("SELECT COUNT(*) FROM products p WHERE {$sqlWhere}", $params);
        $perPage = min(100, max(5, $perPage));
        $last = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $last);
        $offset = ($page - 1) * $perPage;
        $rows = $this->db->fetchAll(
            "SELECT p.id, p.sku, p.barcode, p.name, p.unit, p.cost_price, p.selling_price, p.avg_cost, p.stock_qty,
                    p.reorder_level, p.status, c.name AS category_name, s.name AS supplier_name
               FROM products p
               LEFT JOIN product_categories c ON c.id = p.category_id
               LEFT JOIN suppliers s ON s.id = p.supplier_id
              WHERE {$sqlWhere}
              ORDER BY p.name ASC LIMIT {$perPage} OFFSET {$offset}",
            $params
        );
        return ['data' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $last];
    }

    /** Every price and cost the product has had, newest first. @return list<array<string, mixed>> */
    public function priceHistory(int $id, int $limit = 50): array
    {
        return $this->db->fetchAll(
            'SELECT h.cost_price, h.selling_price, h.effective_from, h.reason, u.full_name AS user_name
               FROM product_price_history h LEFT JOIN users u ON u.id = h.changed_by
              WHERE h.product_id = ? ORDER BY h.effective_from DESC, h.id DESC LIMIT ' . max(1, min(500, $limit)),
            [$id]
        );
    }

    /**
     * The price and cost that were in force at a moment (UTC), from the history.
     *
     * @return array{cost_price: ?string, selling_price: ?string}|null null when no history is that old
     */
    public function priceAt(int $id, string $utcDateTime): ?array
    {
        return $this->db->fetch(
            'SELECT cost_price, selling_price FROM product_price_history
              WHERE product_id = ? AND effective_from <= ? ORDER BY effective_from DESC, id DESC LIMIT 1',
            [$id, $utcDateTime]
        );
    }

    /** Change history from the audit trail, newest first. @return list<array<string, mixed>> */
    public function history(int $id, int $limit = 50): array
    {
        return $this->db->fetchAll(
            "SELECT a.action, a.before_json, a.after_json, a.created_at, u.full_name AS user_name
               FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
              WHERE a.entity_type = 'products' AND a.entity_id = ?
              ORDER BY a.id DESC LIMIT " . max(1, min(200, $limit)),
            [$id]
        );
    }

    /** @return array<string, string> */
    public static function labels(): array
    {
        return self::LABELS;
    }

    /** Selling price over cost as a margin and markup, for roles allowed to see profit. */
    public static function margin(?string $cost, ?string $price): ?array
    {
        if ($cost === null || $price === null || (float) $price <= 0) {
            return null;
        }
        $profit = (float) $price - (float) $cost;
        return [
            'profit' => round($profit, 2),
            'margin_pct' => round($profit / (float) $price * 100, 1),
            'markup_pct' => (float) $cost > 0 ? round($profit / (float) $cost * 100, 1) : null,
        ];
    }
}
