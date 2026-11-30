<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Validator;
use App\Exceptions\ValidationException;
use DomainException;

/**
 * Suppliers (who Naturganic buys stock from). Never deleted: set inactive.
 * Purchases and supplier payments are added to the supplier page in Phase 7.
 */
final class SupplierService
{
    public const FIELDS = ['name', 'contact_person', 'phone', 'email', 'address', 'notes'];

    public function __construct(private Database $db)
    {
    }

    /** @return array<string, string|null> */
    private function validate(array $input, ?int $ignoreId = null): array
    {
        $v = Validator::make($input, [
            'name' => 'required|string|min:2|max:150',
            'contact_person' => 'nullable|string|max:120',
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+()\s.-]{6,30}$/'],
            'email' => 'nullable|email|max:190',
            'address' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:2000',
        ], ['name' => 'Supplier name', 'contact_person' => 'Contact person']);
        $errors = $v->errors();
        $data = $v->validated();
        if (!isset($errors['name'])) {
            $dupe = $this->db->fetchValue(
                'SELECT COUNT(*) FROM suppliers WHERE name = ?' . ($ignoreId ? ' AND id <> ?' : ''),
                $ignoreId ? [$data['name'], $ignoreId] : [$data['name']]
            );
            if ((int) $dupe > 0) {
                $errors['name'][] = 'A supplier with this name already exists.';
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        $clean = [];
        foreach (self::FIELDS as $f) {
            $val = $data[$f] ?? null;
            $clean[$f] = ($val === null || $val === '') ? null : $val;
        }
        if ($clean['email'] !== null) {
            $clean['email'] = strtolower($clean['email']);
        }
        return $clean;
    }

    public function create(array $input, int $actorId): int
    {
        $data = $this->validate($input);
        return $this->db->transaction(function (Database $db) use ($data, $actorId): int {
            $id = $db->insert('suppliers', $data + ['created_by' => $actorId]);
            AuditService::log('supplier.created', 'suppliers', $id, null, array_filter($data, static fn ($v) => $v !== null), $db, $actorId);
            return $id;
        });
    }

    public function update(int $id, array $input, int $actorId): void
    {
        $data = $this->validate($input, $id);
        $this->db->transaction(function (Database $db) use ($id, $data, $actorId): void {
            $before = $db->fetch('SELECT * FROM suppliers WHERE id = ? FOR UPDATE', [$id]) ?? throw new DomainException('Supplier not found.');
            [$old, $new] = AuditService::diff(array_intersect_key($before, $data), $data);
            if ($new === []) {
                return;
            }
            $sets = implode(', ', array_map(static fn ($c) => "`{$c}` = :{$c}", array_keys($new)));
            $db->execute("UPDATE suppliers SET {$sets} WHERE id = :id", $new + ['id' => $id]);
            AuditService::log('supplier.updated', 'suppliers', $id, $old, $new, $db, $actorId);
        });
    }

    public function setStatus(int $id, string $status, int $actorId): void
    {
        if (!in_array($status, ['active', 'inactive'], true)) {
            throw new DomainException('Unknown status.');
        }
        $this->db->transaction(function (Database $db) use ($id, $status, $actorId): void {
            $row = $db->fetch('SELECT status FROM suppliers WHERE id = ? FOR UPDATE', [$id]) ?? throw new DomainException('Supplier not found.');
            if ($row['status'] === $status) {
                return;
            }
            $db->execute('UPDATE suppliers SET status = ? WHERE id = ?', [$status, $id]);
            AuditService::log('supplier.status_changed', 'suppliers', $id, ['status' => $row['status']], ['status' => $status], $db, $actorId);
        });
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetch(
            'SELECT s.*, (SELECT COUNT(*) FROM products p WHERE p.supplier_id = s.id) AS product_count
               FROM suppliers s WHERE s.id = ?',
            [$id]
        );
    }

    /** @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int, last_page: int} */
    public function search(array $f, int $page = 1, int $perPage = 20): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (($f['q'] ?? '') !== '') {
            $where[] = '(s.name LIKE ? OR s.contact_person LIKE ? OR s.phone LIKE ? OR s.email LIKE ?)';
            $like = '%' . addcslashes($f['q'], '%_\\') . '%';
            array_push($params, $like, $like, $like, $like);
        }
        if (in_array($f['status'] ?? '', ['active', 'inactive'], true)) {
            $where[] = 's.status = ?';
            $params[] = $f['status'];
        }
        $sqlWhere = implode(' AND ', $where);
        $total = (int) $this->db->fetchValue("SELECT COUNT(*) FROM suppliers s WHERE {$sqlWhere}", $params);
        $perPage = min(100, max(5, $perPage));
        $last = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $last);
        $offset = ($page - 1) * $perPage;
        $rows = $this->db->fetchAll(
            "SELECT s.*, (SELECT COUNT(*) FROM products p WHERE p.supplier_id = s.id) AS product_count
               FROM suppliers s WHERE {$sqlWhere} ORDER BY s.name LIMIT {$perPage} OFFSET {$offset}",
            $params
        );
        return ['data' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $last];
    }

    /** @return list<array{id: int, name: string}> active suppliers for select lists */
    public function options(): array
    {
        return $this->db->fetchAll("SELECT id, name FROM suppliers WHERE status = 'active' ORDER BY name");
    }

    /** @return list<array<string, mixed>> */
    public function products(int $supplierId): array
    {
        return $this->db->fetchAll(
            'SELECT id, sku, name, unit, cost_price, stock_qty, status FROM products WHERE supplier_id = ? ORDER BY name',
            [$supplierId]
        );
    }
}
