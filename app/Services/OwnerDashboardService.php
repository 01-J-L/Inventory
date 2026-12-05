<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Support\Money;
use Closure;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The Owner's dashboard (/owner, Owner role only).
 *
 * Every peso figure here comes from ReportService, the same code that builds
 * the detailed reports, so a dashboard number always equals the report it
 * links to (brief, Phase 3 rule 9). Nothing is estimated or hard-coded.
 *
 * It also gives the Owner oversight of Administrators: sensitive changes
 * made by Admin accounts (prices, stock adjustments, voids, users, roles,
 * permissions, settings) straight from the append-only audit trail.
 */
final class OwnerDashboardService
{
    /** Audit actions an Owner should be able to review. */
    public const SENSITIVE_ACTIONS = [
        'product.updated', 'product.status_changed', 'inventory.adjusted', 'inventory.counted',
        'sale.voided', 'sale_payment.reversed', 'purchase.reversed', 'supplier_payment.reversed', 'supplier_deposit.reversed',
        'expense.reversed', 'funds.reversed', 'funds.entry', 'funds.opening_balance', 'distributor.payment_reversed',
        'user.created', 'user.updated', 'user.activated', 'user.deactivated', 'user.role_changed', 'user.unlocked',
        'password.reset_by_admin', 'password_reset.issued', 'permissions.changed', 'setting.changed',
        'account.created', 'account.updated', 'account.status_changed', 'report.exported', 'import.completed',
    ];


    public function __construct(
        private Database $db,
        private ?Closure $clock = null,
        private string $timezone = 'Asia/Manila',
    ) {
    }

    private function today(): DateTimeImmutable
    {
        $now = $this->clock ? ($this->clock)() : new DateTimeImmutable('now');
        return new DateTimeImmutable($now->setTimezone(new DateTimeZone($this->timezone))->format('Y-m-d'));
    }

    /** @return array<string, mixed> */
    public function build(): array
    {
        $reports = new ReportService($this->db, $this->clock, $this->timezone);
        $today = $this->today();
        $t = $today->format('Y-m-d');
        $ranges = [
            'today' => ['Today', $t, $t],
            'month' => ['This month', $today->format('Y-m-01'), $t],
            'year' => ['This year', $today->format('Y-01-01'), $t],
        ];

        $periods = [];
        $position = [];
        foreach ($ranges as $key => [$label, $from, $to]) {
            $fs = $reports->run('financial-summary', $reports->normalise('financial-summary', ['from' => $from, 'to' => $to]));
            $periods[$key] = ['label' => $label, 'from' => $from, 'to' => $to] + $this->incomeFigures($fs['rows']);
            if ($key === 'today') {
                $position = $this->positionFigures($fs['rows']);
            }
        }

        // Daily net sales and profit for the last 30 days, from the daily sales report.
        $from30 = $today->modify('-29 days')->format('Y-m-d');
        $daily = $reports->run('sales-daily', $reports->normalise('sales-daily', ['from' => $from30, 'to' => $t]));
        $trend = [];
        $d = new DateTimeImmutable($from30);
        foreach ($daily['rows'] as $row) {
            $trend[] = ['date' => $d->format('Y-m-d'), 'label' => $d->format('M j'), 'net' => (string) $row['net'], 'profit' => (string) $row['profit']];
            $d = $d->modify('+1 day');
        }

        $top = $reports->run('gross-profit', $reports->normalise('gross-profit', ['from' => $ranges['month'][1], 'to' => $t, 'group' => 'product']));
        $topProducts = array_slice(array_values(array_filter($top['rows'], static fn ($r) => $r['units'] !== null)), 0, 5);

        return [
            'periods' => $periods,
            'position' => $position,
            'trend' => $trend,
            'top_products' => $topProducts,
            'admin_activity' => $this->adminActivity(),
            'admin_counts' => $this->adminCounts(),
            'month_range' => [$ranges['month'][1], $t],
        ];
    }

    /**
     * Net sales, COGS, gross profit, expenses and net profit, read from the
     * financial summary rows (so they are the report's own numbers).
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, string>
     */
    private function incomeFigures(array $rows): array
    {
        $find = static function (string $prefix) use ($rows): string {
            foreach ($rows as $r) {
                if ($r['section'] === 'Income statement' && str_starts_with((string) $r['item'], $prefix)) {
                    return (string) $r['amount'];
                }
            }
            return '0.00';
        };
        $neg = static fn (string $v): string => Money::fromCents(-Money::toCents($v));
        return [
            'net_sales' => $find('Net sales'),
            'cogs' => $neg($find('Cost of goods sold')),
            'gross_profit' => $find('Gross profit'),
            'expenses' => $neg($find('Total operating expenses')),
            'net_profit' => $find('Net income'),
        ];
    }

    /** @param list<array<string, mixed>> $rows @return array<string, string> */
    private function positionFigures(array $rows): array
    {
        $out = ['funds' => '0.00', 'receivable' => '0.00', 'payable' => '0.00', 'inventory' => '0.00'];
        foreach ($rows as $r) {
            $item = (string) $r['item'];
            match (true) {
                $r['section'] === 'Cash' && str_starts_with($item, 'Funds at the end') => $out['funds'] = (string) $r['amount'],
                str_starts_with($item, 'Owed by distributors') => $out['receivable'] = (string) $r['amount'],
                str_starts_with($item, 'Owed to suppliers') => $out['payable'] = (string) $r['amount'],
                str_starts_with($item, 'Inventory at average cost') => $out['inventory'] = (string) $r['amount'],
                default => null,
            };
        }
        return $out;
    }

    /** Recent sensitive actions by Admin accounts. @return list<array<string, mixed>> */
    public function adminActivity(int $limit = 15): array
    {
        $marks = implode(',', array_fill(0, count(self::SENSITIVE_ACTIONS), '?'));
        return $this->db->fetchAll(
            "SELECT a.id, a.action, a.entity_type, a.entity_id, a.before_json, a.after_json, a.created_at,
                    COALESCE(a.actor_username, u.username) AS username, u.full_name
               FROM audit_logs a
               JOIN users u ON u.id = a.user_id
               JOIN roles r ON r.id = u.role_id
              WHERE COALESCE(a.actor_role, r.code) = 'admin' AND a.action IN ({$marks})
              ORDER BY a.id DESC LIMIT " . max(1, min(100, $limit)),
            self::SENSITIVE_ACTIONS
        );
    }

    /** Sensitive Admin actions in the last 7 days, by action. @return array<string, int> */
    private function adminCounts(): array
    {
        $marks = implode(',', array_fill(0, count(self::SENSITIVE_ACTIONS), '?'));
        $rows = $this->db->fetchAll(
            "SELECT a.action, COUNT(*) AS n
               FROM audit_logs a JOIN users u ON u.id = a.user_id JOIN roles r ON r.id = u.role_id
              WHERE COALESCE(a.actor_role, r.code) = 'admin' AND a.action IN ({$marks})
                AND a.created_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY
              GROUP BY a.action ORDER BY n DESC",
            self::SENSITIVE_ACTIONS
        );
        return array_map('intval', array_column($rows, 'n', 'action'));
    }
}
