<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Support\Money;

/**
 * Lookups and per-file memory for one import run (ImportService): existing
 * records by key, rows already seen in this file, categories created so far.
 * @internal
 */
final class ImportContext
{
    /** @var array<string, array<string, int>> */
    private array $seen = [];
    /** @var array<string, array<string, ?int>> */
    private array $cache = [];

    /** @param array<string, mixed> $options */
    public function __construct(private Database $db, public array $options, public int $actorId)
    {
    }

    /** Row number where this key was first seen in the file, or null (and remembers it). */
    public function seen(string $kind, string $key, int $rowNo): ?int
    {
        $k = mb_strtolower(trim($key));
        if (isset($this->seen[$kind][$k])) {
            return $this->seen[$kind][$k];
        }
        $this->seen[$kind][$k] = $rowNo;
        return null;
    }

    public function remember(string $kind, string $name, int $id): int
    {
        $this->cache[$kind][mb_strtolower($name)] = $id;
        return $id;
    }

    /** @return array<string, mixed>|null */
    public function productBy(string $column, string $value): ?array
    {
        if (!in_array($column, ['sku', 'barcode', 'name'], true)) {
            return null;
        }
        $value = $column === 'name' ? $value : strtoupper($value);
        return $this->db->fetch(
            "SELECT id, sku, barcode, name, description, category_id, supplier_id, unit, cost_price, selling_price, reorder_level, status
               FROM products WHERE {$column} = ? LIMIT 1",
            [$value]
        );
    }

    public function productCategory(string $name): ?int
    {
        $k = mb_strtolower($name);
        if (!array_key_exists($k, $this->cache['pcat'] ?? [])) {
            $id = $this->db->fetchValue('SELECT id FROM product_categories WHERE name = ?', [$name]);
            $this->cache['pcat'][$k] = $id === null ? null : (int) $id;
        }
        return $this->cache['pcat'][$k];
    }

    public function supplier(string $name): ?int
    {
        $id = $this->db->fetchValue("SELECT id FROM suppliers WHERE name = ? AND status = 'active'", [$name]);
        return $id === null ? null : (int) $id;
    }

    /** @return array<string, mixed>|null */
    public function partyByName(string $table, string $name): ?array
    {
        $table = $table === 'suppliers' ? 'suppliers' : 'distributors';
        return $this->db->fetch("SELECT * FROM {$table} WHERE name = ? LIMIT 1", [$name]);
    }

    public function hasMovements(int $productId): bool
    {
        return (bool) $this->db->fetchValue('SELECT 1 FROM inventory_movements WHERE product_id = ? LIMIT 1', [$productId]);
    }

    public function expenseCategory(string $name): ?int
    {
        $k = mb_strtolower($name);
        if (!array_key_exists($k, $this->cache['ecat'] ?? [])) {
            $id = $this->db->fetchValue('SELECT id FROM expense_categories WHERE name = ?', [$name]);
            $this->cache['ecat'][$k] = $id === null ? null : (int) $id;
        }
        return $this->cache['ecat'][$k];
    }

    /** Id of a posted (not reversed) expense with the same date, category, description and amount. */
    public function expenseExists(string $date, string $category, string $description, string $amount): ?int
    {
        $id = $this->db->fetchValue(
            "SELECT e.id FROM expenses e JOIN expense_categories c ON c.id = e.expense_category_id
              WHERE e.expense_date = ? AND c.name = ? AND e.description = ? AND e.amount = ? AND e.status = 'posted' LIMIT 1",
            [$date, $category, $description, Money::fromCents(Money::toCents($amount))]
        );
        return $id === null ? null : (int) $id;
    }
}
