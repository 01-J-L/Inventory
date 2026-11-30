<?php

declare(strict_types=1);

namespace App\Core;

use App\Exceptions\HttpException;
use InvalidArgumentException;
use LogicException;

/**
 * Thin table gateway. One subclass per table:
 *
 *   final class Product extends Model {
 *       protected static string $table = 'products';
 *       protected static array $fillable = ['sku', 'name', 'selling_price'];
 *   }
 *
 *   Product::find(5); Product::create([...]); Product::where(['status' => 'active']);
 *
 * Only $fillable columns can be written through create()/update(), so a
 * tampered form cannot set columns such as stock_qty or role_id.
 * Hard deletes are off by default: business records are archived, not removed.
 */
abstract class Model
{
    protected static string $table = '';

    protected static string $primaryKey = 'id';

    /** @var list<string> */
    protected static array $fillable = [];

    /** Columns maintained automatically when they exist in $timestamps. */
    protected static bool $timestamps = true;

    /** Set true only for tables whose rows may be physically deleted. */
    protected static bool $deletable = false;

    /** Column used by archive(); null if the table has none. */
    protected static ?string $statusColumn = null;

    protected static function db(): Database
    {
        return Database::instance();
    }

    protected static function table(): string
    {
        if (static::$table === '') {
            throw new LogicException(static::class . ' must define $table.');
        }
        return Database::identifier(static::$table);
    }

    protected static function pk(): string
    {
        return Database::identifier(static::$primaryKey);
    }

    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        return static::db()->fetch('SELECT * FROM ' . static::table() . ' WHERE ' . static::pk() . ' = ? LIMIT 1', [$id]);
    }

    /** @return array<string, mixed> */
    public static function findOrFail(int $id): array
    {
        return static::find($id) ?? throw new HttpException(404, 'The requested record was not found.');
    }

    /**
     * Locks the row until the surrounding transaction ends (SELECT ... FOR UPDATE).
     * Must be called inside Database::transaction().
     *
     * @return array<string, mixed>|null
     */
    public static function findForUpdate(int $id): ?array
    {
        if (!static::db()->inTransaction()) {
            throw new LogicException('findForUpdate() must run inside a transaction.');
        }
        return static::db()->fetch(
            'SELECT * FROM ' . static::table() . ' WHERE ' . static::pk() . ' = ? LIMIT 1 FOR UPDATE',
            [$id]
        );
    }

    /**
     * Equality filters joined with AND.
     *
     * @param array<string, mixed> $conditions column => value (null means IS NULL)
     * @return list<array<string, mixed>>
     */
    public static function where(array $conditions = [], ?string $orderBy = null, string $direction = 'ASC', ?int $limit = null): array
    {
        [$whereSql, $bind] = static::buildWhere($conditions);
        $sql = 'SELECT * FROM ' . static::table() . $whereSql;
        if ($orderBy !== null) {
            $sql .= ' ORDER BY ' . Database::identifier($orderBy) . ' ' . static::direction($direction);
        }
        if ($limit !== null) {
            $sql .= ' LIMIT ' . max(1, $limit);
        }
        return static::db()->fetchAll($sql, $bind);
    }

    /** @param array<string, mixed> $conditions @return array<string, mixed>|null */
    public static function firstWhere(array $conditions): ?array
    {
        return static::where($conditions, null, 'ASC', 1)[0] ?? null;
    }

    /** @param array<string, mixed> $conditions */
    public static function count(array $conditions = []): int
    {
        [$whereSql, $bind] = static::buildWhere($conditions);
        return (int) static::db()->fetchValue('SELECT COUNT(*) FROM ' . static::table() . $whereSql, $bind);
    }

    /**
     * @param array<string, mixed> $conditions
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int, last_page: int}
     */
    public static function paginate(int $page = 1, int $perPage = 20, array $conditions = [], ?string $orderBy = null, string $direction = 'DESC'): array
    {
        $perPage = min(100, max(1, $perPage));
        $total = static::count($conditions);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);

        [$whereSql, $bind] = static::buildWhere($conditions);
        $order = Database::identifier($orderBy ?? static::$primaryKey) . ' ' . static::direction($direction);
        $offset = ($page - 1) * $perPage;
        $rows = static::db()->fetchAll(
            'SELECT * FROM ' . static::table() . $whereSql . " ORDER BY {$order} LIMIT {$perPage} OFFSET {$offset}",
            $bind
        );

        return ['data' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $lastPage];
    }

    /** @param array<string, mixed> $data @return int new id */
    public static function create(array $data): int
    {
        $row = static::onlyFillable($data);
        if (static::$timestamps) {
            $now = gmdate('Y-m-d H:i:s');
            $row['created_at'] ??= $now;
            $row['updated_at'] ??= $now;
        }
        return static::db()->insert(static::$table, $row);
    }

    /** @param array<string, mixed> $data @return int affected rows */
    public static function update(int $id, array $data): int
    {
        $row = static::onlyFillable($data);
        if (static::$timestamps) {
            $row['updated_at'] = gmdate('Y-m-d H:i:s');
        }
        if ($row === []) {
            return 0;
        }
        $sets = [];
        foreach (array_keys($row) as $col) {
            $sets[] = Database::identifier($col) . ' = :' . $col;
        }
        $row['__id'] = $id;
        return static::db()->execute(
            'UPDATE ' . static::table() . ' SET ' . implode(', ', $sets) . ' WHERE ' . static::pk() . ' = :__id',
            $row
        );
    }

    /** Soft-retires a record by setting its status column. */
    public static function archive(int $id, string $status = 'inactive'): int
    {
        if (static::$statusColumn === null) {
            throw new LogicException(static::class . ' has no status column to archive with.');
        }
        $col = Database::identifier(static::$statusColumn);
        return static::db()->execute(
            'UPDATE ' . static::table() . " SET {$col} = ? WHERE " . static::pk() . ' = ?',
            [$status, $id]
        );
    }

    public static function delete(int $id): int
    {
        if (!static::$deletable) {
            throw new LogicException(static::class . ' records cannot be deleted; archive or reverse them instead.');
        }
        return static::db()->execute('DELETE FROM ' . static::table() . ' WHERE ' . static::pk() . ' = ?', [$id]);
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    protected static function onlyFillable(array $data): array
    {
        return array_intersect_key($data, array_flip(static::$fillable));
    }

    /**
     * @param array<string, mixed> $conditions
     * @return array{0: string, 1: array<string, mixed>}
     */
    protected static function buildWhere(array $conditions): array
    {
        if ($conditions === []) {
            return ['', []];
        }
        $parts = [];
        $bind = [];
        $i = 0;
        foreach ($conditions as $col => $value) {
            $quoted = Database::identifier((string) $col);
            if ($value === null) {
                $parts[] = "{$quoted} IS NULL";
            } else {
                $key = 'w' . $i++;
                $parts[] = "{$quoted} = :{$key}";
                $bind[$key] = $value;
            }
        }
        return [' WHERE ' . implode(' AND ', $parts), $bind];
    }

    private static function direction(string $direction): string
    {
        $d = strtoupper($direction);
        if ($d !== 'ASC' && $d !== 'DESC') {
            throw new InvalidArgumentException('Sort direction must be ASC or DESC.');
        }
        return $d;
    }
}
