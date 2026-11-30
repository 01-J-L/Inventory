<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Builds the role-specific dashboard for the inventory system.
 *
 * A widget is computed only when the role holds its permission, so data a
 * role may not see is never even queried (not merely hidden in the page):
 *
 *   inventory     inventory.view       products, stock, low/out-of-stock
 *   purchases     purchases.view       recent stock-in (peso amounts only with reports.view)
 *   movements     inventory.view       most recent stock movements
 *   tasks         per item             things that need attention, each gated by its own permission
 *
 * "Today" and "this month" follow the business time zone (Asia/Manila);
 * the database stores UTC, so day boundaries are converted before querying.
 */
final class DashboardService
{
    private DateTimeImmutable $now;

    private DateTimeZone $tz;

    /** @param list<string> $permissions */
    public function __construct(
        private Database $db,
        private array $permissions,
        ?DateTimeImmutable $now = null,
        string $timezone = 'Asia/Manila',
    ) {
        $this->tz = new DateTimeZone($timezone);
        $this->now = ($now ?? new DateTimeImmutable('now'))->setTimezone($this->tz);
    }

    private function can(string ...$codes): bool
    {
        return array_intersect($codes, $this->permissions) !== [];
    }

    /** @return array<string, mixed> */
    public function build(): array
    {
        $out = ['generated_at' => $this->now->format('Y-m-d H:i'), 'today_label' => $this->now->format('l, F j, Y')];
        if ($this->can('inventory.view')) {
            $out['inventory'] = $this->inventory();
            $out['movements'] = $this->movements();
        }
        if ($this->can('purchases.view')) {
            $out['purchases'] = $this->purchases();
        }
        $out['tasks'] = $this->tasks();
        return $out;
    }

    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function inventory(): array
    {
        $s = $this->db->fetch(
            "SELECT COUNT(*) AS products,
                    COALESCE(SUM(status = 'active'), 0) AS active,
                    COALESCE(SUM(status = 'draft'), 0) AS draft,
                    COALESCE(SUM(stock_qty), 0) AS stock_qty,
                    COALESCE(SUM(status = 'active' AND stock_qty > 0 AND stock_qty <= reorder_level), 0) AS low_stock,
                    COALESCE(SUM(status = 'active' AND stock_qty = 0), 0) AS out_of_stock
               FROM products WHERE status <> 'inactive'"
        ) ?? [];
        $low = $this->db->fetchAll(
            "SELECT sku, name, unit, stock_qty, reorder_level
               FROM products
              WHERE status = 'active' AND stock_qty <= reorder_level
              ORDER BY stock_qty ASC, name ASC LIMIT 6"
        );
        return ['stats' => array_map('intval', $s), 'low_items' => $low];
    }

    /** @return list<array<string, mixed>> */
    private function movements(): array
    {
        return $this->db->fetchAll(
            "SELECT m.movement_type, m.qty_change, m.created_at, m.reason,
                    p.sku, p.name, p.unit
               FROM inventory_movements m
               JOIN products p ON p.id = m.product_id
              ORDER BY m.created_at DESC, m.id DESC LIMIT 6"
        );
    }

    /** @return array<string, mixed> */
    private function purchases(): array
    {
        $showMoney = $this->can('reports.view');
        $rows = $this->db->fetchAll(
            'SELECT p.id, p.po_number, p.purchase_date, p.status, s.name AS supplier,
                    COUNT(i.id) AS line_count, COALESCE(SUM(i.qty), 0) AS units' . ($showMoney ? ', p.total' : '') . '
               FROM purchases p
               JOIN suppliers s ON s.id = p.supplier_id
               LEFT JOIN purchase_items i ON i.purchase_id = p.id
              GROUP BY p.id
              ORDER BY p.purchase_date DESC, p.id DESC LIMIT 5'
        );
        return ['recent' => $rows, 'show_money' => $showMoney];
    }

    /**
     * @return list<array{tone: string, text: string, route: string|null}>
     */
    private function tasks(): array
    {
        $tasks = [];
        $add = static function (string $tone, string $text, ?string $route = null) use (&$tasks): void {
            $tasks[] = ['tone' => $tone, 'text' => $text, 'route' => $route];
        };

        if ($this->can('items.manage')) {
            $draft = (int) $this->db->fetchValue("SELECT COUNT(*) FROM products WHERE status = 'draft'");
            if ($draft > 0) {
                $add('warning', "{$draft} product" . ($draft === 1 ? '' : 's') . ' still need a cost price, selling price and unit before they can be tracked.', 'products.index');
            }
        }
        if ($this->can('inventory.view')) {
            $out = (int) $this->db->fetchValue("SELECT COUNT(*) FROM products WHERE status = 'active' AND stock_qty = 0");
            if ($out > 0) {
                $add('danger', "{$out} active product" . ($out === 1 ? ' is' : 's are') . ' out of stock.', 'inventory.index');
            }
            $low = (int) $this->db->fetchValue("SELECT COUNT(*) FROM products WHERE status = 'active' AND stock_qty > 0 AND stock_qty <= reorder_level");
            if ($low > 0) {
                $add('warning', "{$low} product" . ($low === 1 ? ' is' : 's are') . ' at or below the reorder level.', 'inventory.index');
            }
        }
        if ($this->can('users.view')) {
            $locked = (int) $this->db->fetchValue('SELECT COUNT(*) FROM users WHERE is_active = 1 AND locked_until > UTC_TIMESTAMP()');
            if ($locked > 0) {
                $add('danger', "{$locked} account" . ($locked === 1 ? ' is' : 's are') . ' locked after failed sign-ins.', 'users.index');
            }
            $requests = (int) $this->db->fetchValue(
                "SELECT COUNT(*) FROM audit_logs WHERE action = 'password_reset.requested' AND entity_id IS NOT NULL AND created_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY"
            );
            if ($requests > 0) {
                $add('info', "{$requests} password-reset request" . ($requests === 1 ? '' : 's') . ' in the last 7 days.', 'users.index');
            }
        }
        if ($this->can('settings.view')) {
            $address = (string) $this->db->fetchValue("SELECT setting_value FROM system_settings WHERE setting_key = 'company.address'");
            if (trim($address) === '') {
                $add('info', 'The business address is not set yet.', 'settings.index');
            }
        }
        return $tasks;
    }
}
