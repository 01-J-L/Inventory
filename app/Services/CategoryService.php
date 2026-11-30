<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Validator;
use App\Exceptions\ValidationException;
use DomainException;

/**
 * Product categories: add, rename, deactivate. Categories are never deleted
 * (products keep pointing at them); a deactivated one is simply not offered
 * for new products.
 */
final class CategoryService
{
    public function __construct(private Database $db)
    {
    }

    /** @return array{name: string, description: string|null} */
    private function validate(array $input, ?int $ignoreId = null): array
    {
        $v = Validator::make($input, ['name' => 'required|string|min:2|max:80', 'description' => 'nullable|string|max:255'],
            ['name' => 'Category name']);
        $errors = $v->errors();
        $data = $v->validated();
        if (!isset($errors['name'])) {
            $dupe = $this->db->fetchValue(
                'SELECT COUNT(*) FROM product_categories WHERE name = ?' . ($ignoreId ? ' AND id <> ?' : ''),
                $ignoreId ? [$data['name'], $ignoreId] : [$data['name']]
            );
            if ((int) $dupe > 0) {
                $errors['name'][] = 'A category with this name already exists.';
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        return ['name' => $data['name'], 'description' => ($data['description'] ?? null) ?: null];
    }

    public function create(array $input, int $actorId): int
    {
        $data = $this->validate($input);
        return $this->db->transaction(function (Database $db) use ($data, $actorId): int {
            $id = $db->insert('product_categories', $data);
            AuditService::log('category.created', 'product_categories', $id, null, $data, $db, $actorId);
            return $id;
        });
    }

    public function update(int $id, array $input, int $actorId): void
    {
        $data = $this->validate($input, $id);
        $this->db->transaction(function (Database $db) use ($id, $data, $actorId): void {
            $before = $db->fetch('SELECT name, description FROM product_categories WHERE id = ? FOR UPDATE', [$id])
                ?? throw new DomainException('Category not found.');
            [$old, $new] = AuditService::diff($before, $data);
            if ($new === []) {
                return;
            }
            $db->execute('UPDATE product_categories SET name = ?, description = ? WHERE id = ?', [$data['name'], $data['description'], $id]);
            AuditService::log('category.updated', 'product_categories', $id, $old, $new, $db, $actorId);
        });
    }

    public function setActive(int $id, bool $active, int $actorId): void
    {
        $this->db->transaction(function (Database $db) use ($id, $active, $actorId): void {
            $row = $db->fetch('SELECT is_active FROM product_categories WHERE id = ? FOR UPDATE', [$id])
                ?? throw new DomainException('Category not found.');
            if ((int) $row['is_active'] === (int) $active) {
                return;
            }
            $db->execute('UPDATE product_categories SET is_active = ? WHERE id = ?', [$active ? 1 : 0, $id]);
            AuditService::log($active ? 'category.activated' : 'category.deactivated', 'product_categories', $id,
                ['is_active' => (int) $row['is_active']], ['is_active' => $active ? 1 : 0], $db, $actorId);
        });
    }

    /** @return list<array<string, mixed>> with product counts */
    public function all(bool $activeOnly = false): array
    {
        return $this->db->fetchAll(
            'SELECT c.*, (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id) AS product_count
               FROM product_categories c' . ($activeOnly ? ' WHERE c.is_active = 1' : '') . ' ORDER BY c.name'
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetch('SELECT * FROM product_categories WHERE id = ?', [$id]);
    }
}
