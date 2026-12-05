<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Support\Money;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Reports. Every report returns the same structure, so one page shows it and
 * the same data is printed and exported:
 *
 *   ['title', 'subtitle', 'columns' => [[key, label, type]], 'rows', 'totals' (row|null),
 *    'cards' => [[label, value, type]], 'notes' => [string]]
 *
 * Column types: text, int, money, pct, date, datetime.
 * Money is returned as "1234.50" strings (exact centavos), never floats.
 *
 * Rules shared by all sales figures (same as the rest of the system):
 *   voided sales are excluded; cost and profit come from the frozen sale
 *   lines; net sales = Σ qty × price − line discounts − order discounts;
 *   gross profit = net sales − cost. Business dates are Manila dates.
 */
final class ReportService
{
    /** slug => [title, group, permission, description] */
    public const REPORTS = [
        'sales-daily' => ['Daily sales', 'Sales', 'reports.view', 'Sales count, units, discounts, net sales, cost, profit and collections per day.'],
        'sales-weekly' => ['Weekly sales', 'Sales', 'reports.view', 'Sales performance grouped by week.'],
        'sales-monthly' => ['Monthly sales', 'Sales', 'reports.view', 'Sales performance grouped by month.'],
        'gross-profit' => ['Gross profit', 'Sales', 'reports.view', 'Net sales, cost and profit by product, category or month.'],
        'distributor-profit' => ['Distributor profit', 'Sales', 'reports.view', 'Sales, cost, profit, margin and balance owed per distributor.'],
        'inventory-valuation' => ['Inventory valuation', 'Inventory', 'reports.view', 'Stock on hand at average cost and at selling price.'],
        'stock-movement' => ['Stock movement', 'Inventory', 'reports.view', 'Opening, received, sold, adjusted and closing quantity per product.'],
        'purchases' => ['Purchases', 'Purchasing', 'reports.view', 'Stock-in by purchase, supplier or product.'],
        'expenses' => ['Expenses', 'Finance', 'reports.view', 'Posted expenses by category, account or individually.'],
        'financial-summary' => ['Financial summary', 'Finance', 'reports.view', 'Income statement, cash movement and business position.'],
        'user-activity' => ['User activity', 'Audit', 'audit.view', 'Sign-ins, failed attempts and work recorded per user.'],
    ];

    private int $offset;   // seconds east of UTC for the business time zone (Manila: +28,800, no daylight saving)

    public function __construct(
        private Database $db,
        private ?Closure $clock = null,
        private string $timezone = 'Asia/Manila',
    ) {
        $this->offset = (new DateTimeZone($timezone))->getOffset($this->now());
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock ? ($this->clock)() : new DateTimeImmutable('now');
    }

    public function today(): string
    {
        return $this->now()->setTimezone(new DateTimeZone($this->timezone))->format('Y-m-d');
    }

    public static function exists(string $slug): bool
    {
        return isset(self::REPORTS[$slug]);
    }

    public static function permission(string $slug): string
    {
        return self::REPORTS[$slug][2] ?? 'reports.view';
    }

    // =================================================================
    // Filters
    // =================================================================

    /** Default date range for a report. @return array{0: string, 1: string} */
    public function defaultRange(string $slug): array
    {
        $today = new DateTimeImmutable($this->today());
        return [$today->format('Y-m-01'), $today->format('Y-m-d')];
    }

    /**
     * Cleans the query string into known filters, with the report's default
     * dates when none (or invalid ones) are given.
     *
     * @param array<string, mixed> $q
     * @return array<string, string>
     */
    public function normalise(string $slug, array $q): array
    {
        $f = [];
        foreach (['from', 'to'] as $k) {
            $v = is_string($q[$k] ?? null) ? $q[$k] : '';
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
            if ($d !== false && $d->format('Y-m-d') === $v) {
                $f[$k] = $v;
            }
        }
        [$df, $dt] = $this->defaultRange($slug);
        $f['from'] ??= $df;
        $f['to'] ??= $dt;
        if ($f['from'] > $f['to']) {
            [$f['from'], $f['to']] = [$f['to'], $f['from']];
        }
        foreach (['category', 'product', 'distributor', 'supplier', 'account', 'user', 'cashier'] as $k) {
            if (is_string($q[$k] ?? null) && ctype_digit($q[$k])) {
                $f[$k] = $q[$k];
            }
        }
        $allowed = [
            'customer' => ['walk_in', 'distributor'], 'group' => ['product', 'category', 'month', 'purchase', 'supplier', 'detail', 'account'],
            'status' => ['active', 'draft', 'inactive', 'all', 'completed', 'reversed'], 'stock' => ['ok', 'low', 'out'],
            'type' => ['distributor', 'direct'], 'role' => ['warehouse', 'finance', 'owner', 'admin'],
        ];
        foreach ($allowed as $k => $values) {
            if (is_string($q[$k] ?? null) && in_array($q[$k], $values, true)) {
                $f[$k] = $q[$k];
            }
        }
        if (is_string($q['q'] ?? null) && trim($q['q']) !== '') {
            $f['q'] = mb_substr(trim($q['q']), 0, 100);
        }
        return $f;
    }

    /** UTC bounds [from 00:00 Manila, the day after "to" 00:00 Manila). @return array{0: string, 1: string} */
    private function utcRange(array $f): array
    {
        foreach (['from', 'to'] as $k) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($f[$k] ?? ''))) {
                throw new \DomainException('Choose valid dates.');   // callers validate; this is the last line of defence
            }
        }
        $tz = new DateTimeZone($this->timezone);
        $utc = new DateTimeZone('UTC');
        $a = (new DateTimeImmutable($f['from'], $tz))->setTimezone($utc)->format('Y-m-d H:i:s');
        $b = (new DateTimeImmutable($f['to'], $tz))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
        return [$a, $b];
    }

    /** Local (Manila) version of a UTC DATETIME column, as SQL. */
    private function local(string $column): string
    {
        return "({$column} + INTERVAL {$this->offset} SECOND)";
    }

    // =================================================================
    // Dispatcher
    // =================================================================

    /** @param array<string, string> $f normalised filters @return array<string, mixed> */
    public function run(string $slug, array $f): array
    {
        $r = match ($slug) {
            'sales-daily' => $this->sales($f, 'day'),
            'sales-weekly' => $this->sales($f, 'week'),
            'sales-monthly' => $this->sales($f, 'month'),
            'gross-profit' => $this->grossProfit($f),
            'distributor-profit' => $this->distributorProfit($f),
            'inventory-valuation' => $this->inventoryValuation($f),
            'stock-movement' => $this->stockMovement($f),
            'purchases' => $this->purchases($f),
            'expenses' => $this->expenses($f),
            'financial-summary' => $this->financialSummary($f),
            'user-activity' => $this->userActivity($f),
            default => throw new InvalidArgumentException("Unknown report: {$slug}"),
        };
        $out = $r + [
            'slug' => $slug,
            'title' => self::REPORTS[$slug][0],
            'subtitle' => $this->periodLabel($f),
            'cards' => [],
            'notes' => [],
            'totals' => null,
        ];
        // MAIN / KMB: every figure above comes from the active business only (the views filter it);
        // say which one on screen, on paper and in exports.
        $out['business'] = \App\Core\Business::code($this->db);
        $out['subtitle'] .= ' · ' . $out['business'];
        return $out;
    }

    private function periodLabel(array $f): string
    {
        $a = new DateTimeImmutable($f['from']);
        $b = new DateTimeImmutable($f['to']);
        return $f['from'] === $f['to'] ? $a->format('F j, Y') : $a->format('M j, Y') . ' – ' . $b->format('M j, Y');
    }

    // =================================================================
    // Sales (daily / weekly / monthly)
    // =================================================================

    /** Shared WHERE for sale-line based figures. @return array{0: string, 1: list<mixed>, 2: bool} [sql, params, lineFiltered] */
    private function saleWhere(array $f): array
    {
        [$a, $b] = $this->utcRange($f);
        $w = "o.status = 'completed' AND o.order_date >= ? AND o.order_date < ?";
        $p = [$a, $b];
        if (isset($f['customer'])) {
            $w .= ' AND o.customer_type = ?';
            $p[] = $f['customer'];
        }
        if (isset($f['distributor'])) {
            $w .= ' AND o.distributor_id = ?';
            $p[] = (int) $f['distributor'];
        }
        if (isset($f['cashier'])) {
            $w .= ' AND o.created_by = ?';
            $p[] = (int) $f['cashier'];
        }
        $lineFiltered = false;
        if (isset($f['product'])) {
            $w .= ' AND i.product_id = ?';
            $p[] = (int) $f['product'];
            $lineFiltered = true;
        }
        if (isset($f['category'])) {
            $w .= ' AND p.category_id = ?';
            $p[] = (int) $f['category'];
            $lineFiltered = true;
        }
        return [$w, $p, $lineFiltered];
    }

    private function periodExpr(string $grain, string $column): string
    {
        $l = $this->local($column);
        return match ($grain) {
            'day' => "DATE({$l})",
            'week' => "DATE(DATE_SUB(DATE({$l}), INTERVAL WEEKDAY({$l}) DAY))",
            default => "DATE_FORMAT({$l}, '%Y-%m-01')",
        };
    }

    /** All period keys between the filter dates, so empty days show as zero. @return list<string> */
    private function periods(array $f, string $grain): array
    {
        $start = new DateTimeImmutable($f['from']);
        $end = new DateTimeImmutable($f['to']);
        $start = match ($grain) {
            'week' => $start->modify('monday this week'),
            'month' => $start->modify('first day of this month'),
            default => $start,
        };
        $step = ['day' => '+1 day', 'week' => '+1 week', 'month' => '+1 month'][$grain];
        $out = [];
        for ($d = $start; $d <= $end && count($out) < 800; $d = $d->modify($step)) {
            $out[] = $d->format('Y-m-d');
        }
        return $out;
    }

    private function periodName(string $key, string $grain): string
    {
        $d = new DateTimeImmutable($key);
        return match ($grain) {
            'day' => $d->format('D, M j, Y'),
            'week' => $d->format('M j') . ' – ' . $d->modify('+6 days')->format('M j, Y'),
            default => $d->format('F Y'),
        };
    }

    /** @return array<string, mixed> */
    private function sales(array $f, string $grain): array
    {
        [$w, $p, $lineFiltered] = $this->saleWhere($f);
        $period = $this->periodExpr($grain, 'o.order_date');
        $lines = array_column($this->db->fetchAll(
            "SELECT {$period} AS period, COUNT(DISTINCT o.id) AS orders, SUM(i.qty) AS units,
                    SUM(i.qty * i.unit_price) AS gross, SUM(i.discount) AS line_disc, SUM(i.line_total) AS line_net, SUM(i.line_cost) AS cost
               FROM sales_orders o JOIN sales_order_items i ON i.sales_order_id = o.id JOIN products p ON p.id = i.product_id
              WHERE {$w} GROUP BY period", $p
        ), null, 'period');

        // Order-level figures: only meaningful when not filtering by product or category.
        $orders = [];
        $collected = [];
        if (!$lineFiltered) {
            [$a, $b] = $this->utcRange($f);
            $ow = "o.status = 'completed' AND o.order_date >= ? AND o.order_date < ?";
            $op = [$a, $b];
            $pw = "pm.status = 'posted' AND pm.payment_date >= ? AND pm.payment_date < ?";
            $pp = [$a, $b];
            foreach (['customer' => 'customer_type', 'distributor' => 'distributor_id', 'cashier' => 'created_by'] as $k => $col) {
                if (isset($f[$k])) {
                    $ow .= " AND o.{$col} = ?";
                    $op[] = $f[$k];
                }
            }
            if (isset($f['distributor'])) {
                $pw .= ' AND (pm.distributor_id = ? OR so.distributor_id = ?)';
                array_push($pp, (int) $f['distributor'], (int) $f['distributor']);
            }
            if (isset($f['customer'])) {
                $pw .= $f['customer'] === 'walk_in' ? " AND so.customer_type = 'walk_in'" : ' AND (so.customer_type = \'distributor\' OR pm.sales_order_id IS NULL)';
            }
            if (isset($f['cashier'])) {
                $pw .= ' AND pm.created_by = ?';
                $pp[] = (int) $f['cashier'];
            }
            $orders = array_column($this->db->fetchAll(
                "SELECT {$period} AS period, SUM(o.order_discount) AS order_disc, SUM(o.total) AS net FROM sales_orders o WHERE {$ow} GROUP BY period", $op
            ), null, 'period');
            $pPeriod = $this->periodExpr($grain, 'pm.payment_date');
            $collected = array_column($this->db->fetchAll(
                "SELECT {$pPeriod} AS period, SUM(pm.amount) AS amount FROM payments pm LEFT JOIN sales_orders so ON so.id = pm.sales_order_id WHERE {$pw} GROUP BY period", $pp
            ), 'amount', 'period');
        }
        $voided = [];
        [$a, $b] = $this->utcRange($f);
        foreach ($this->db->fetchAll(
            "SELECT {$this->periodExpr($grain, 'o.voided_at')} AS period, COUNT(*) AS n FROM sales_orders o
              WHERE o.status = 'voided' AND o.voided_at >= ? AND o.voided_at < ? GROUP BY period", [$a, $b]
        ) as $v) {
            $voided[$v['period']] = (int) $v['n'];
        }

        $rows = [];
        $t = ['orders' => 0, 'units' => 0, 'gross' => 0, 'disc' => 0, 'net' => 0, 'cost' => 0, 'collected' => 0, 'voided' => 0];
        foreach ($this->periods($f, $grain) as $key) {
            $l = $lines[$key] ?? null;
            $gross = Money::toCents((string) ($l['gross'] ?? '0'));
            $disc = Money::toCents((string) ($l['line_disc'] ?? '0')) + ($lineFiltered ? 0 : Money::toCents((string) ($orders[$key]['order_disc'] ?? '0')));
            $net = $gross - $disc;
            $cost = Money::toCents((string) ($l['cost'] ?? '0'));
            $coll = Money::toCents((string) ($collected[$key] ?? '0'));
            $row = [
                'period' => $this->periodName($key, $grain),
                'orders' => (int) ($l['orders'] ?? 0),
                'units' => (int) ($l['units'] ?? 0),
                'gross' => Money::fromCents($gross),
                'discounts' => Money::fromCents($disc),
                'net' => Money::fromCents($net),
                'cost' => Money::fromCents($cost),
                'profit' => Money::fromCents($net - $cost),
                'margin' => $net > 0 ? round(($net - $cost) / $net * 100, 1) : null,
            ];
            if (!$lineFiltered) {
                $row['collected'] = Money::fromCents($coll);
                $row['voided'] = $voided[$key] ?? 0;
            }
            $rows[] = $row;
            $t['orders'] += $row['orders'];
            $t['units'] += $row['units'];
            $t['gross'] += $gross;
            $t['disc'] += $disc;
            $t['net'] += $net;
            $t['cost'] += $cost;
            $t['collected'] += $coll;
            $t['voided'] += $voided[$key] ?? 0;
        }
        $columns = [
            ['period', ['day' => 'Day', 'week' => 'Week', 'month' => 'Month'][$grain], 'text'],
            ['orders', 'Sales', 'int'], ['units', 'Units', 'int'], ['gross', 'Gross sales', 'money'], ['discounts', 'Discounts', 'money'],
            ['net', 'Net sales', 'money'], ['cost', 'Cost', 'money'], ['profit', 'Gross profit', 'money'], ['margin', 'Margin', 'pct'],
        ];
        if (!$lineFiltered) {
            $columns[] = ['collected', 'Collected', 'money'];
            $columns[] = ['voided', 'Voided', 'int'];
        }
        $totals = [
            'period' => 'Total', 'orders' => $t['orders'], 'units' => $t['units'], 'gross' => Money::fromCents($t['gross']),
            'discounts' => Money::fromCents($t['disc']), 'net' => Money::fromCents($t['net']), 'cost' => Money::fromCents($t['cost']),
            'profit' => Money::fromCents($t['net'] - $t['cost']), 'margin' => $t['net'] > 0 ? round(($t['net'] - $t['cost']) / $t['net'] * 100, 1) : null,
        ];
        if (!$lineFiltered) {
            $totals['collected'] = Money::fromCents($t['collected']);
            $totals['voided'] = $t['voided'];
        }
        $notes = ['Voided sales are excluded from the figures; the Voided column counts sales voided in each period.',
            'Cost is the average cost frozen on each sale line, so past profit never changes.'];
        if ($lineFiltered) {
            $notes[] = 'Filtered by product or category: order-level discounts cannot be split by product and are not included; "Collected" is not shown.';
        } else {
            $notes[] = 'Collected = payments received in the period (including payments for earlier sales and on account), so it can differ from net sales.';
        }
        // Note: a sale counts once per period even when it has several lines; "Sales" counts orders.
        return [
            'columns' => $columns, 'rows' => $rows, 'totals' => $totals, 'notes' => $notes,
            'cards' => [
                ['Net sales', $totals['net'], 'money'], ['Gross profit', $totals['profit'], 'money'], ['Margin', $totals['margin'], 'pct'],
                $lineFiltered ? ['Units sold', $totals['units'], 'int'] : ['Collected', $totals['collected'], 'money'],
            ],
        ];
    }

    // =================================================================
    // Gross profit
    // =================================================================

    /** @return array<string, mixed> */
    private function grossProfit(array $f): array
    {
        [$w, $p, $lineFiltered] = $this->saleWhere($f);
        $group = $f['group'] ?? 'product';
        if (!in_array($group, ['product', 'category', 'month'], true)) {
            $group = 'product';
        }
        [$key, $label] = match ($group) {
            'category' => ['COALESCE(c.id, 0)', "COALESCE(c.name, '(no category)')"],
            'month' => [$this->periodExpr('month', 'o.order_date'), $this->periodExpr('month', 'o.order_date')],
            default => ['p.id', "CONCAT(p.name, ' (', p.sku, ')')"],
        };
        $rows = $this->db->fetchAll(
            "SELECT {$key} AS k, {$label} AS label, SUM(i.qty) AS units, SUM(i.line_total) AS line_net, SUM(i.line_cost) AS cost
               FROM sales_orders o JOIN sales_order_items i ON i.sales_order_id = o.id JOIN products p ON p.id = i.product_id
               LEFT JOIN product_categories c ON c.id = p.category_id
              WHERE {$w} GROUP BY k, label ORDER BY " . ($group === 'month' ? 'k' : 'SUM(i.line_total) - SUM(i.line_cost) DESC, label'),
            $p
        );
        // Order discounts: per month they belong to the month; per product/category they are shown on their own line.
        [$a, $b] = $this->utcRange($f);
        $odWhere = "o.status = 'completed' AND o.order_date >= ? AND o.order_date < ?";
        $odParams = [$a, $b];
        foreach (['customer' => 'customer_type', 'distributor' => 'distributor_id', 'cashier' => 'created_by'] as $k => $col) {
            if (isset($f[$k])) {
                $odWhere .= " AND o.{$col} = ?";
                $odParams[] = $f[$k];
            }
        }
        $odByMonth = [];
        $orderDiscounts = 0;
        if (!$lineFiltered) {
            foreach ($this->db->fetchAll("SELECT {$this->periodExpr('month', 'o.order_date')} AS k, SUM(o.order_discount) AS d FROM sales_orders o WHERE {$odWhere} GROUP BY k", $odParams) as $r) {
                $odByMonth[$r['k']] = Money::toCents((string) $r['d']);
                $orderDiscounts += Money::toCents((string) $r['d']);
            }
        }
        $out = [];
        $tn = $tc = $tu = 0;
        foreach ($rows as $r) {
            $net = Money::toCents((string) $r['line_net']) - ($group === 'month' ? ($odByMonth[$r['k']] ?? 0) : 0);
            $cost = Money::toCents((string) $r['cost']);
            $out[] = [
                'item' => $group === 'month' ? (new DateTimeImmutable((string) $r['label']))->format('F Y') : (string) $r['label'],
                'units' => (int) $r['units'], 'net' => Money::fromCents($net), 'cost' => Money::fromCents($cost),
                'profit' => Money::fromCents($net - $cost), 'margin' => $net > 0 ? round(($net - $cost) / $net * 100, 1) : null,
            ];
            $tn += $net;
            $tc += $cost;
            $tu += (int) $r['units'];
        }
        if ($group !== 'month' && $orderDiscounts > 0) {
            $out[] = ['item' => 'Order discounts (not split by product)', 'units' => null, 'net' => Money::fromCents(-$orderDiscounts), 'cost' => '0.00',
                'profit' => Money::fromCents(-$orderDiscounts), 'margin' => null];
            $tn -= $orderDiscounts;
        }
        $totals = ['item' => 'Total', 'units' => $tu, 'net' => Money::fromCents($tn), 'cost' => Money::fromCents($tc),
            'profit' => Money::fromCents($tn - $tc), 'margin' => $tn > 0 ? round(($tn - $tc) / $tn * 100, 1) : null];
        return [
            'columns' => [[ 'item', ['product' => 'Product', 'category' => 'Category', 'month' => 'Month'][$group], 'text'], ['units', 'Units', 'int'],
                ['net', 'Net sales', 'money'], ['cost', 'Cost', 'money'], ['profit', 'Gross profit', 'money'], ['margin', 'Margin', 'pct']],
            'rows' => $out, 'totals' => $totals,
            'cards' => [['Net sales', $totals['net'], 'money'], ['Cost of goods sold', $totals['cost'], 'money'], ['Gross profit', $totals['profit'], 'money'], ['Margin', $totals['margin'], 'pct']],
            'notes' => array_values(array_filter([
                'Cost is the average cost frozen on each sale line at the moment of sale.',
                $lineFiltered ? 'Filtered by product or category: order-level discounts are not included.' : null,
            ])),
        ];
    }

    // =================================================================
    // Distributor profit
    // =================================================================

    /** @return array<string, mixed> */
    private function distributorProfit(array $f): array
    {
        $o = (new DistributorService($this->db, $this->clock, $this->timezone))->overview([
            'from' => $f['from'], 'to' => $f['to'], 'type' => $f['type'] ?? '', 'q' => $f['q'] ?? '', 'status' => 'active',
        ]);
        $rows = array_map(static fn ($r) => [
            'name' => $r['name'] . ($r['distributor_type'] === 'direct' ? ' (direct)' : ''), 'orders' => (int) $r['orders'], 'units' => (int) $r['units'],
            'sales' => Money::fromCents(Money::toCents((string) $r['sales'])), 'cost' => Money::fromCents(Money::toCents((string) $r['cost'])),
            'profit' => Money::fromCents(Money::toCents((string) $r['profit'])), 'margin' => $r['margin'],
            'balance' => Money::fromCents(Money::toCents((string) $r['balance'])),
        ], $o['rows']);
        $w = $o['walk_in'];
        $rows[] = ['name' => 'Walk-in customers', 'orders' => (int) $w['orders'], 'units' => (int) $w['units'], 'sales' => Money::fromCents(Money::toCents((string) $w['sales'])),
            'cost' => Money::fromCents(Money::toCents((string) $w['cost'])), 'profit' => Money::fromCents(Money::toCents((string) $w['profit'])), 'margin' => $w['margin'], 'balance' => null];
        $sum = static fn (string $k): int => array_sum(array_map(static fn ($r) => Money::toCents((string) ($r[$k] ?? '0')), $rows));
        $totals = ['name' => 'Total', 'orders' => array_sum(array_column($rows, 'orders')), 'units' => array_sum(array_column($rows, 'units')),
            'sales' => Money::fromCents($sum('sales')), 'cost' => Money::fromCents($sum('cost')), 'profit' => Money::fromCents($sum('profit')),
            'margin' => $sum('sales') > 0 ? round($sum('profit') / $sum('sales') * 100, 1) : null, 'balance' => Money::fromCents($sum('balance'))];
        return [
            'columns' => [['name', 'Customer', 'text'], ['orders', 'Sales', 'int'], ['units', 'Units', 'int'], ['sales', 'Net sales', 'money'],
                ['cost', 'Cost', 'money'], ['profit', 'Gross profit', 'money'], ['margin', 'Margin', 'pct'], ['balance', 'Balance (all time)', 'money']],
            'rows' => $rows, 'totals' => $totals,
            'cards' => [['Net sales', $totals['sales'], 'money'], ['Gross profit', $totals['profit'], 'money'], ['Margin', $totals['margin'], 'pct'], ['Owed by distributors', $o['totals']['receivable'], 'money']],
            'notes' => ['Active distributors. Profit = net sales − cost frozen at the time of sale; voided sales excluded.',
                'Balance = all completed sales − all payments, regardless of the dates chosen; negative means credit on account.'],
        ];
    }

    // =================================================================
    // Inventory
    // =================================================================

    /** @return array<string, mixed> */
    private function inventoryValuation(array $f): array
    {
        $w = ['1 = 1'];
        $p = [];
        $status = $f['status'] ?? '';
        if (in_array($status, ['active', 'draft', 'inactive'], true)) {
            $w[] = 'p.status = ?';
            $p[] = $status;
        } elseif ($status !== 'all') {
            $w[] = "p.status <> 'inactive'";
        }
        if (isset($f['category'])) {
            $w[] = 'p.category_id = ?';
            $p[] = (int) $f['category'];
        }
        if (isset($f['product'])) {
            $w[] = 'p.id = ?';
            $p[] = (int) $f['product'];
        }
        if (isset($f['q'])) {
            $w[] = '(p.name LIKE ? OR p.sku LIKE ? OR p.barcode LIKE ?)';
            $like = '%' . addcslashes($f['q'], '%_\\') . '%';
            array_push($p, $like, $like, $like);
        }
        $stock = $f['stock'] ?? '';
        if ($stock === 'out') {
            $w[] = 'p.stock_qty <= 0';
        } elseif ($stock === 'low') {
            $w[] = 'p.stock_qty > 0 AND p.stock_qty <= p.reorder_level';
        } elseif ($stock === 'ok') {
            $w[] = 'p.stock_qty > p.reorder_level';
        }
        $rows = $this->db->fetchAll(
            "SELECT p.sku, p.name, p.status, COALESCE(c.name, '') AS category, p.unit, p.stock_qty, p.reorder_level, p.avg_cost, p.selling_price
               FROM products p LEFT JOIN product_categories c ON c.id = p.category_id
              WHERE " . implode(' AND ', $w) . ' ORDER BY c.name, p.name', $p
        );
        $out = [];
        $tq = $tc = $tr = 0;
        foreach ($rows as $r) {
            $qty = (int) $r['stock_qty'];
            $cost = Money::lineCostCents($qty, Money::toUnits4((string) $r['avg_cost']));   // ROUND(qty × avg, 2), same as every other inventory total
            $retail = $r['selling_price'] !== null ? $qty * Money::toCents((string) $r['selling_price']) : null;
            $out[] = [
                'sku' => $r['sku'], 'name' => $r['name'] . ($r['status'] !== 'active' ? ' (' . $r['status'] . ')' : ''), 'category' => $r['category'],
                'qty' => $qty, 'avg_cost' => number_format((float) $r['avg_cost'], 2, '.', ''), 'cost_value' => Money::fromCents($cost),
                'price' => $r['selling_price'] !== null ? (string) $r['selling_price'] : null, 'retail_value' => $retail !== null ? Money::fromCents($retail) : null,
                'margin' => $retail !== null && $retail > 0 ? round(($retail - $cost) / $retail * 100, 1) : null,
            ];
            $tq += $qty;
            $tc += $cost;
            $tr += $retail ?? 0;
        }
        $totals = ['sku' => 'Total', 'name' => count($out) . ' products', 'category' => '', 'qty' => $tq, 'avg_cost' => null, 'cost_value' => Money::fromCents($tc),
            'price' => null, 'retail_value' => Money::fromCents($tr), 'margin' => $tr > 0 ? round(($tr - $tc) / $tr * 100, 1) : null];
        return [
            'subtitle' => 'As of ' . (new DateTimeImmutable($this->today()))->format('F j, Y'),
            'columns' => [['sku', 'SKU', 'text'], ['name', 'Product', 'text'], ['category', 'Category', 'text'], ['qty', 'In stock', 'int'],
                ['avg_cost', 'Average cost', 'money'], ['cost_value', 'Value at cost', 'money'], ['price', 'Selling price', 'money'],
                ['retail_value', 'Value at selling price', 'money'], ['margin', 'Potential margin', 'pct']],
            'rows' => $out, 'totals' => $totals,
            'cards' => [['Units in stock', $tq, 'int'], ['Value at cost', $totals['cost_value'], 'money'], ['Value at selling price', $totals['retail_value'], 'money'], ['Potential margin', $totals['margin'], 'pct']],
            'notes' => array_values(array_filter(['Current stock (this report ignores the dates). Value at cost uses the moving average cost.',
                'Products without a selling price (drafts) have no value at selling price.',
                $this->hiddenInactiveStockNote($status)])),
        ];
    }

    /** Inactive products are hidden by default; say so when they still hold stock, so totals reconcile with the financial summary. */
    private function hiddenInactiveStockNote(string $status): ?string
    {
        if (in_array($status, ['all', 'inactive'], true)) {
            return null;
        }
        $r = $this->db->fetch("SELECT COALESCE(SUM(stock_qty), 0) AS units, COALESCE(SUM(ROUND(stock_qty * avg_cost, 2)), 0) AS value FROM products WHERE status = 'inactive' AND stock_qty > 0");
        if ($r === null || (int) $r['units'] === 0) {
            return null;
        }
        return 'Not shown: ' . number_format((int) $r['units']) . ' units in inactive products, worth ' . Money::fromCents(Money::toCents((string) $r['value']))
            . ' at cost. Choose status "All" to include them; the financial summary always includes them.';
    }

    /** @return array<string, mixed> */
    private function stockMovement(array $f): array
    {
        [$a, $b] = $this->utcRange($f);
        $w = ['1 = 1'];
        $p = [$a, $a, $b, $a, $b, $a, $b, $a, $b, $a, $b, $a, $b, $a, $b, $b];
        if (isset($f['category'])) {
            $w[] = 'p.category_id = ?';
            $p[] = (int) $f['category'];
        }
        if (isset($f['product'])) {
            $w[] = 'p.id = ?';
            $p[] = (int) $f['product'];
        }
        if (($f['status'] ?? '') !== 'all') {
            $w[] = "p.status <> 'inactive'";
        }
        $rows = $this->db->fetchAll(
            "SELECT p.sku, p.name, COALESCE(c.name, '') AS category,
                    COALESCE(SUM(CASE WHEN m.created_at < ? THEN m.qty_change END), 0) AS opening,
                    COALESCE(SUM(CASE WHEN m.created_at >= ? AND m.created_at < ? AND m.movement_type IN ('opening') THEN m.qty_change END), 0) AS opening_count,
                    COALESCE(SUM(CASE WHEN m.created_at >= ? AND m.created_at < ? AND m.movement_type = 'purchase' THEN m.qty_change END), 0) AS purchased,
                    COALESCE(SUM(CASE WHEN m.created_at >= ? AND m.created_at < ? AND m.movement_type = 'purchase_reversal' THEN m.qty_change END), 0) AS purchase_rev,
                    COALESCE(SUM(CASE WHEN m.created_at >= ? AND m.created_at < ? AND m.movement_type = 'sale' THEN m.qty_change END), 0) AS sold,
                    COALESCE(SUM(CASE WHEN m.created_at >= ? AND m.created_at < ? AND m.movement_type = 'void_return' THEN m.qty_change END), 0) AS returned,
                    COALESCE(SUM(CASE WHEN m.created_at >= ? AND m.created_at < ? AND m.movement_type = 'adjustment_in' THEN m.qty_change END), 0) AS adj_in,
                    COALESCE(SUM(CASE WHEN m.created_at >= ? AND m.created_at < ? AND m.movement_type = 'adjustment_out' THEN m.qty_change END), 0) AS adj_out,
                    COALESCE(SUM(CASE WHEN m.created_at < ? THEN m.qty_change END), 0) AS closing
               FROM products p
               LEFT JOIN product_categories c ON c.id = p.category_id
               LEFT JOIN inventory_movements m ON m.product_id = p.id
              WHERE " . implode(' AND ', $w) . '
              GROUP BY p.id, p.sku, p.name, c.name ORDER BY c.name, p.name', $p
        );
        $keys = ['opening', 'opening_count', 'purchased', 'purchase_rev', 'sold', 'returned', 'adj_in', 'adj_out', 'closing'];
        $out = [];
        $t = array_fill_keys($keys, 0);
        foreach ($rows as $r) {
            $row = ['sku' => $r['sku'], 'name' => $r['name'], 'category' => $r['category']];
            foreach ($keys as $k) {
                $row[$k] = (int) $r[$k];
                $t[$k] += (int) $r[$k];
            }
            $out[] = $row;
        }
        return [
            'columns' => [['sku', 'SKU', 'text'], ['name', 'Product', 'text'], ['category', 'Category', 'text'], ['opening', 'Opening', 'int'],
                ['opening_count', 'Opening count', 'int'], ['purchased', 'Received', 'int'], ['purchase_rev', 'Stock-in reversed', 'int'], ['sold', 'Sold', 'int'],
                ['returned', 'Returned (voids)', 'int'], ['adj_in', 'Adjusted in', 'int'], ['adj_out', 'Adjusted out', 'int'], ['closing', 'Closing', 'int']],
            'rows' => $out,
            'totals' => ['sku' => 'Total', 'name' => count($out) . ' products', 'category' => ''] + $t,
            'cards' => [['Received', $t['purchased'] + $t['purchase_rev'], 'int'], ['Sold', -$t['sold'] - $t['returned'], 'int'],
                ['Net adjustments', $t['adj_in'] + $t['adj_out'] + $t['opening_count'], 'int'], ['Closing stock', $t['closing'], 'int']],
            'notes' => ['Quantities from the stock ledger. Opening + every column in the period = closing, for each product.',
                'Removals are shown as negative numbers. "Opening count" is a first stock count entered in the period.'],
        ];
    }

    // =================================================================
    // Purchases
    // =================================================================

    /** @return array<string, mixed> */
    private function purchases(array $f): array
    {
        $group = in_array($f['group'] ?? '', ['supplier', 'product'], true) ? $f['group'] : 'purchase';
        $w = ['pu.purchase_date BETWEEN ? AND ?'];
        $p = [$f['from'], $f['to']];
        $status = $f['status'] ?? 'completed';
        if (in_array($status, ['completed', 'reversed'], true)) {
            $w[] = 'pu.status = ?';
            $p[] = $status;
        }
        if (isset($f['supplier'])) {
            $w[] = 'pu.supplier_id = ?';
            $p[] = (int) $f['supplier'];
        }
        $itemFilter = '';
        $ip = [];
        if (isset($f['product'])) {
            $itemFilter .= ' AND it.product_id = ?';
            $ip[] = (int) $f['product'];
        }
        if (isset($f['category'])) {
            $itemFilter .= ' AND pr.category_id = ?';
            $ip[] = (int) $f['category'];
        }
        $where = implode(' AND ', $w);
        $notes = ['Amounts after line and purchase discounts. ' . ($status === 'reversed' ? 'Reversed purchases only.' : 'Reversed purchases are excluded unless chosen.')];

        if ($group === 'product') {
            $rows = $this->db->fetchAll(
                "SELECT pr.sku, pr.name, SUM(it.qty) AS qty, SUM(it.line_total) AS amount, SUM(it.line_total) / SUM(it.qty) AS avg_cost, COUNT(DISTINCT pu.id) AS purchases
                   FROM purchases pu JOIN purchase_items it ON it.purchase_id = pu.id JOIN products pr ON pr.id = it.product_id
                  WHERE {$where} {$itemFilter} GROUP BY pr.id, pr.sku, pr.name ORDER BY amount DESC", array_merge($p, $ip)
            );
            $out = array_map(static fn ($r) => ['sku' => $r['sku'], 'name' => $r['name'], 'purchases' => (int) $r['purchases'], 'qty' => (int) $r['qty'],
                'amount' => Money::fromCents(Money::toCents((string) $r['amount'])), 'avg_cost' => number_format((float) $r['avg_cost'], 2, '.', '')], $rows);
            $amt = array_sum(array_map(static fn ($r) => Money::toCents($r['amount']), $out));
            $notes[] = 'By product: line amounts after line discounts, before any whole-purchase discount.';
            return [
                'columns' => [['sku', 'SKU', 'text'], ['name', 'Product', 'text'], ['purchases', 'Purchases', 'int'], ['qty', 'Units received', 'int'],
                    ['amount', 'Amount', 'money'], ['avg_cost', 'Average unit cost', 'money']],
                'rows' => $out, 'totals' => ['sku' => 'Total', 'name' => '', 'purchases' => null, 'qty' => array_sum(array_column($out, 'qty')), 'amount' => Money::fromCents($amt), 'avg_cost' => null],
                'cards' => [['Units received', array_sum(array_column($out, 'qty')), 'int'], ['Amount', Money::fromCents($amt), 'money']],
                'notes' => $notes,
            ];
        }

        $exists = $itemFilter !== '' ? " AND EXISTS (SELECT 1 FROM purchase_items it JOIN products pr ON pr.id = it.product_id WHERE it.purchase_id = pu.id {$itemFilter})" : '';
        $params = array_merge($p, $ip);
        if ($group === 'supplier') {
            $rows = $this->db->fetchAll(
                "SELECT s.name, COUNT(*) AS purchases, SUM(pu.total) AS total, SUM(pu.amount_paid) AS paid,
                        (SELECT COALESCE(SUM(i.qty), 0) FROM purchase_items i JOIN purchases x ON x.id = i.purchase_id WHERE x.supplier_id = s.id AND x.purchase_date BETWEEN ? AND ?" . ($status !== 'all' ? ' AND x.status = pu.status' : '') . ") AS units
                   FROM purchases pu JOIN suppliers s ON s.id = pu.supplier_id
                  WHERE {$where} {$exists} GROUP BY s.id, s.name, pu.status ORDER BY total DESC",
                array_merge([$f['from'], $f['to']], $params)
            );
            $out = array_map(static fn ($r) => ['name' => $r['name'], 'purchases' => (int) $r['purchases'], 'units' => (int) $r['units'],
                'total' => Money::fromCents(Money::toCents((string) $r['total'])), 'paid' => Money::fromCents(Money::toCents((string) $r['paid'])),
                'balance' => Money::fromCents(Money::toCents((string) $r['total']) - Money::toCents((string) $r['paid']))], $rows);
            $cols = [['name', 'Supplier', 'text'], ['purchases', 'Purchases', 'int'], ['units', 'Units', 'int'], ['total', 'Total', 'money'], ['paid', 'Paid on purchases', 'money'], ['balance', 'Unpaid', 'money']];
            $first = 'name';
            $notes[] = 'Unpaid is per purchase; deposits to a supplier not tied to a purchase are shown on the supplier page and in the financial summary.';
        } else {
            $rows = $this->db->fetchAll(
                "SELECT pu.po_number, pu.purchase_date, s.name AS supplier, pu.supplier_invoice_no, pu.total, pu.amount_paid, pu.status, u.full_name AS recorded_by,
                        (SELECT COALESCE(SUM(i.qty), 0) FROM purchase_items i WHERE i.purchase_id = pu.id) AS units
                   FROM purchases pu JOIN suppliers s ON s.id = pu.supplier_id JOIN users u ON u.id = pu.created_by
                  WHERE {$where} {$exists} ORDER BY pu.purchase_date, pu.id LIMIT 5000", $params
            );
            $out = array_map(static fn ($r) => ['po' => $r['po_number'] . ($r['status'] === 'reversed' ? ' (reversed)' : ''), 'date' => $r['purchase_date'], 'supplier' => $r['supplier'],
                'invoice' => (string) ($r['supplier_invoice_no'] ?? ''), 'units' => (int) $r['units'], 'total' => (string) $r['total'], 'paid' => (string) $r['amount_paid'],
                'balance' => Money::fromCents(Money::toCents((string) $r['total']) - Money::toCents((string) $r['amount_paid'])), 'recorded_by' => $r['recorded_by']], $rows);
            $cols = [['po', 'Reference', 'text'], ['date', 'Date', 'date'], ['supplier', 'Supplier', 'text'], ['invoice', 'Supplier invoice', 'text'], ['units', 'Units', 'int'],
                ['total', 'Total', 'money'], ['paid', 'Paid', 'money'], ['balance', 'Unpaid', 'money'], ['recorded_by', 'Recorded by', 'text']];
            $first = 'po';
        }
        $sum = static fn (string $k): int => array_sum(array_map(static fn ($r) => Money::toCents((string) $r[$k]), $out));
        $totals = array_fill_keys(array_column($cols, 0), null);
        $totals[$first] = 'Total';
        $totals['units'] = array_sum(array_column($out, 'units'));
        foreach (['total', 'paid', 'balance'] as $k) {
            $totals[$k] = Money::fromCents($sum($k));
        }
        if (isset($totals['purchases'])) {
            $totals['purchases'] = array_sum(array_column($out, 'purchases'));
        }
        return [
            'columns' => $cols, 'rows' => $out, 'totals' => $totals, 'notes' => $notes,
            'cards' => [['Purchases', $group === 'supplier' ? array_sum(array_column($out, 'purchases')) : count($out), 'int'], ['Total', $totals['total'], 'money'],
                ['Paid', $totals['paid'], 'money'], ['Unpaid', $totals['balance'], 'money']],
        ];
    }

    // =================================================================
    // Expenses
    // =================================================================

    /** @return array<string, mixed> */
    private function expenses(array $f): array
    {
        $group = in_array($f['group'] ?? '', ['account', 'detail'], true) ? $f['group'] : 'category';
        $w = "e.status = 'posted' AND e.expense_date BETWEEN ? AND ?";
        $p = [$f['from'], $f['to']];
        foreach (['category' => 'e.expense_category_id', 'account' => 'e.financial_account_id'] as $k => $col) {
            if (isset($f[$k])) {
                $w .= " AND {$col} = ?";
                $p[] = (int) $f[$k];
            }
        }
        if (isset($f['q'])) {
            $w .= ' AND (e.description LIKE ? OR e.reference_no LIKE ?)';
            $like = '%' . addcslashes($f['q'], '%_\\') . '%';
            array_push($p, $like, $like);
        }
        if ($group === 'detail') {
            $rows = $this->db->fetchAll(
                "SELECT e.expense_date, c.name AS category, e.description, e.payment_method, e.reference_no, a.name AS account, e.amount, u.full_name AS recorded_by,
                        IF(e.attachment_path IS NULL, 'No', 'Yes') AS doc
                   FROM expenses e JOIN expense_categories c ON c.id = e.expense_category_id JOIN financial_accounts a ON a.id = e.financial_account_id JOIN users u ON u.id = e.created_by
                  WHERE {$w} ORDER BY e.expense_date, e.id LIMIT 5000", $p
            );
            $out = array_map(static fn ($r) => ['date' => $r['expense_date'], 'category' => $r['category'], 'description' => $r['description'],
                'method' => SaleService::METHODS[$r['payment_method']] ?? $r['payment_method'], 'reference' => (string) ($r['reference_no'] ?? ''), 'account' => $r['account'],
                'amount' => (string) $r['amount'], 'doc' => $r['doc'], 'recorded_by' => $r['recorded_by']], $rows);
            $total = array_sum(array_map(static fn ($r) => Money::toCents($r['amount']), $out));
            return [
                'columns' => [['date', 'Date', 'date'], ['category', 'Category', 'text'], ['description', 'Description', 'text'], ['method', 'Method', 'text'],
                    ['reference', 'Reference', 'text'], ['account', 'Paid from', 'text'], ['amount', 'Amount', 'money'], ['doc', 'Document', 'text'], ['recorded_by', 'Recorded by', 'text']],
                'rows' => $out,
                'totals' => ['date' => null, 'category' => 'Total', 'description' => count($out) . ' expenses', 'method' => null, 'reference' => null, 'account' => null, 'amount' => Money::fromCents($total), 'doc' => null, 'recorded_by' => null],
                'cards' => [['Total expenses', Money::fromCents($total), 'money'], ['Expenses', count($out), 'int']],
                'notes' => ['Posted expenses; reversed ones are excluded.'],
            ];
        }
        [$key, $label] = $group === 'account' ? ['a.id', 'a.name'] : ['c.id', 'c.name'];
        $rows = $this->db->fetchAll(
            "SELECT {$label} AS name, COUNT(*) AS n, SUM(e.amount) AS total
               FROM expenses e JOIN expense_categories c ON c.id = e.expense_category_id JOIN financial_accounts a ON a.id = e.financial_account_id
              WHERE {$w} GROUP BY {$key}, {$label} ORDER BY total DESC", $p
        );
        $sum = array_sum(array_map(static fn ($r) => Money::toCents((string) $r['total']), $rows));
        $out = array_map(static fn ($r) => ['name' => $r['name'], 'n' => (int) $r['n'], 'total' => Money::fromCents(Money::toCents((string) $r['total'])),
            'share' => $sum > 0 ? round(Money::toCents((string) $r['total']) / $sum * 100, 1) : null], $rows);
        return [
            'columns' => [['name', $group === 'account' ? 'Paid from' : 'Category', 'text'], ['n', 'Expenses', 'int'], ['total', 'Amount', 'money'], ['share', 'Share', 'pct']],
            'rows' => $out,
            'totals' => ['name' => 'Total', 'n' => array_sum(array_column($out, 'n')), 'total' => Money::fromCents($sum), 'share' => $sum > 0 ? 100.0 : null],
            'cards' => [['Total expenses', Money::fromCents($sum), 'money'], ['Expenses', array_sum(array_column($out, 'n')), 'int']],
            'notes' => ['Posted expenses; reversed ones are excluded.'],
        ];
    }

    // =================================================================
    // Financial summary
    // =================================================================

    /** @return array<string, mixed> */
    private function financialSummary(array $f): array
    {
        [$a, $b] = $this->utcRange($f);
        $s = $this->db->fetch(
            "SELECT COALESCE(SUM(o.total), 0) AS net,
                    COALESCE((SELECT SUM(i.line_cost) FROM sales_order_items i JOIN sales_orders x ON x.id = i.sales_order_id
                               WHERE x.status = 'completed' AND x.order_date >= ? AND x.order_date < ?), 0) AS cogs
               FROM sales_orders o WHERE o.status = 'completed' AND o.order_date >= ? AND o.order_date < ?", [$a, $b, $a, $b]
        ) ?? [];
        $net = Money::toCents((string) $s['net']);
        $cogs = Money::toCents((string) $s['cogs']);
        $exp = $this->db->fetchAll(
            "SELECT c.name, SUM(e.amount) AS total FROM expenses e JOIN expense_categories c ON c.id = e.expense_category_id
              WHERE e.status = 'posted' AND e.expense_date BETWEEN ? AND ? GROUP BY c.id, c.name ORDER BY total DESC", [$f['from'], $f['to']]
        );
        $expTotal = array_sum(array_map(static fn ($r) => Money::toCents((string) $r['total']), $exp));

        $opening = Money::toCents((string) $this->db->fetchValue("SELECT COALESCE(SUM(IF(direction = 'in', amount, -amount)), 0) FROM funds_transactions WHERE txn_date < ?", [$f['from']]));
        $flows = $this->db->fetchAll(
            "SELECT txn_type, direction, SUM(amount) AS amount FROM funds_transactions WHERE txn_date BETWEEN ? AND ? AND txn_type <> 'transfer'
              GROUP BY txn_type, direction ORDER BY direction, amount DESC", [$f['from'], $f['to']]
        );
        $closing = Money::toCents((string) $this->db->fetchValue("SELECT COALESCE(SUM(IF(direction = 'in', amount, -amount)), 0) FROM funds_transactions WHERE txn_date <= ?", [$f['to']]));

        $receivable = Money::toCents((string) $this->db->fetchValue(
            "SELECT COALESCE(SUM(GREATEST(b, 0)), 0) FROM (
                SELECT d.id, (SELECT COALESCE(SUM(o.total), 0) FROM sales_orders o WHERE o.distributor_id = d.id AND o.status = 'completed')
                           - (SELECT COALESCE(SUM(p.amount), 0) FROM payments p LEFT JOIN sales_orders po ON po.id = p.sales_order_id
                               WHERE p.status = 'posted' AND (p.distributor_id = d.id OR po.distributor_id = d.id)) AS b
                  FROM distributors d) x"
        ));
        $payable = Money::toCents((string) $this->db->fetchValue(
            "SELECT COALESCE(SUM(GREATEST(b, 0)), 0) FROM (
                SELECT s.id, (SELECT COALESCE(SUM(pu.total - pu.amount_paid), 0) FROM purchases pu WHERE pu.supplier_id = s.id AND pu.status = 'completed')
                           - (SELECT COALESCE(SUM(sp.amount), 0) FROM supplier_payments sp WHERE sp.supplier_id = s.id AND sp.purchase_id IS NULL AND sp.status = 'posted') AS b
                  FROM suppliers s) x"
        ));
        // Same rounding as the inventory valuation report and inventory summary: each product rounded to the centavo, then summed.
        $inventory = Money::toCents((string) $this->db->fetchValue("SELECT COALESCE(SUM(ROUND(stock_qty * avg_cost, 2)), 0) FROM products"));

        $rows = [];
        $add = static function (string $section, string $item, ?int $cents, bool $strong = false) use (&$rows): void {
            $rows[] = ['section' => $section, 'item' => $item, 'amount' => $cents === null ? null : Money::fromCents($cents), '_strong' => $strong];
        };
        $add('Income statement', 'Net sales', $net);
        $add('Income statement', 'Cost of goods sold (cost frozen at each sale)', -$cogs);
        $add('Income statement', 'Gross profit', $net - $cogs, true);
        foreach ($exp as $e) {
            $add('Income statement', 'Expense: ' . $e['name'], -Money::toCents((string) $e['total']));
        }
        $add('Income statement', 'Total operating expenses', -$expTotal);
        $add('Income statement', 'Net income (gross profit − expenses)', $net - $cogs - $expTotal, true);
        $add('Cash', 'Funds at the start of the period', $opening, true);
        foreach ($flows as $fl) {
            $label = FinanceService::TYPE_LABELS[$fl['txn_type']] ?? $fl['txn_type'];
            $add('Cash', ($fl['direction'] === 'in' ? 'In: ' : 'Out: ') . $label, ($fl['direction'] === 'in' ? 1 : -1) * Money::toCents((string) $fl['amount']));
        }
        $add('Cash', 'Funds at the end of the period', $closing, true);
        $add('Position today', 'Owed by distributors (receivable)', $receivable);
        $add('Position today', 'Owed to suppliers (payable)', $payable);
        $add('Position today', 'Inventory at average cost', $inventory);

        return [
            'columns' => [['section', 'Section', 'text'], ['item', 'Item', 'text'], ['amount', 'Amount', 'money']],
            'rows' => $rows,
            'cards' => [['Net sales', Money::fromCents($net), 'money'], ['Gross profit', Money::fromCents($net - $cogs), 'money'],
                ['Expenses', Money::fromCents($expTotal), 'money'], ['Net income', Money::fromCents($net - $cogs - $expTotal), 'money']],
            'notes' => ['Accrual view for the income statement (sales when made, expenses when incurred); the cash section shows actual money movements, excluding transfers between your own accounts.',
                'Funds start and end include opening balances recorded under Financial accounts. Position figures are as of today.'],
        ];
    }

    // =================================================================
    // User activity
    // =================================================================

    /** @return array<string, mixed> */
    private function userActivity(array $f): array
    {
        [$a, $b] = $this->utcRange($f);
        $w = ['1 = 1'];
        $wp = [];
        if (isset($f['role'])) {
            $w[] = 'r.code = ?';
            $wp[] = $f['role'];
        }
        if (isset($f['user'])) {
            $w[] = 'u.id = ?';
            $wp[] = (int) $f['user'];
        }
        $q = static fn (string $sql): string => "COALESCE(({$sql}), 0)";
        $rows = $this->db->fetchAll(
            "SELECT u.full_name, u.username, r.name AS role, u.is_active,
                    {$q("SELECT COUNT(*) FROM login_attempts la WHERE la.user_id = u.id AND la.success = 1 AND la.attempted_at >= ? AND la.attempted_at < ?")} AS logins,
                    {$q("SELECT COUNT(*) FROM login_attempts la WHERE la.user_id = u.id AND la.success = 0 AND la.attempted_at >= ? AND la.attempted_at < ?")} AS failed,
                    (SELECT MAX(la.attempted_at) FROM login_attempts la WHERE la.user_id = u.id AND la.success = 1) AS last_login,
                    {$q("SELECT COUNT(*) FROM sales_orders o WHERE o.created_by = u.id AND o.status = 'completed' AND o.order_date >= ? AND o.order_date < ?")} AS sales,
                    {$q("SELECT SUM(o.total) FROM sales_orders o WHERE o.created_by = u.id AND o.status = 'completed' AND o.order_date >= ? AND o.order_date < ?")} AS sales_amount,
                    {$q("SELECT COUNT(*) FROM sales_orders o WHERE o.voided_by = u.id AND o.voided_at >= ? AND o.voided_at < ?")} AS voids,
                    {$q("SELECT COUNT(*) FROM purchases pu WHERE pu.created_by = u.id AND pu.created_at >= ? AND pu.created_at < ?")} AS purchases,
                    {$q("SELECT COUNT(*) FROM inventory_movements m WHERE m.created_by = u.id AND m.movement_type IN ('opening','adjustment_in','adjustment_out') AND m.created_at >= ? AND m.created_at < ?")} AS adjustments,
                    {$q("SELECT COUNT(*) FROM expenses e WHERE e.created_by = u.id AND e.created_at >= ? AND e.created_at < ?")} AS expenses,
                    {$q("SELECT COUNT(*) FROM audit_logs al WHERE al.user_id = u.id AND al.created_at >= ? AND al.created_at < ?")} AS actions
               FROM users u JOIN roles r ON r.id = u.role_id
              WHERE " . implode(' AND ', $w) . '
              ORDER BY u.is_active DESC, actions DESC, u.full_name',
            array_merge([$a, $b, $a, $b, $a, $b, $a, $b, $a, $b, $a, $b, $a, $b, $a, $b, $a, $b], $wp)
        );
        $out = array_map(fn ($r) => [
            'user' => $r['full_name'] . ' (' . $r['username'] . ')' . ((int) $r['is_active'] ? '' : ' (inactive)'), 'role' => $r['role'],
            'logins' => (int) $r['logins'], 'failed' => (int) $r['failed'], 'last_login' => $r['last_login'],
            'sales' => (int) $r['sales'], 'sales_amount' => Money::fromCents(Money::toCents((string) $r['sales_amount'])), 'voids' => (int) $r['voids'],
            'purchases' => (int) $r['purchases'], 'adjustments' => (int) $r['adjustments'], 'expenses' => (int) $r['expenses'], 'actions' => (int) $r['actions'],
        ], $rows);
        $unknownFailed = (int) $this->db->fetchValue('SELECT COUNT(*) FROM login_attempts WHERE user_id IS NULL AND success = 0 AND attempted_at >= ? AND attempted_at < ?', [$a, $b]);
        $sumInt = static fn (string $k): int => array_sum(array_column($out, $k));
        return [
            'columns' => [['user', 'User', 'text'], ['role', 'Role', 'text'], ['logins', 'Sign-ins', 'int'], ['failed', 'Failed sign-ins', 'int'], ['last_login', 'Last sign-in', 'datetime'],
                ['sales', 'Sales', 'int'], ['sales_amount', 'Sales amount', 'money'], ['voids', 'Voids', 'int'], ['purchases', 'Stock-ins', 'int'],
                ['adjustments', 'Stock adjustments', 'int'], ['expenses', 'Expenses', 'int'], ['actions', 'Audited actions', 'int']],
            'rows' => $out,
            'totals' => ['user' => 'Total', 'role' => null, 'logins' => $sumInt('logins'), 'failed' => $sumInt('failed'), 'last_login' => null, 'sales' => $sumInt('sales'),
                'sales_amount' => Money::fromCents(array_sum(array_map(static fn ($r) => Money::toCents($r['sales_amount']), $out))), 'voids' => $sumInt('voids'),
                'purchases' => $sumInt('purchases'), 'adjustments' => $sumInt('adjustments'), 'expenses' => $sumInt('expenses'), 'actions' => $sumInt('actions')],
            'cards' => [['Sign-ins', $sumInt('logins'), 'int'], ['Failed sign-ins', $sumInt('failed') + $unknownFailed, 'int'], ['Audited actions', $sumInt('actions'), 'int']],
            'notes' => ["Failed sign-ins for unknown usernames in the period: {$unknownFailed} (not tied to a user). Every attempt is listed in the audit trail.",
                'Counts are for the period; "Last sign-in" is all time.'],
        ];
    }

    // =================================================================
    // Audit trail
    // =================================================================

    /**
     * @param array<string, string> $f user, action (exact or prefix ending in "."), entity, entity_id, from, to, q
     * @return array<string, mixed>
     */
    public function audit(array $f, int $page = 1, int $perPage = 50): array
    {
        [$where, $params] = $this->auditWhere($f);
        $total = (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_logs a WHERE {$where}", $params);
        $perPage = min(500, max(10, $perPage));
        $last = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $last);
        $offset = ($page - 1) * $perPage;
        $rows = $this->db->fetchAll(
            "SELECT a.*, u.full_name AS user_name, u.username FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
              WHERE {$where} ORDER BY a.created_at DESC, a.id DESC LIMIT {$perPage} OFFSET {$offset}", $params
        );
        return ['data' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $last];
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function auditWhere(array $f): array
    {
        $w = ['1 = 1'];
        $p = [];
        if (isset($f['from'], $f['to'])) {
            [$a, $b] = $this->utcRange($f);
            $w[] = 'a.created_at >= ? AND a.created_at < ?';
            array_push($p, $a, $b);
        }
        if (ctype_digit((string) ($f['user'] ?? ''))) {
            $w[] = (int) $f['user'] === 0 ? 'a.user_id IS NULL' : 'a.user_id = ?';
            if ((int) $f['user'] !== 0) {
                $p[] = (int) $f['user'];
            }
        }
        $action = (string) ($f['action'] ?? '');
        if ($action !== '' && preg_match('/^[a-z_.]+$/', $action)) {
            if (str_ends_with($action, '.')) {
                $w[] = 'a.action LIKE ?';
                $p[] = addcslashes($action, '%_\\') . '%';
            } else {
                $w[] = 'a.action = ?';
                $p[] = $action;
            }
        }
        if (($f['entity'] ?? '') !== '' && preg_match('/^[a-z_]+$/', $f['entity'])) {
            $w[] = 'a.entity_type = ?';
            $p[] = $f['entity'];
        }
        if (($f['entity_id'] ?? '') !== '' && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $f['entity_id'])) {
            $w[] = 'a.entity_id = ?';
            $p[] = $f['entity_id'];
        }
        if (($f['q'] ?? '') !== '') {
            $w[] = '(a.before_json LIKE ? OR a.after_json LIKE ? OR a.action LIKE ?)';
            $like = '%' . addcslashes($f['q'], '%_\\') . '%';
            array_push($p, $like, $like, $like);
        }
        return [implode(' AND ', $w), $p];
    }

    /** Audit trail as a report (for printing and export), newest first, at most 5,000 rows. @return array<string, mixed> */
    public function auditReport(array $f): array
    {
        $rows = [];
        foreach ($this->auditAll($f) as $r) {
            $rows[] = [
                'when' => $r['created_at'], 'user' => $r['user_name'] ? $r['user_name'] . ' (' . $r['username'] . ')' : 'System',
                'action' => $r['action'], 'record' => trim(($r['entity_type'] ?? '') . ' #' . ($r['entity_id'] ?? ''), ' #'),
                'changes' => self::describeChange($r['before_json'], $r['after_json']), 'ip' => (string) ($r['ip_address'] ?? ''),
            ];
        }
        return [
            'slug' => 'audit-trail', 'title' => 'Audit trail', 'subtitle' => isset($f['from']) ? $this->periodLabel($f) : 'All dates',
            'columns' => [['when', 'Date and time', 'datetime'], ['user', 'User', 'text'], ['action', 'Action', 'text'], ['record', 'Affected record', 'text'],
                ['changes', 'Change details', 'text'], ['ip', 'IP address', 'text']],
            'rows' => $rows, 'totals' => null, 'cards' => [['Entries', count($rows), 'int']],
            'notes' => [count($rows) >= 5000 ? 'Only the newest 5,000 entries are included; narrow the filters.' : 'Audit records cannot be edited or deleted.'],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function auditAll(array $f): array
    {
        [$where, $params] = $this->auditWhere($f);
        return $this->db->fetchAll(
            "SELECT a.*, u.full_name AS user_name, u.username FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
              WHERE {$where} ORDER BY a.created_at DESC, a.id DESC LIMIT 5000", $params
        );
    }

    /** @return array<string, mixed>|null */
    public function auditEntry(int $id): ?array
    {
        return $this->db->fetch('SELECT a.*, u.full_name AS user_name, u.username FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id WHERE a.id = ?', [$id]);
    }

    /** @return array{actions: list<string>, entities: list<string>, users: list<array<string, mixed>>} */
    public function auditOptions(): array
    {
        return [
            'actions' => array_column($this->db->fetchAll('SELECT DISTINCT action FROM audit_logs ORDER BY action'), 'action'),
            'entities' => array_column($this->db->fetchAll('SELECT DISTINCT entity_type FROM audit_logs WHERE entity_type IS NOT NULL ORDER BY entity_type'), 'entity_type'),
            'users' => $this->db->fetchAll('SELECT id, full_name, username FROM users ORDER BY full_name'),
        ];
    }

    /** One-line, human-readable summary of an audit change: "status: completed → voided; reason: …". */
    public static function describeChange(?string $beforeJson, ?string $afterJson, int $max = 400): string
    {
        $before = json_decode((string) $beforeJson, true);
        $after = json_decode((string) $afterJson, true);
        $before = is_array($before) ? $before : [];
        $after = is_array($after) ? $after : [];
        $fmt = static function (mixed $v): string {
            if ($v === null) {
                return '(empty)';
            }
            if (is_bool($v)) {
                return $v ? 'yes' : 'no';
            }
            if (is_array($v)) {
                $j = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                return mb_strlen((string) $j) > 120 ? mb_substr((string) $j, 0, 117) . '…' : (string) $j;
            }
            return (string) $v;
        };
        $parts = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $k) {
            $has = array_key_exists($k, $before);
            $parts[] = $has && array_key_exists($k, $after)
                ? "{$k}: {$fmt($before[$k])} → {$fmt($after[$k])}"
                : ($has ? "{$k} was {$fmt($before[$k])}" : "{$k}: {$fmt($after[$k])}");
        }
        $s = implode('; ', $parts);
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
    }
}
