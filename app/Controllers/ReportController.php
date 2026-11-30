<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\AuditService;
use App\Services\ReportService;
use App\Services\SettingsService;
use App\Support\ReportExporter;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Reports and the audit trail.
 *   reports:      reports.view (Finance, Owner, Admin)
 *   user activity and audit trail: audit.view (Finance, Owner, Admin)
 *   export (CSV / Excel): reports.export (Owner, Admin; Finance on request, see config/permissions.php)
 * Every report page can be printed by whoever may view it. Each export is audited.
 */
final class ReportController extends Controller
{
    private function tz(): string
    {
        return (string) Config::get('app.timezone', 'Asia/Manila');
    }

    private function reports(): ReportService
    {
        return new ReportService(Database::instance(), timezone: $this->tz());
    }

    public function index(Request $request): Response
    {
        $groups = [];
        foreach (ReportService::REPORTS as $slug => [$title, $group, $perm, $desc]) {
            if (hasPermission($perm)) {
                $groups[$group][] = ['slug' => $slug, 'title' => $title, 'description' => $desc];
            }
        }
        return $this->view('reports/index', ['title' => 'Reports', 'groups' => $groups]);
    }

    private function guard(string $slug): void
    {
        if (!ReportService::exists($slug)) {
            $this->abort(404, 'Report not found.');
        }
        if (!hasPermission(ReportService::permission($slug))) {
            \App\Middleware\PermissionMiddleware::recordDenial([ReportService::permission($slug)]);
            $this->abort(403, 'You do not have access to this report.');
        }
    }

    public function show(Request $request): Response
    {
        $slug = (string) $request->param('report');
        $this->guard($slug);
        $service = $this->reports();
        $filters = $service->normalise($slug, $request->queryAll());
        return $this->view('reports/show', [
            'title' => ReportService::REPORTS[$slug][0] . ' report',
            'report' => $service->run($slug, $filters),
            'filters' => $filters,
            'fields' => $this->fields($slug),
            'canExport' => hasPermission('reports.export'),
            'xlsx' => ReportExporter::xlsxAvailable(),
        ]);
    }

    public function export(Request $request): Response
    {
        $slug = (string) $request->param('report');
        $this->guard($slug);
        $service = $this->reports();
        $filters = $service->normalise($slug, $request->queryAll());
        return $this->download($request, $service->run($slug, $filters), $filters, route('reports.show', ['report' => $slug]) . '?' . http_build_query($filters));
    }

    // ------------------------------------------------------------ audit trail

    public function audit(Request $request): Response
    {
        $f = $this->auditFilters($request);
        $service = $this->reports();
        return $this->view('audit/index', [
            'title' => 'Audit trail',
            'pager' => $service->audit($f, $this->page($request), 50),
            'query' => $f,
            'options' => $service->auditOptions(),
            'canExport' => hasPermission('reports.export'),
            'xlsx' => ReportExporter::xlsxAvailable(),
        ]);
    }

    public function auditShow(Request $request): Response
    {
        $entry = $this->reports()->auditEntry((int) $request->param('id')) ?? $this->abort(404, 'Audit entry not found.');
        return $this->view('audit/show', ['title' => 'Audit entry #' . $entry['id'], 'entry' => $entry]);
    }

    public function auditExport(Request $request): Response
    {
        $f = $this->auditFilters($request);
        return $this->download($request, $this->reports()->auditReport($f), $f, route('audit.index') . '?' . http_build_query($f));
    }

    /** @return array<string, string> */
    private function auditFilters(Request $request): array
    {
        $f = $this->filters($request, ['from', 'to', 'user', 'action', 'entity', 'entity_id', 'q']);
        // Only real calendar dates (Phase 14: any other text used to reach the date parser and cause a 500).
        foreach (['from', 'to'] as $k) {
            if (isset($f[$k])) {
                $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $f[$k]);
                if ($d === false || $d->format('Y-m-d') !== $f[$k] || $f[$k] < '2000-01-01' || $f[$k] > '2100-12-31') {
                    unset($f[$k]);
                }
            }
        }
        if (isset($f['user']) && !ctype_digit($f['user'])) {
            unset($f['user']);
        }
        if (isset($f['from']) xor isset($f['to'])) {
            $f['from'] ??= '2000-01-01';
            $f['to'] ??= (new DateTimeImmutable('now', new DateTimeZone($this->tz())))->format('Y-m-d');
        }
        return $f;
    }

    // ------------------------------------------------------------ helpers

    /** @param array<string, mixed> $report @param array<string, string> $filters */
    private function download(Request $request, array $report, array $filters, string $back): Response
    {
        $format = $request->query('format') === 'xlsx' ? 'xlsx' : 'csv';
        if ($format === 'xlsx' && !ReportExporter::xlsxAvailable()) {
            $this->flash('warning', 'Excel export needs the PHP zip extension (enable extension=zip in php.ini) or PhpSpreadsheet (composer install). CSV export works now and opens in Excel.');
            return Response::redirect($back);
        }
        $user = currentUser();
        $exporter = new ReportExporter([
            'generated_by' => (string) ($user['full_name'] ?? 'Unknown'),
            'generated_at' => new DateTimeImmutable('now', new DateTimeZone($this->tz())),
            'timezone' => $this->tz(),
            'company' => (string) SettingsService::get('company.name', 'Naturganic Corpo'),
            'filters' => $this->describeFilters($filters),
        ]);
        $body = $format === 'xlsx' ? $exporter->xlsx($report) : $exporter->csv($report);
        AuditService::log('report.exported', null, null, null, ['report' => $report['slug'], 'format' => $format, 'filters' => $filters, 'rows' => count($report['rows'])]);
        $name = ReportExporter::filename($report, $format);
        return new Response($body, 200, [
            'Content-Type' => $format === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** "From Nov 1, 2026 to Nov 28, 2026; Category: Herbs" for export headers. */
    private function describeFilters(array $f): string
    {
        $db = Database::instance();
        $names = [
            'category' => fn ($v) => $db->fetchValue('SELECT name FROM product_categories WHERE id = ?', [(int) $v]),
            'product' => fn ($v) => $db->fetchValue("SELECT CONCAT(name, ' (', sku, ')') FROM products WHERE id = ?", [(int) $v]),
            'distributor' => fn ($v) => $db->fetchValue('SELECT name FROM distributors WHERE id = ?', [(int) $v]),
            'supplier' => fn ($v) => $db->fetchValue('SELECT name FROM suppliers WHERE id = ?', [(int) $v]),
            'account' => fn ($v) => $db->fetchValue('SELECT name FROM financial_accounts WHERE id = ?', [(int) $v]),
            'user' => fn ($v) => (int) $v === 0 ? 'System' : $db->fetchValue('SELECT full_name FROM users WHERE id = ?', [(int) $v]),
            'cashier' => fn ($v) => $db->fetchValue('SELECT full_name FROM users WHERE id = ?', [(int) $v]),
        ];
        $parts = [];
        if (isset($f['from'], $f['to'])) {
            $parts[] = 'From ' . local_date($f['from']) . ' to ' . local_date($f['to']);
        }
        foreach ($f as $k => $v) {
            if (in_array($k, ['from', 'to'], true)) {
                continue;
            }
            $label = ucfirst(str_replace('_', ' ', $k));
            $parts[] = $label . ': ' . (isset($names[$k]) ? (string) ($names[$k]($v) ?: $v) : $v);
        }
        return implode('; ', $parts);
    }

    /** Filter fields shown above each report. @return list<array<string, mixed>> */
    private function fields(string $slug): array
    {
        $db = Database::instance();
        $date = [['name' => 'from', 'label' => 'From', 'type' => 'date'], ['name' => 'to', 'label' => 'To', 'type' => 'date']];
        $opts = static fn (string $sql, string $all = 'All'): array => ['' => $all] + array_column($db->fetchAll($sql), 'label', 'id');
        $category = ['name' => 'category', 'label' => 'Category', 'type' => 'select', 'options' => $opts('SELECT id, name AS label FROM product_categories ORDER BY name')];
        $product = ['name' => 'product', 'label' => 'Product', 'type' => 'select', 'options' => $opts("SELECT id, CONCAT(name, ' (', sku, ')') AS label FROM products ORDER BY name")];
        $distributor = ['name' => 'distributor', 'label' => 'Distributor', 'type' => 'select', 'options' => $opts('SELECT id, name AS label FROM distributors ORDER BY name')];
        $customer = ['name' => 'customer', 'label' => 'Customer', 'type' => 'select', 'options' => ['' => 'All', 'walk_in' => 'Walk-in', 'distributor' => 'Distributors']];
        $cashier = ['name' => 'cashier', 'label' => 'Cashier', 'type' => 'select', 'options' => $opts('SELECT DISTINCT u.id, u.full_name AS label FROM users u JOIN sales_orders o ON o.created_by = u.id ORDER BY u.full_name')];
        return match ($slug) {
            'sales-daily', 'sales-weekly', 'sales-monthly' => array_merge($date, [$category, $product, $customer, $distributor, $cashier]),
            'gross-profit' => array_merge($date, [['name' => 'group', 'label' => 'Group by', 'type' => 'select', 'options' => ['product' => 'Product', 'category' => 'Category', 'month' => 'Month']],
                $category, $product, $customer, $distributor]),
            'distributor-profit' => array_merge($date, [['name' => 'type', 'label' => 'Type', 'type' => 'select', 'options' => ['' => 'All', 'distributor' => 'Distributors', 'direct' => 'Direct']],
                ['name' => 'q', 'label' => 'Search', 'type' => 'search']]),
            'inventory-valuation' => [['name' => 'q', 'label' => 'Search name, SKU or barcode', 'type' => 'search'], $category,
                ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'options' => ['' => 'Draft + active', 'active' => 'Active', 'draft' => 'Draft', 'inactive' => 'Inactive', 'all' => 'All']],
                ['name' => 'stock', 'label' => 'Stock', 'type' => 'select', 'options' => ['' => 'Any', 'ok' => 'In stock', 'low' => 'Low', 'out' => 'Out of stock']]],
            'stock-movement' => array_merge($date, [$category, $product, ['name' => 'status', 'label' => 'Products', 'type' => 'select', 'options' => ['' => 'Draft + active', 'all' => 'Include inactive']]]),
            'purchases' => array_merge($date, [['name' => 'group', 'label' => 'Show', 'type' => 'select', 'options' => ['purchase' => 'Each purchase', 'supplier' => 'By supplier', 'product' => 'By product']],
                ['name' => 'supplier', 'label' => 'Supplier', 'type' => 'select', 'options' => $opts('SELECT id, name AS label FROM suppliers ORDER BY name')], $category, $product,
                ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'options' => ['' => 'Completed', 'reversed' => 'Reversed', 'all' => 'All']]]),
            'expenses' => array_merge($date, [['name' => 'group', 'label' => 'Show', 'type' => 'select', 'options' => ['category' => 'By category', 'account' => 'By account', 'detail' => 'Each expense']],
                ['name' => 'category', 'label' => 'Category', 'type' => 'select', 'options' => $opts('SELECT id, name AS label FROM expense_categories ORDER BY name')],
                ['name' => 'account', 'label' => 'Paid from', 'type' => 'select', 'options' => $opts('SELECT id, name AS label FROM financial_accounts ORDER BY name')],
                ['name' => 'q', 'label' => 'Search', 'type' => 'search']]),
            'user-activity' => array_merge($date, [['name' => 'role', 'label' => 'Role', 'type' => 'select', 'options' => ['' => 'All', 'warehouse' => 'Warehouse Staff', 'finance' => 'Finance', 'owner' => 'Owner', 'admin' => 'Administrator']],
                ['name' => 'user', 'label' => 'User', 'type' => 'select', 'options' => $opts('SELECT id, full_name AS label FROM users ORDER BY full_name')]]),
            default => $date,
        };
    }
}
