<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Validator;
use App\Exceptions\ValidationException;
use App\Support\Money;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;

/**
 * Inventory summary, valuation, movement history and stock adjustments.
 *
 * Every stock change is one inventory_movements row (who, when, why, how
 * many). The database triggers keep products.stock_qty equal to the ledger
 * and refuse anything that would make stock negative, so this service cannot
 * corrupt stock even if it had a bug.
 *
 * Average cost (Q6 default: moving weighted average): stock coming in at a
 * known unit cost updates products.avg_cost as
 *     new_avg = (stock x old_avg + qty x unit_cost) / (stock + qty)
 * Stock going out leaves the average unchanged. Sales (Phase 8) freeze the
 * average cost onto each sale line, so past profit never changes.
 */
final class InventoryService
{
    public const ADJUST_TYPES = [
        'opening' => 'Opening stock (first count)',
        'adjustment_in' => 'Add stock (count correction, found items)',
        'adjustment_out' => 'Remove stock (damaged, expired, lost, count correction)',
        'count' => 'Set to a physical count (records the difference)',
    ];

    public const MOVEMENT_LABELS = [
        'opening' => 'Opening stock',
        'purchase' => 'Stock-in (purchase)',
        'purchase_reversal' => 'Purchase reversed',
        'sale' => 'Sale',
        'void_return' => 'Sale voided (returned)',
        'adjustment_in' => 'Adjustment (added)',
        'adjustment_out' => 'Adjustment (removed)',
    ];

    /** @param \Closure|null $clock returns "now" (tests) */
    public function __construct(private Database $db, private ?\Closure $clock = null)
    {
    }

    /**
     * Records an authorised stock adjustment.
     *
     * @param array<string, mixed> $input product_id, type, qty, reason, unit_cost (optional)
     * @return int movement id
     */
    public function adjust(array $input, int $actorId): int
    {
        if (($input['type'] ?? null) === 'count') {
            return $this->count($input, $actorId);
        }
        $v = Validator::make($input, [
            'product_id' => 'required|integer|min:1',
            'type' => 'required|in:opening,adjustment_in,adjustment_out',
            'qty' => 'required|integer|min:1|max:1000000',
            'reason' => 'required|string|min:3|max:255',
            'unit_cost' => 'nullable|decimal:4|min:0|max:9999999',
        ], ['product_id' => 'Product', 'type' => 'Adjustment type', 'qty' => 'Quantity', 'reason' => 'Reason', 'unit_cost' => 'Unit cost']);
        if ($v->fails()) {
            throw new ValidationException($v->errors(), $input);
        }
        $d = $v->validated();
        $productId = (int) $d['product_id'];
        $qty = (int) $d['qty'];
        $type = (string) $d['type'];
        $unitCost = isset($d['unit_cost']) && $d['unit_cost'] !== null ? (float) $d['unit_cost'] : null;

        return $this->db->transaction(function (Database $db) use ($productId, $qty, $type, $unitCost, $d, $actorId): int {
            $p = $db->fetch('SELECT id, name, status, stock_qty, avg_cost, cost_price FROM products WHERE id = ? FOR UPDATE', [$productId])
                ?? throw new DomainException('Product not found.');
            if ($p['status'] === 'inactive') {
                throw new DomainException('This product is inactive. Reactivate it before adjusting its stock.');
            }
            $stock = (int) $p['stock_qty'];
            $avg = (float) $p['avg_cost'];

            if ($type === 'opening') {
                $moves = (int) $db->fetchValue('SELECT COUNT(*) FROM inventory_movements WHERE product_id = ?', [$productId]);
                if ($moves > 0) {
                    throw new DomainException('Opening stock can only be recorded once, before any other movement. Use "Add stock" instead.');
                }
            }
            if ($type === 'adjustment_out' && $qty > $stock) {
                throw new DomainException("Only {$stock} in stock; cannot remove {$qty}.");
            }

            $incoming = $type !== 'adjustment_out';
            if ($incoming && $unitCost === null) {
                // Unknown cost: value the units at the current average (or the listed cost).
                $unitCost = $avg > 0 ? $avg : ($p['cost_price'] !== null ? (float) $p['cost_price'] : null);
            }

            $movementId = $db->insert('inventory_movements', [
                'product_id' => $productId,
                'movement_type' => $type,
                'qty_change' => $incoming ? $qty : -$qty,
                'unit_cost' => $incoming ? ($unitCost === null ? null : number_format($unitCost, 4, '.', '')) : number_format($avg, 4, '.', ''),
                'source_type' => 'adjustment',
                'reason' => trim((string) $d['reason']),
                'created_by' => $actorId,
                'created_at' => $this->clock
                    ? ($this->clock)()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')
                    : gmdate('Y-m-d H:i:s'),
            ]);

            $newAvg = $avg;
            if ($incoming && $unitCost !== null) {
                $newAvg = self::weightedAverage($stock, $avg, $qty, $unitCost);
                $db->execute('UPDATE products SET avg_cost = ? WHERE id = ?', [number_format($newAvg, 4, '.', ''), $productId]);
            }

            AuditService::log('inventory.adjusted', 'products', $productId, ['stock_qty' => $stock, 'avg_cost' => round($avg, 4)], [
                'type' => $type,
                'qty' => $incoming ? $qty : -$qty,
                'stock_qty' => $incoming ? $stock + $qty : $stock - $qty,
                'avg_cost' => round($newAvg, 4),
                'reason' => trim((string) $d['reason']),
                'movement_id' => $movementId,
            ], $db, $actorId);

            return $movementId;
        });
    }

    /**
     * Physical count: the counted quantity replaces the stock on record.
     * The difference is recorded as one adjustment (in or out) whose reason
     * keeps the expected quantity, the counted quantity and the variance
     * (variance = expected - counted; positive means units are missing).
     * Earlier movements are never touched.
     *
     * @param array<string, mixed> $input product_id, counted_qty, reason
     * @return int movement id
     */
    public function count(array $input, int $actorId): int
    {
        // The adjustment form sends the counted quantity in its quantity box.
        if (!isset($input['counted_qty']) || $input['counted_qty'] === '') {
            $input['counted_qty'] = $input['qty'] ?? null;
        }
        $v = Validator::make($input, [
            'product_id' => 'required|integer|min:1',
            'counted_qty' => 'required|integer|min:0|max:1000000',
            'reason' => 'required|string|min:3|max:180',
        ], ['product_id' => 'Product', 'counted_qty' => 'Counted quantity', 'reason' => 'Reason']);
        if ($v->fails()) {
            throw new ValidationException($v->errors(), $input);
        }
        $d = $v->validated();
        $productId = (int) $d['product_id'];
        $counted = (int) $d['counted_qty'];

        return $this->db->transaction(function (Database $db) use ($productId, $counted, $d, $actorId): int {
            $p = $db->fetch('SELECT id, name, status, stock_qty FROM products WHERE id = ? FOR UPDATE', [$productId])
                ?? throw new DomainException('Product not found.');
            $expected = (int) $p['stock_qty'];
            $variance = $expected - $counted;
            if ($variance === 0) {
                throw new DomainException("The count matches the stock on record ({$expected}). Nothing was recorded.");
            }
            $reason = sprintf('Physical count: expected %d, counted %d, variance %+d. %s', $expected, $counted, $variance, trim((string) $d['reason']));
            $movementId = $this->adjust([
                'product_id' => (string) $productId,
                'type' => $variance > 0 ? 'adjustment_out' : 'adjustment_in',
                'qty' => (string) abs($variance),
                'reason' => mb_substr($reason, 0, 255),
            ], $actorId);
            AuditService::log('inventory.counted', 'products', $productId, ['stock_qty' => $expected], [
                'counted_qty' => $counted, 'variance' => $variance, 'movement_id' => $movementId, 'reason' => trim((string) $d['reason']),
            ], $db, $actorId);
            return $movementId;
        });
    }

    /**
     * Moving weighted average after units come in, to 4 decimals.
     * Computed in whole 1/10,000 pesos (integers), so no float rounding drift.
     */
    public static function weightedAverage(int $stock, float|string $avg, int $qty, float|string $unitCost): float
    {
        $total = $stock + $qty;
        $avg4 = Money::toUnits4($avg);
        if ($total <= 0) {
            return $avg4 / 10000;
        }
        $new4 = Money::divRound($stock * $avg4 + $qty * Money::toUnits4($unitCost), $total);
        return $new4 / 10000;
    }

    /**
     * Inventory summary with filters and totals for everything that matches.
     *
     * @param array<string, string> $f q, category, stock (ok|low|out), status
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int, last_page: int, totals: array<string, mixed>}
     */
    public function summary(array $f, int $page = 1, int $perPage = 25): array
    {
        $where = ["p.status <> 'inactive'"];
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
        if (in_array($f['status'] ?? '', ['draft', 'active'], true)) {
            $where[] = 'p.status = ?';
            $params[] = $f['status'];
        }
        $where[] = match ($f['stock'] ?? '') {
            'out' => 'p.stock_qty = 0',
            'low' => 'p.stock_qty > 0 AND p.stock_qty <= p.reorder_level',
            'ok' => 'p.stock_qty > p.reorder_level',
            default => '1 = 1',
        };
        $sqlWhere = implode(' AND ', $where);

        $totals = $this->db->fetch(
            "SELECT COUNT(*) AS products, COALESCE(SUM(p.stock_qty), 0) AS units,
                    COALESCE(SUM(ROUND(p.stock_qty * p.avg_cost, 2)), 0) AS cost_value,
                    COALESCE(SUM(ROUND(p.stock_qty * COALESCE(p.selling_price, 0), 2)), 0) AS retail_value,
                    COALESCE(SUM(p.stock_qty = 0), 0) AS out_count,
                    COALESCE(SUM(p.stock_qty > 0 AND p.stock_qty <= p.reorder_level), 0) AS low_count
               FROM products p WHERE {$sqlWhere}",
            $params
        ) ?? [];

        $total = (int) ($totals['products'] ?? 0);
        $perPage = min(100, max(5, $perPage));
        $last = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $last);
        $offset = ($page - 1) * $perPage;

        $rows = $this->db->fetchAll(
            "SELECT p.id, p.sku, p.name, p.unit, p.status, p.stock_qty, p.reorder_level, p.avg_cost, p.selling_price,
                    ROUND(p.stock_qty * p.avg_cost, 2) AS cost_value,
                    ROUND(p.stock_qty * COALESCE(p.selling_price, 0), 2) AS retail_value,
                    c.name AS category_name,
                    (SELECT MAX(m.created_at) FROM inventory_movements m WHERE m.product_id = p.id) AS last_movement_at
               FROM products p LEFT JOIN product_categories c ON c.id = p.category_id
              WHERE {$sqlWhere}
              ORDER BY (p.stock_qty = 0) DESC, (p.stock_qty <= p.reorder_level) DESC, p.name ASC
              LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        return ['data' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $last, 'totals' => $totals];
    }

    /**
     * Stock movement history (the ledger) with filters.
     *
     * @param array<string, string> $f product, type, from, to (local dates), q
     * @return array{data: list<array<string, mixed>>, total: int, page: int, per_page: int, last_page: int}
     */
    public function movements(array $f, int $page = 1, int $perPage = 25, string $timezone = 'Asia/Manila'): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (ctype_digit((string) ($f['product'] ?? ''))) {
            $where[] = 'm.product_id = ?';
            $params[] = (int) $f['product'];
        }
        if (array_key_exists($f['type'] ?? '', self::MOVEMENT_LABELS)) {
            $where[] = 'm.movement_type = ?';
            $params[] = $f['type'];
        }
        if (($f['q'] ?? '') !== '') {
            $where[] = '(p.name LIKE ? OR p.sku LIKE ? OR m.reason LIKE ?)';
            $like = '%' . addcslashes($f['q'], '%_\\') . '%';
            array_push($params, $like, $like, $like);
        }
        $tz = new DateTimeZone($timezone);
        $utc = new DateTimeZone('UTC');
        foreach (['from' => '>=', 'to' => '<'] as $key => $op) {
            $date = (string) ($f[$key] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && ($d = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz)) !== false) {
                if ($key === 'to') {
                    $d = $d->modify('+1 day');
                }
                $where[] = "m.created_at {$op} ?";
                $params[] = $d->setTimezone($utc)->format('Y-m-d H:i:s');
            }
        }
        $sqlWhere = implode(' AND ', $where);
        $total = (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM inventory_movements m JOIN products p ON p.id = m.product_id WHERE {$sqlWhere}", $params
        );
        $perPage = min(100, max(5, $perPage));
        $last = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $last);
        $offset = ($page - 1) * $perPage;
        $rows = $this->db->fetchAll(
            "SELECT m.id, m.created_at, m.movement_type, m.qty_change, m.balance_after, m.unit_cost, m.reason, m.source_type, m.source_id,
                    p.id AS product_id, p.sku, p.name AS product_name, p.unit, u.full_name AS user_name
               FROM inventory_movements m
               JOIN products p ON p.id = m.product_id
               JOIN users u ON u.id = m.created_by
              WHERE {$sqlWhere}
              ORDER BY m.id DESC LIMIT {$perPage} OFFSET {$offset}",
            $params
        );
        return ['data' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $last];
    }

    /** @return list<array{id: int, sku: string, name: string, unit: string|null, stock_qty: int, status: string}> */
    public function adjustableProducts(): array
    {
        return $this->db->fetchAll(
            "SELECT p.id, p.sku, p.name, p.unit, p.stock_qty, p.status, p.avg_cost,
                    (SELECT COUNT(*) FROM inventory_movements m WHERE m.product_id = p.id) AS movement_count
               FROM products p WHERE p.status <> 'inactive' ORDER BY p.name"
        );
    }

    public static function stockState(int $stock, int $reorder): string
    {
        return $stock === 0 ? 'out' : ($stock <= $reorder ? 'low' : 'ok');
    }
}
