<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Support\Money;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use App\Support\BusinessContext;

/**
 * Dashboard analytics (0011): KPI cards and chart series from real records.
 *
 * Wherever a report exists for a figure, the figure is TAKEN FROM THAT
 * REPORT (ReportService::run), so a chart can never disagree with the report
 * a user opens to check it. The remaining series use the same formulas and
 * are pinned to the reports by AnalyticsTest.
 *
 * Naturganic figures and distributor downstream figures are kept apart:
 * downstream sales are shown on their own cards and charts, never added to
 * Naturganic sales, profit or cash.
 */
final class AnalyticsService
{
    private DateTimeZone $tz;

    public function __construct(
        private Database $db,
        private ?Closure $clock = null,
        string $timezone = 'Asia/Manila',
    ) {
        $this->tz = new DateTimeZone($timezone);
        $this->timezone = $timezone;
    }

    private string $timezone;

    private function now(): DateTimeImmutable
    {
        return ($this->clock ? ($this->clock)() : new DateTimeImmutable('now'))->setTimezone($this->tz);
    }

    private function reports(): ReportService
    {
        return new ReportService($this->db, $this->clock, $this->timezone);
    }

    /**
     * @param array<string, mixed> $q from, to (Y-m-d), distributor (id), product (id)
     * @return array{from: string, to: string, distributor: ?int, product: ?int}
     */
    public function filters(array $q): array
    {
        $today = $this->now()->format('Y-m-d');
        $valid = static function (mixed $v): ?string {
            if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                return null;
            }
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
            return $d !== false && $d->format('Y-m-d') === $v ? $v : null;
        };
        $to = $valid($q['to'] ?? null) ?? $today;
        $from = $valid($q['from'] ?? null) ?? (new DateTimeImmutable($to))->modify('first day of january this year')->format('Y-m-d');
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        // At most 5 years in one view keeps every chart readable and fast.
        $min = (new DateTimeImmutable($to))->modify('-5 years +1 day')->format('Y-m-d');
        if ($from < $min) {
            $from = $min;
        }
        $id = static fn (mixed $v): ?int => is_string($v) && ctype_digit($v) && (int) $v > 0 ? (int) $v : null;
        return ['from' => $from, 'to' => $to, 'distributor' => $id($q['distributor'] ?? null), 'product' => $id($q['product'] ?? null)];
    }

    /**
     * @param array{from: string, to: string, distributor: ?int, product: ?int} $f
     * @return array<string, mixed>
     */
    public function build(array $f): array
    {
        $r = $this->reports();
        $base = ['from' => $f['from'], 'to' => $f['to']];
        $dist = $f['distributor'] !== null ? ['distributor' => (string) $f['distributor']] : [];
        $prod = $f['product'] !== null ? ['product' => (string) $f['product']] : [];
        // Per-chart values (e.g. a shorter "from" for the daily chart) override the page's dates.
        $run = fn (string $slug, array $extra = []): array => $r->run($slug, $r->normalise($slug, $extra + $base));
        $col = static fn (array $rows, string $key): array => array_map(static fn ($row) => (float) ($row[$key] ?? 0), $rows);
        $card = static fn (array $report, string $label): string => (string) (array_column($report['cards'], 1, 0)[$label] ?? '0.00');

        // ---------- headline figures (straight from the reports)
        $monthly = $run('sales-monthly', $dist + $prod);
        $direct = $run('sales-monthly', ['channel' => 'direct'] + $prod);
        $toDist = $run('sales-monthly', ['channel' => 'distributor'] + $dist + $prod);
        $net = $run('net-profit');
        $purch = $run('purchases');
        $down = $run('downstream-sales', $dist + $prod);
        $balances = $run('distributor-balances', $dist);
        $valuation = $run('inventory-valuation', ['status' => 'all']);

        $kpis = [
            'total_sales' => ['Total sales', $monthly['totals']['net'], business_name() . ' net sales' . ($dist || $prod ? ' (filtered)' : '')],
            'direct_sales' => ['Direct customer sales', $direct['totals']['net'], 'Walk-in and the direct channel' . ($dist ? ' (not filtered by distributor)' : '')],
            'distributor_sales' => ['Sales to distributors', $toDist['totals']['net'], business_name() . ' sales to registered distributors'],
            'downstream_sales' => ['Distributor downstream sales', $card($down, 'Distributor revenue'), 'Distributors\' own sales — not ' . business_name() . ' revenue'],
            'purchases' => ['Total purchases', $card($purch, 'Total'), 'Stock-in, after discounts'],
            'gross_profit' => ['Gross profit', $net['totals']['gross'], 'Net sales − cost frozen at each sale' . ($dist || $prod ? ' (company-wide)' : '')],
            'expenses' => ['Total expenses', $net['totals']['expenses'], 'Posted operating expenses' . ($dist || $prod ? ' (company-wide)' : '')],
            'net_profit' => ['Net profit', $net['totals']['profit'], 'Gross profit − expenses' . ($dist || $prod ? ' (company-wide)' : '')],
            'inventory_value' => ['Inventory value', $card($valuation, 'Value at cost'), 'Stock on hand at average cost (today)'],
            'receivables' => ['Outstanding distributor balances', $card($balances, 'Owed to ' . business_name()), 'Owed to ' . business_name() . ' as of ' . $f['to']],
            // Collections are whole payments, so they are never split by product.
            'collections' => ['Total collections', (string) $run('sales-monthly', $dist)['totals']['collected'],
                'Payments received by ' . business_name() . ($prod !== [] ? ' (not filtered by product)' : '')],
        ];

        // ---------- time series
        $daily = $this->dailyWindow($f);
        $dailyR = $run('sales-daily', ['from' => $daily] + $dist + $prod);
        $weekly = $run('sales-weekly', ['from' => max($f['from'], (new DateTimeImmutable($f['to']))->modify('-25 weeks')->format('Y-m-d'))] + $dist + $prod);
        $monthLabels = array_map(static fn ($row) => (new DateTimeImmutable('1 ' . $row['period']))->format('M Y'), $monthly['rows']);

        // Same months one year earlier, for the monthly comparison.
        $prevFrom = (new DateTimeImmutable($f['from']))->modify('-1 year')->format('Y-m-d');
        $prevTo = (new DateTimeImmutable($f['to']))->modify('-1 year')->format('Y-m-d');
        $prevMonthly = $r->run('sales-monthly', $r->normalise('sales-monthly', ['from' => $prevFrom, 'to' => $prevTo] + $dist + $prod));

        $yearly = $this->yearly($f, $dist + $prod);

        $charts = [];
        $charts['daily'] = ['type' => 'bar', 'title' => 'Daily sales', 'money' => true,
            'labels' => array_map(static fn ($row) => (new DateTimeImmutable(substr((string) $row['period'], 5)))->format('M j'), $dailyR['rows']),
            'datasets' => [['label' => 'Net sales', 'values' => $col($dailyR['rows'], 'net')], ['label' => 'Gross profit', 'values' => $col($dailyR['rows'], 'profit'), 'type' => 'line']],
            'report' => ['sales-daily', ['from' => $daily, 'to' => $f['to']] + $dist + $prod]];
        $charts['weekly'] = ['type' => 'bar', 'title' => 'Weekly sales', 'money' => true,
            'labels' => array_map(static fn ($row) => explode(' – ', (string) $row['period'])[0], $weekly['rows']),
            'datasets' => [['label' => 'Net sales', 'values' => $col($weekly['rows'], 'net')]],
            'report' => ['sales-weekly', $base + $dist + $prod]];
        $charts['monthly'] = ['type' => 'line', 'title' => 'Monthly sales (with the same months last year)', 'money' => true, 'labels' => $monthLabels,
            'datasets' => [['label' => 'This period', 'values' => $col($monthly['rows'], 'net')],
                ['label' => 'A year earlier', 'values' => array_slice(array_pad($col($prevMonthly['rows'], 'net'), count($monthly['rows']), 0.0), 0, count($monthly['rows'])), 'dashed' => true]],
            'report' => ['sales-monthly', $base + $dist + $prod]];
        $charts['yearly'] = ['type' => 'bar', 'title' => 'Yearly sales', 'money' => true, 'labels' => array_keys($yearly),
            'datasets' => [['label' => 'Net sales', 'values' => array_values(array_map('floatval', array_column($yearly, 'net')))],
                ['label' => 'Gross profit', 'values' => array_values(array_map('floatval', array_column($yearly, 'profit')))]],
            'report' => ['sales-monthly', ['from' => array_key_first($yearly) . '-01-01', 'to' => $f['to']] + $dist + $prod]];
        $charts['channels'] = ['type' => 'bar', 'stacked' => true, 'title' => 'Direct sales vs. sales to distributors', 'money' => true, 'labels' => $monthLabels,
            'datasets' => [['label' => 'Direct customers', 'values' => $col($direct['rows'], 'net')], ['label' => 'Distributors', 'values' => $col($toDist['rows'], 'net')]],
            'report' => ['sales-monthly', $base]];
        $charts['profit_vs_expenses'] = ['type' => 'bar', 'title' => 'Gross profit vs. expenses', 'money' => true,
            'labels' => array_map(static fn ($row) => (new DateTimeImmutable('1 ' . $row['period']))->format('M Y'), $net['rows']),
            'datasets' => [['label' => 'Gross profit', 'values' => $col($net['rows'], 'gross')], ['label' => 'Expenses', 'values' => $col($net['rows'], 'expenses')]],
            'report' => ['net-profit', $base]];
        $charts['net_profit'] = ['type' => 'line', 'title' => 'Net profit trend', 'money' => true, 'labels' => $charts['profit_vs_expenses']['labels'],
            'datasets' => [['label' => 'Net profit', 'values' => $col($net['rows'], 'profit'), 'fill' => true]],
            'report' => ['net-profit', $base]];

        // ---------- products
        $prodReport = $run('product-profitability', $dist);
        $prodRows = array_values(array_filter($prodReport['rows'], static fn ($x) => $x['units'] !== null));   // skip the order-discount line
        $byUnits = $prodRows;
        usort($byUnits, static fn ($a, $b) => [(int) $b['units'], (float) $b['net']] <=> [(int) $a['units'], (float) $a['net']]);
        $top = array_slice($byUnits, 0, 10);
        $charts['top_products'] = ['type' => 'bar', 'horizontal' => true, 'title' => 'Top-selling products (units)', 'money' => false,
            'labels' => array_map(static fn ($row) => preg_replace('/ \([^)]*\)$/', '', (string) $row['item']), $top),
            'datasets' => [['label' => 'Units sold', 'values' => $col($top, 'units')]],
            'report' => ['product-profitability', $base + $dist]];
        $slow = $this->slowMovers($f);
        $charts['slow_products'] = ['type' => 'bar', 'horizontal' => true, 'title' => 'Slow-moving products (units sold vs. in stock)', 'money' => false,
            'labels' => array_column($slow, 'name'),
            'datasets' => [['label' => 'Units sold', 'values' => array_map('floatval', array_column($slow, 'sold'))], ['label' => 'In stock', 'values' => array_map('floatval', array_column($slow, 'stock'))]],
            'report' => ['stock-movement', $base]];
        $stock = $this->stockOverview();
        $charts['stock_overview'] = ['type' => 'doughnut', 'title' => 'Inventory stock overview', 'money' => false,
            // Status colours (good / warning / critical), never series colours; the legend names each.
            'colors' => ['#2e7d32', '#d97706', '#c62828'],
            'labels' => ['In stock', 'Low stock', 'Out of stock'], 'datasets' => [['label' => 'Products', 'values' => [$stock['ok'], $stock['low'], $stock['out']]]],
            'report' => ['inventory-valuation', []]];
        $pp = $this->purchasesByMonth($f);
        $charts['purchases_vs_sales'] = ['type' => 'bar', 'title' => 'Purchases vs. sales', 'money' => true, 'labels' => $monthLabels,
            'datasets' => [['label' => 'Purchases', 'values' => $pp], ['label' => 'Net sales', 'values' => $col($monthly['rows'], 'net')]],
            'report' => ['purchases', $base]];

        // ---------- distributors
        $dp = $run('distributor-profit', ['type' => 'distributor']);
        $dpRows = array_values(array_filter($dp['rows'], static fn ($x) => $x['balance'] !== null && ((float) $x['sales'] != 0.0 || (float) $x['balance'] != 0.0)));
        $charts['distributor_performance'] = ['type' => 'bar', 'title' => 'Distributor performance (' . business_name() . ' sales to them)', 'money' => true,
            'labels' => array_column($dpRows, 'name'),
            'datasets' => [['label' => 'Net sales', 'values' => $col($dpRows, 'sales')], ['label' => 'Gross profit', 'values' => $col($dpRows, 'profit')]],
            'report' => ['distributor-profit', $base + ['type' => 'distributor']]];
        $downRows = array_values(array_filter($down['rows'], static fn ($x) => (float) $x['total'] != 0.0));
        $charts['downstream'] = ['type' => 'bar', 'title' => 'Distributor downstream sales (not ' . business_name() . ' revenue)', 'money' => true,
            'labels' => array_column($downRows, 'distributor'),
            'datasets' => [['label' => 'Distributor revenue', 'values' => $col($downRows, 'total')], ['label' => 'Distributor profit', 'values' => $col($downRows, 'profit')]],
            'report' => ['downstream-sales', $base + $dist]];
        $balRows = array_values(array_filter($balances['rows'], static fn ($x) => (float) $x['balance'] > 0));
        $charts['balances'] = ['type' => 'bar', 'horizontal' => true, 'title' => 'Outstanding distributor balances', 'money' => true,
            'labels' => array_column($balRows, 'name'), 'datasets' => [['label' => 'Owed to ' . business_name(), 'values' => $col($balRows, 'balance')]],
            'report' => ['distributor-balances', ['to' => $f['to']] + $dist]];

        // ---------- prices
        $charts['cost_trend'] = $this->costTrend($f);
        $pvc = array_slice($prodRows, 0, 10);
        $charts['price_vs_cost'] = ['type' => 'bar', 'title' => 'Average selling price vs. cost (per unit, as sold)', 'money' => true,
            'labels' => array_map(static fn ($row) => preg_replace('/ \([^)]*\)$/', '', (string) $row['item']), $pvc),
            'datasets' => [
                ['label' => 'Selling price', 'values' => array_map(static fn ($row) => (int) $row['units'] > 0 ? round((float) $row['net'] / (int) $row['units'], 2) : 0.0, $pvc)],
                ['label' => 'Cost', 'values' => array_map(static fn ($row) => (int) $row['units'] > 0 ? round((float) $row['cost'] / (int) $row['units'], 2) : 0.0, $pvc)],
            ],
            'report' => ['product-profitability', $base + $dist]];

        // ---------- money
        $exp = $run('expenses');
        $charts['expenses_by_category'] = ['type' => 'doughnut', 'title' => 'Expenses by category', 'money' => true,
            'labels' => array_column($exp['rows'], 'name'), 'datasets' => [['label' => 'Expenses', 'values' => $col($exp['rows'], 'total')]],
            'report' => ['expenses', $base]];
        [$in, $out] = $this->cashFlow($f);
        $charts['cash_flow'] = ['type' => 'bar', 'title' => 'Cash inflow and outflow', 'money' => true, 'labels' => $monthLabels,
            'datasets' => [['label' => 'Money in', 'values' => $in], ['label' => 'Money out', 'values' => $out]],
            'report' => ['financial-summary', $base]];

        return ['filters' => $f, 'kpis' => $kpis, 'charts' => $charts, 'daily_from' => $daily];
    }

    /** Daily chart: at most the last 62 days of the range. */
    private function dailyWindow(array $f): string
    {
        $start = (new DateTimeImmutable($f['to']))->modify('-61 days')->format('Y-m-d');
        return max($f['from'], $start);
    }

    /** @return array<string, array{net: string, profit: string}> per year, from the monthly report */
    private function yearly(array $f, array $extra): array
    {
        $r = $this->reports();
        $toYear = (int) substr($f['to'], 0, 4);
        $first = (string) ($this->db->fetchValue("SELECT MIN(order_date) FROM sales_orders WHERE business_id = ? AND status = 'completed'", [BusinessContext::id()]) ?? '');
        $fromYear = max($toYear - 4, $first !== '' ? (int) substr($first, 0, 4) : $toYear);
        $out = [];
        for ($y = $fromYear; $y <= $toYear; $y++) {
            $rep = $r->run('sales-monthly', $r->normalise('sales-monthly', ['from' => "{$y}-01-01", 'to' => $y === $toYear ? $f['to'] : "{$y}-12-31"] + $extra));
            $out[(string) $y] = ['net' => (string) $rep['totals']['net'], 'profit' => (string) $rep['totals']['profit']];
        }
        return $out;
    }

    /** Active products that sold the fewest units in the period. @return list<array{name: string, sold: int, stock: int}> */
    private function slowMovers(array $f): array
    {
        [$a, $b] = $this->utcBounds($f);
        return array_map(static fn ($r) => ['name' => (string) $r['name'], 'sold' => (int) $r['sold'], 'stock' => (int) $r['stock_qty']], $this->db->fetchAll(
            "SELECT p.name, p.stock_qty,
                    COALESCE((SELECT SUM(i.qty) FROM sales_order_items i JOIN sales_orders o ON o.id = i.sales_order_id
                               WHERE i.product_id = p.id AND o.business_id = p.business_id AND o.status = 'completed' AND o.order_date >= ? AND o.order_date < ?), 0) AS sold
               FROM products p WHERE p.business_id = ? AND p.status = 'active'
              ORDER BY sold ASC, p.stock_qty DESC, p.name LIMIT 10", [$a, $b, BusinessContext::id()]
        ));
    }

    /** @return array{ok: int, low: int, out: int} */
    private function stockOverview(): array
    {
        $s = $this->db->fetch(
            "SELECT COALESCE(SUM(stock_qty > reorder_level), 0) AS ok, COALESCE(SUM(stock_qty > 0 AND stock_qty <= reorder_level), 0) AS low,
                    COALESCE(SUM(stock_qty = 0), 0) AS out_ FROM products WHERE business_id = ? AND status = 'active'",
            [BusinessContext::id()]
        ) ?? [];
        return ['ok' => (int) ($s['ok'] ?? 0), 'low' => (int) ($s['low'] ?? 0), 'out' => (int) ($s['out_'] ?? 0)];
    }

    /** Completed purchases per month (same rule as the Purchases report). @return list<float> */
    private function purchasesByMonth(array $f): array
    {
        $rows = array_column($this->db->fetchAll(
            "SELECT DATE_FORMAT(purchase_date, '%Y-%m-01') AS m, SUM(total) AS t FROM purchases
              WHERE business_id = ? AND status = 'completed' AND purchase_date BETWEEN ? AND ? GROUP BY m", [BusinessContext::id(), $f['from'], $f['to']]
        ), 't', 'm');
        return array_map(static fn ($m) => (float) Money::fromCents(Money::toCents((string) ($rows[$m] ?? '0'))), $this->months($f));
    }

    /** Funds in and out per month, excluding transfers between own accounts (as the Financial summary). @return array{0: list<float>, 1: list<float>} */
    private function cashFlow(array $f): array
    {
        $rows = $this->db->fetchAll(
            "SELECT DATE_FORMAT(txn_date, '%Y-%m-01') AS m, direction, SUM(amount) AS t FROM funds_transactions
              WHERE business_id = ? AND txn_date BETWEEN ? AND ? AND txn_type <> 'transfer' GROUP BY m, direction", [BusinessContext::id(), $f['from'], $f['to']]
        );
        $map = [];
        foreach ($rows as $r) {
            $map[$r['m']][$r['direction']] = (float) $r['t'];
        }
        $in = $out = [];
        foreach ($this->months($f) as $m) {
            $in[] = $map[$m]['in'] ?? 0.0;
            $out[] = $map[$m]['out'] ?? 0.0;
        }
        return [$in, $out];
    }

    /**
     * Cost price at the end of each month for the chosen product, or for the
     * five best sellers, from the cost history.
     *
     * @return array<string, mixed>
     */
    private function costTrend(array $f): array
    {
        if ($f['product'] !== null) {
            $ids = [$f['product']];
        } else {
            [$a, $b] = $this->utcBounds($f);
            $ids = array_map('intval', array_column($this->db->fetchAll(
                "SELECT i.product_id, SUM(i.qty) AS u FROM sales_order_items i JOIN sales_orders o ON o.id = i.sales_order_id
                  WHERE o.business_id = ? AND o.status = 'completed' AND o.order_date >= ? AND o.order_date < ? GROUP BY i.product_id ORDER BY u DESC LIMIT 5",
                [BusinessContext::id(), $a, $b]
            ), 'product_id'));
            if ($ids === []) {
                $ids = array_map('intval', array_column($this->db->fetchAll(
                    "SELECT product_id FROM product_cost_history WHERE business_id = ? AND price_type = 'cost_price' GROUP BY product_id ORDER BY MAX(changed_at) DESC LIMIT 5",
                    [BusinessContext::id()]
                ), 'product_id'));
            }
        }
        $months = $this->months($f);
        $labels = array_map(static fn ($m) => (new DateTimeImmutable($m))->format('M Y'), $months);
        $datasets = [];
        foreach ($ids as $pid) {
            $name = $this->db->fetchValue('SELECT name FROM products WHERE id = ? AND business_id = ?', [$pid, BusinessContext::id()]);
            if ($name === null || $name === false) {
                continue;   // not a product of this business
            }
            $changes = $this->db->fetchAll(
                "SELECT changed_at, new_value FROM product_cost_history WHERE business_id = ? AND product_id = ? AND price_type = 'cost_price' ORDER BY changed_at, id",
                [BusinessContext::id(), $pid]
            );
            $values = [];
            foreach ($months as $m) {
                $end = (new DateTimeImmutable($m, $this->tz))->modify('first day of next month')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                $v = null;
                foreach ($changes as $c) {
                    if ($c['changed_at'] < $end) {
                        $v = $c['new_value'] !== null ? (float) $c['new_value'] : null;
                    }
                }
                $values[] = $v;
            }
            $datasets[] = ['label' => (string) $name, 'values' => $values, 'step' => true];
        }
        return ['type' => 'line', 'title' => 'Product cost price trend', 'money' => true, 'labels' => $labels, 'datasets' => $datasets,
            'report' => ['cost-history', ['from' => $f['from'], 'to' => $f['to'], 'price' => 'cost_price'] + ($f['product'] !== null ? ['product' => (string) $f['product']] : [])]];
    }

    /** @return list<string> first day of each month in the range */
    private function months(array $f): array
    {
        $out = [];
        $end = new DateTimeImmutable($f['to']);
        for ($d = (new DateTimeImmutable($f['from']))->modify('first day of this month'); $d <= $end && count($out) < 80; $d = $d->modify('+1 month')) {
            $out[] = $d->format('Y-m-d');
        }
        return $out;
    }

    /** @return array{0: string, 1: string} UTC [from 00:00, the day after "to" 00:00) in the business time zone */
    private function utcBounds(array $f): array
    {
        $utc = new DateTimeZone('UTC');
        return [
            (new DateTimeImmutable($f['from'], $this->tz))->setTimezone($utc)->format('Y-m-d H:i:s'),
            (new DateTimeImmutable($f['to'], $this->tz))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'),
        ];
    }

    /** Filter lists for the dashboard. @return array{distributors: list<array<string, mixed>>, products: list<array<string, mixed>>} */
    public function options(): array
    {
        return [
            'distributors' => $this->db->fetchAll('SELECT id, name FROM distributors WHERE business_id = ? ORDER BY name', [BusinessContext::id()]),
            'products' => $this->db->fetchAll("SELECT id, CONCAT(name, ' (', sku, ')') AS name FROM products WHERE business_id = ? AND status <> 'inactive' ORDER BY name", [BusinessContext::id()]),
        ];
    }
}
