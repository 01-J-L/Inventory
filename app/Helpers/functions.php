<?php

declare(strict_types=1);

use App\Core\App;
use App\Core\Config;
use App\Core\Csrf;
use App\Core\Env;
use App\Core\Session;

/*
 * Global helpers used across controllers and views.
 * Authorization helpers (isLoggedIn, hasPermission, ...) are added in Phases 3-4.
 */

if (!function_exists('base_path')) {
    function base_path(string $path = ''): string
    {
        return rtrim(BASE_PATH, '/\\') . ($path === '' ? '' : '/' . ltrim($path, '/\\'));
    }
}

if (!function_exists('storage_path')) {
    function storage_path(string $path = ''): string
    {
        return base_path('storage' . ($path === '' ? '' : '/' . ltrim($path, '/\\')));
    }
}

if (!function_exists('env')) {
    function env(string $key, mixed $default = null): mixed
    {
        return Env::get($key, $default);
    }
}

if (!function_exists('config')) {
    function config(string $key, mixed $default = null): mixed
    {
        return Config::get($key, $default);
    }
}

if (!function_exists('e')) {
    /**
     * Escapes a value for HTML output (text and attribute context).
     * Use for EVERY dynamic value printed in a view.
     */
    function e(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}

if (!function_exists('url')) {
    /** Absolute-path URL inside the app, honouring the XAMPP sub-folder if any. */
    function url(string $path = '/'): string
    {
        $base = App::basePath();
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }
        return $base . '/' . ltrim($path, '/');
    }
}

if (!function_exists('route')) {
    /** @param array<string, string|int> $params */
    function route(string $name, array $params = []): string
    {
        return url(App::router()->pathFor($name, $params));
    }
}

if (!function_exists('asset')) {
    /** URL for a file in public/assets, with a cache-busting version. */
    function asset(string $path): string
    {
        $path = ltrim($path, '/');
        $file = base_path('public/assets/' . $path);
        $version = is_file($file) ? (string) filemtime($file) : '0';
        return url('assets/' . $path) . '?v=' . $version;
    }
}

if (!function_exists('logo_url')) {
    /**
     * Brand logo in public/assets/images. Drop the supplied logo in as
     * logo.png (or logo.svg); the built-in SVG is used until then.
     */
    function logo_url(): string
    {
        foreach (['logo.png', 'logo.webp', 'logo.jpg', 'logo.jpeg', 'logo.svg'] as $file) {
            if (is_file(base_path('public/assets/images/' . $file))) {
                return asset('images/' . $file);
            }
        }
        return asset('images/logo.svg');
    }
}

if (!function_exists('csrf_field')) {
    function csrf_field(): string
    {
        return Csrf::field();
    }
}

if (!function_exists('csrf_token')) {
    function csrf_token(): string
    {
        return Csrf::token();
    }
}

if (!function_exists('old')) {
    /** Previously submitted value after a failed validation. */
    function old(string $key, mixed $default = ''): mixed
    {
        $old = Session::getFlash('old', []);
        return is_array($old) && array_key_exists($key, $old) ? $old[$key] : $default;
    }
}

if (!function_exists('field_error')) {
    /** First validation error for a field, or null. */
    function field_error(string $field): ?string
    {
        $errors = Session::getFlash('errors', []);
        return is_array($errors) && isset($errors[$field][0]) ? (string) $errors[$field][0] : null;
    }
}

if (!function_exists('peso')) {
    /** Formats an amount as Philippine Peso: 1234.5 -> "₱1,234.50", -14200 -> "−₱14,200.00". */
    function peso(int|float|string|null $amount): string
    {
        if ($amount === null || $amount === '') {
            return currency_symbol() . '0.00';
        }
        $value = round((float) $amount, 2);
        $formatted = number_format(abs($value), 2, '.', ',');
        return ($value < 0 ? '−' : '') . currency_symbol() . $formatted;
    }
}

if (!function_exists('currency_symbol')) {
    /** The currency symbol from System Settings (₱ by default). */
    function currency_symbol(): string
    {
        $s = \App\Services\SettingsService::get('company.currency_symbol', '₱');
        return is_string($s) && trim($s) !== '' ? trim($s) : '₱';
    }
}

if (!function_exists('currency_code')) {
    /** The ISO currency code from System Settings (PHP by default). */
    function currency_code(): string
    {
        $c = \App\Services\SettingsService::get('company.currency', 'PHP');
        return is_string($c) && preg_match('/^[A-Z]{3}$/', $c) ? $c : 'PHP';
    }
}

if (!function_exists('company_name')) {
    function company_name(): string
    {
        $n = \App\Services\SettingsService::get('company.name', 'Naturganic Corpo');
        return is_string($n) && trim($n) !== '' ? $n : 'Naturganic Corpo';
    }
}

if (!function_exists('local_datetime')) {
    /**
     * Converts a UTC database timestamp to the business time zone for display.
     * local_datetime('2026-11-27 15:07:00') -> "Nov 27, 2026 11:07 PM" (Asia/Manila).
     */
    function local_datetime(?string $utc, string $format = 'M j, Y g:i A'): string
    {
        if ($utc === null || $utc === '') {
            return '';
        }
        $dt = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
        return $dt->setTimezone(new DateTimeZone((string) config('app.timezone', 'Asia/Manila')))->format($format);
    }
}

if (!function_exists('now_local')) {
    function now_local(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone((string) config('app.timezone', 'Asia/Manila')));
    }
}

/*
 * ---------------------------------------------------------------------
 * Authentication helpers (Phase 3). Role and permission helpers
 * (hasRole, hasPermission, requirePermission) are added in Phase 4.
 * ---------------------------------------------------------------------
 */

if (!function_exists('isLoggedIn')) {
    function isLoggedIn(): bool
    {
        return \App\Core\Auth::check();
    }
}

if (!function_exists('currentUser')) {
    /** @return array<string, mixed>|null the signed-in user (no password hash) */
    function currentUser(): ?array
    {
        return \App\Core\Auth::user();
    }
}

if (!function_exists('requireLogin')) {
    /**
     * Stops the request unless someone is signed in. Browsers are sent to the
     * login page (and back afterwards); API calls receive 401.
     */
    function requireLogin(): array
    {
        $user = \App\Core\Auth::user();
        if ($user === null) {
            throw new \App\Exceptions\HttpException(401, 'Please sign in to continue.');
        }
        return $user;
    }
}

if (!function_exists('safe_next')) {
    /**
     * Accepts only an in-app path for "?next=" redirects, e.g. "/account".
     * Anything else (other sites, "//evil.example", "javascript:") becomes "/".
     */
    function safe_next(mixed $next): string
    {
        if (!is_string($next) || $next === '' || strlen($next) > 300) {
            return '/';
        }
        if (!str_starts_with($next, '/') || str_starts_with($next, '//') || str_starts_with($next, '/\\')
            || preg_match('/[\x00-\x1f\x7f]/', $next)) {
            return '/';
        }
        return $next;
    }
}

/*
 * ---------------------------------------------------------------------
 * Authorization helpers (Phase 4).
 * Always enforce on the server with requirePermission() or the
 * 'permission:<code>' route middleware. Use hasPermission() in views only
 * to decide what to SHOW; hiding a button is never the protection itself.
 * ---------------------------------------------------------------------
 */

if (!function_exists('hasRole')) {
    /** True if the signed-in user has one of the given role codes (warehouse, finance, owner, admin). */
    function hasRole(string ...$roles): bool
    {
        $user = \App\Core\Auth::user();
        return $user !== null && in_array($user['role_code'], $roles, true);
    }
}

if (!function_exists('hasPermission')) {
    /** True if the signed-in user's role holds the permission code, e.g. 'sales.create'. */
    function hasPermission(string $permission): bool
    {
        return \App\Core\Auth::can($permission);
    }
}

if (!function_exists('hasAnyPermission')) {
    function hasAnyPermission(string ...$permissions): bool
    {
        foreach ($permissions as $p) {
            if (\App\Core\Auth::can($p)) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('requirePermission')) {
    /**
     * Stops the request with 403 unless the signed-in user holds at least one
     * of the given permissions (401 / login page if not signed in at all).
     * Every refusal is written to the audit trail.
     *
     * @return array<string, mixed> the signed-in user
     */
    function requirePermission(string ...$permissions): array
    {
        $user = requireLogin();
        if ($permissions === []) {
            throw new \LogicException('requirePermission() needs at least one permission code.');
        }
        if (!hasAnyPermission(...$permissions)) {
            \App\Middleware\PermissionMiddleware::recordDenial($permissions);
            throw new \App\Exceptions\HttpException(403, 'You do not have permission to open this page or perform this action.');
        }
        return $user;
    }
}

if (!function_exists('moduleLevel')) {
    /** 'full', 'read' or 'none' for one of the brief's modules (see config/permissions.php). */
    function moduleLevel(string $module): string
    {
        return \App\Services\PermissionService::moduleLevel($module, \App\Core\Auth::permissions());
    }
}

/*
 * ---------------------------------------------------------------------
 * Interface helpers (Phase 5)
 * ---------------------------------------------------------------------
 */

if (!function_exists('route_exists')) {
    function route_exists(string $name): bool
    {
        return \App\Core\App::router()->has($name);
    }
}

if (!function_exists('navigation')) {
    /**
     * The sidebar for the signed-in user: only sections and items whose route
     * exists and whose permission the role holds (see config/navigation.php).
     *
     * @return list<array{heading: string|null, items: list<array<string, mixed>>}>
     */
    function navigation(string $currentPath = ''): array
    {
        $out = [];
        foreach ((array) config('navigation', []) as $section) {
            $items = [];
            foreach ($section['items'] as $item) {
                if (!route_exists($item['route'])) {
                    continue;
                }
                $allowed = isset($item['roles'])
                    ? hasRole(...$item['roles'])   // one-role pages (the route's 'role:' middleware is the real guard)
                    : ($item['permissions'] === '*' ? isLoggedIn() : hasAnyPermission(...$item['permissions']));
                if (!$allowed) {
                    continue;
                }
                $path = \App\Core\App::router()->pathFor($item['route']);
                $item['url'] = url($path);
                $item['match'] = $path === '/' ? ($currentPath === '/' ? 1 : 0)
                    : (($currentPath === $path || str_starts_with($currentPath, rtrim($path, '/') . '/')) ? strlen($path) : 0);
                $items[] = $item;
            }
            if ($items !== []) {
                $out[] = ['heading' => $section['heading'], 'items' => $items];
            }
        }
        // Only the most specific match is highlighted (/inventory/movements beats /inventory).
        $best = 0;
        foreach ($out as $section) {
            foreach ($section['items'] as $item) {
                $best = max($best, $item['match']);
            }
        }
        foreach ($out as &$section) {
            foreach ($section['items'] as &$item) {
                $item['active'] = $best > 0 && $item['match'] === $best;
                unset($item['match']);
            }
            unset($item);
        }
        unset($section);
        return $out;
    }
}

if (!function_exists('icon')) {
    /**
     * Small inline SVG icon (stroke style, 24x24, inherits text colour).
     * Icon markup is fixed in code, never built from user input.
     */
    function icon(string $name, string $class = 'icon'): string
    {
        static $paths = [
            'home' => '<path d="M3 11.5 12 4l9 7.5"/><path d="M5 10v10h14V10"/><path d="M10 20v-6h4v6"/>',
            'layers' => '<path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 13 9 5 9-5"/>',
            'box' => '<path d="M3 7.5 12 3l9 4.5v9L12 21l-9-4.5v-9Z"/><path d="m3 7.5 9 4.5 9-4.5"/><path d="M12 12v9"/>',
            'truck' => '<path d="M2 6h11v10H2z"/><path d="M13 9h4l4 4v3h-8"/><circle cx="6" cy="18" r="2"/><circle cx="17" cy="18" r="2"/>',
            'building' => '<path d="M4 21V5l8-2v18"/><path d="M12 9h8v12"/><path d="M8 8v.01M8 12v.01M8 16v.01M16 13v.01M16 17v.01"/>',
            'cart' => '<circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2 3h3l2.5 12h12L22 7H6.2"/>',
            'receipt' => '<path d="M6 2h12v20l-3-2-3 2-3-2-3 2V2Z"/><path d="M9 7h6M9 11h6M9 15h4"/>',
            'users' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.5 3.4-5.5 6.5-5.5s5.7 2 6.5 5.5"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18.5 14.8c1.6.8 2.7 2.6 3 5.2"/>',
            'wallet' => '<path d="M3 7h16a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7Z"/><path d="M3 7V6a2 2 0 0 1 2-2h11v3"/><path d="M16 13.5h2"/>',
            'bank' => '<path d="M3 9 12 4l9 5"/><path d="M4 9h16M5 9v9M9.5 9v9M14.5 9v9M19 9v9M3 20h18"/>',
            'chart' => '<path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/>',
            'shield' => '<path d="M12 3 4 6v6c0 4.5 3.4 8 8 9 4.6-1 8-4.5 8-9V6l-8-3Z"/><path d="m9 12 2 2 4-4"/>',
            'user-cog' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.5 3.4-5.5 6.5-5.5 1.4 0 2.7.4 3.8 1.1"/><circle cx="18" cy="17" r="2.5"/><path d="M18 13v1.5M18 19.5V21M14 17h1.5M20.5 17H22"/>',
            'settings' => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9 7 7M17 17l2.1 2.1M4.9 19.1 7 17M17 7l2.1-2.1"/>',
            'upload' => '<path d="M12 16V4"/><path d="m7 9 5-5 5 5"/><path d="M4 16v4h16v-4"/>',
            'pulse' => '<path d="M3 12h4l2-5 4 10 2-5h6"/>',
            'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21c1-4 4-6 8-6s7 2 8 6"/>',
            'logout' => '<path d="M15 4h4v16h-4"/><path d="M10 8l-4 4 4 4"/><path d="M6 12h10"/>',
            'menu' => '<path d="M3 6h18M3 12h18M3 18h18"/>',
            'alert' => '<path d="M12 3 2 20h20L12 3Z"/><path d="M12 10v4M12 17v.01"/>',
            'check' => '<path d="m5 12 5 5L20 7"/>',
            'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
            'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
            'coins' => '<ellipse cx="9" cy="7" rx="6" ry="3"/><path d="M3 7v5c0 1.7 2.7 3 6 3s6-1.3 6-3V7"/><path d="M15 11.5c3.3 0 6 1.3 6 3v4c0 1.7-2.7 3-6 3-1.9 0-3.6-.4-4.7-1.1"/>',
            'trend' => '<path d="m3 17 6-6 4 4 8-8"/><path d="M15 7h6v6"/>',
            'list' => '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
            'tag' => '<path d="M3 12V4h8l10 10-8 8L3 12Z"/><circle cx="7.5" cy="8.5" r="1.5"/>',
            'plus' => '<path d="M12 5v14M5 12h14"/>',
            'edit' => '<path d="M4 20h4L19 9l-4-4L4 16v4Z"/><path d="m14 6 4 4"/>',
            'printer' => '<path d="M6 9V3h12v6"/><path d="M6 17H4v-6h16v6h-2"/><path d="M7 14h10v7H7z"/>',
            'sliders' => '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>',
            'x' => '<path d="M6 6l12 12M18 6 6 18"/>',
            'chevron-down' => '<path d="m6 9 6 6 6-6"/>',
            'arrow-right' => '<path d="M5 12h14M13 6l6 6-6 6"/>',
            'download' => '<path d="M12 4v12"/><path d="m7 11 5 5 5-5"/><path d="M4 20h16"/>',
            'refresh' => '<path d="M20 12a8 8 0 1 1-2.3-5.6"/><path d="M20 4v5h-5"/>',
            'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10h18"/>',
            'clipboard' => '<rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2"/><path d="M9 10h6M9 14h6M9 18h4"/>',
            'warehouse' => '<path d="M3 21V8l9-5 9 5v13"/><path d="M7 21v-8h10v8"/><path d="M7 17h10"/>',
        ];
        $body = $paths[$name] ?? $paths['list'];
        return '<svg class="' . e($class) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" '
            . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $body . '</svg>';
    }
}

if (!function_exists('back_url')) {
    /**
     * Safe "go back" URL: a same-site referrer (with its filters and page)
     * when present, otherwise the named listing route, otherwise home.
     *
     * @param array<string, string|int> $fallbackParams
     */
    function back_url(?string $fallbackRoute = null, array $fallbackParams = []): string
    {
        $fallback = $fallbackRoute !== null && route_exists($fallbackRoute)
            ? route($fallbackRoute, $fallbackParams)
            : url('/');
        return App::request()?->back($fallback) ?? $fallback;
    }
}

if (!function_exists('query_url')) {
    /**
     * Current-page link with some query parameters replaced (filters, pages).
     *
     * @param array<string, mixed> $base current query parameters
     * @param array<string, mixed> $changes parameters to set (null removes)
     */
    function query_url(string $routeName, array $base, array $changes = []): string
    {
        $params = array_merge($base, $changes);
        $params = array_filter($params, static fn ($v) => $v !== null && $v !== '');
        return route($routeName, $params);
    }
}

if (!function_exists('device_label')) {
    /** "Chrome on Windows" from a user-agent string (for sign-in history). */
    function device_label(?string $userAgent): string
    {
        $ua = (string) $userAgent;
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') => 'Opera',
            str_contains($ua, 'Chrome/') => 'Chrome',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Safari/') => 'Safari',
            $ua === '' => 'Unknown',
            default => 'Other',
        };
        $os = match (true) {
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone'), str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Mac OS') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => '',
        };
        return trim($browser . ($os !== '' ? ' on ' . $os : ''));
    }
}

if (!function_exists('login_result_badge')) {
    function login_result_badge(int|string $success, ?string $reason): string
    {
        if ((int) $success === 1) {
            return '<span class="badge badge-soft-success">Signed in</span>';
        }
        $reasons = [
            'bad_password' => 'Wrong password', 'unknown_user' => 'Unknown account', 'locked' => 'Account locked',
            'inactive' => 'Account deactivated', 'ip_throttled' => 'Network blocked',
        ];
        return '<span class="badge badge-soft-danger">' . e($reasons[$reason] ?? 'Failed') . '</span>';
    }
}


/*
 * ---------------------------------------------------------------------
 * Catalogue and inventory display helpers (Phase 6)
 * ---------------------------------------------------------------------
 */

if (!function_exists('canSeeValuation')) {
    /** Peso value of stock: only roles that see reports (Warehouse must not). */
    function canSeeValuation(): bool
    {
        return hasPermission('reports.view');
    }
}

if (!function_exists('canSeeMargins')) {
    /** Profit margin per product: only roles with report visibility. */
    function canSeeMargins(): bool
    {
        return hasPermission('reports.view');
    }
}

if (!function_exists('stock_badge')) {
    function stock_badge(int|string $stock, int|string $reorder): string
    {
        return match (\App\Services\InventoryService::stockState((int) $stock, (int) $reorder)) {
            'out' => '<span class="badge badge-soft-danger">Out of stock</span>',
            'low' => '<span class="badge badge-soft-warning">Low stock</span>',
            default => '<span class="badge badge-soft-success">In stock</span>',
        };
    }
}

if (!function_exists('product_status_badge')) {
    function product_status_badge(string $status): string
    {
        return match ($status) {
            'active' => '<span class="badge badge-soft-success">Active</span>',
            'draft' => '<span class="badge badge-soft-warning" title="Needs unit, cost and selling price">Draft</span>',
            default => '<span class="badge badge-soft-neutral">Inactive</span>',
        };
    }
}

if (!function_exists('money_or_dash')) {
    function money_or_dash(int|float|string|null $amount): string
    {
        return $amount === null || $amount === '' ? '—' : peso($amount);
    }
}

if (!function_exists('qty_change')) {
    /** "+12" in green or "−5" in red, escaped. */
    function qty_change(int|string $qty): string
    {
        $q = (int) $qty;
        return $q > 0
            ? '<span class="font-semibold text-emerald-700">+' . e(number_format($q)) . '</span>'
            : '<span class="font-semibold text-red-600">−' . e(number_format(abs($q))) . '</span>';
    }
}

/*
 * ---------------------------------------------------------------------
 * Purchasing display helpers (Phase 7)
 * ---------------------------------------------------------------------
 */

if (!function_exists('payment_status_badge')) {
    function payment_status_badge(string $status): string
    {
        return match ($status) {
            'paid' => '<span class="badge badge-soft-success">Paid</span>',
            'partial' => '<span class="badge badge-soft-warning">Partly paid</span>',
            default => '<span class="badge badge-soft-danger">Unpaid</span>',
        };
    }
}

if (!function_exists('purchase_status_badge')) {
    function purchase_status_badge(string $status): string
    {
        return $status === 'reversed'
            ? '<span class="badge badge-soft-neutral">Reversed</span>'
            : '<span class="badge badge-soft-success">Completed</span>';
    }
}

if (!function_exists('local_date')) {
    /** A plain business DATE (no time zone conversion), e.g. "Nov 27, 2026". */
    function local_date(?string $date, string $format = 'M j, Y'): string
    {
        if ($date === null || $date === '') {
            return '—';
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10));
        return $d === false ? $date : $d->format($format);
    }
}

/*
 * ---------------------------------------------------------------------
 * Sales display helpers (Phase 8)
 * ---------------------------------------------------------------------
 */

if (!function_exists('sale_status_badge')) {
    function sale_status_badge(string $status): string
    {
        return $status === 'voided'
            ? '<span class="badge badge-soft-danger">Voided</span>'
            : '<span class="badge badge-soft-success">Completed</span>';
    }
}

if (!function_exists('sale_customer')) {
    /** "LANCE (distributor)" or the walk-in name. @param array<string, mixed> $o */
    function sale_customer(array $o): string
    {
        if (($o['customer_type'] ?? '') === 'distributor') {
            return (string) ($o['distributor_name'] ?? 'Distributor');
        }
        return ($o['customer_name'] ?? '') !== '' && $o['customer_name'] !== null ? (string) $o['customer_name'] : 'Walk-in customer';
    }
}

if (!function_exists('method_label')) {
    function method_label(string $code): string
    {
        return \App\Services\SaleService::METHODS[$code] ?? $code;
    }
}

/*
 * ---------------------------------------------------------------------
 * Distributor display helpers (Phase 9)
 * ---------------------------------------------------------------------
 */

if (!function_exists('pct')) {
    /** "29.4%", or a dash when there is nothing to divide by. */
    function pct(?float $value): string
    {
        return $value === null ? '—' : number_format($value, 1) . '%';
    }
}

if (!function_exists('balance_text')) {
    /** "₱1,500.00 owed", "₱50.00 credit" or "Settled", as escaped HTML. */
    function balance_text(string|float|int $balance): string
    {
        $b = (float) $balance;
        if (abs($b) < 0.005) {
            return '<span class="text-slate-500">Settled</span>';
        }
        return $b > 0
            ? '<span class="font-semibold text-red-600">' . e(peso($b)) . '</span> <span class="text-xs text-slate-500">owed</span>'
            : '<span class="font-semibold text-emerald-700">' . e(peso(abs($b))) . '</span> <span class="text-xs text-slate-500">credit</span>';
    }
}

/*
 * ---------------------------------------------------------------------
 * Finance display helpers (Phase 10)
 * ---------------------------------------------------------------------
 */

if (!function_exists('txn_type_label')) {
    function txn_type_label(string $type): string
    {
        return \App\Services\FinanceService::TYPE_LABELS[$type] ?? $type;
    }
}

if (!function_exists('account_type_label')) {
    function account_type_label(string $type): string
    {
        return ['cash' => 'Cash', 'bank' => 'Bank', 'ewallet' => 'E-wallet'][$type] ?? $type;
    }
}

if (!function_exists('signed_amount')) {
    /** "+₱1,000.00" in green or "−₱250.00" in red, escaped HTML. */
    function signed_amount(string $direction, string|float $amount): string
    {
        return $direction === 'in'
            ? '<span class="font-semibold text-emerald-700">+' . e(peso($amount)) . '</span>'
            : '<span class="font-semibold text-red-600">−' . e(peso($amount)) . '</span>';
    }
}

if (!function_exists('txn_source_link')) {
    /** Link to the document behind a funds transaction, when the viewer may open it. @param array<string, mixed> $t */
    function txn_source_link(array $t): string
    {
        $type = (string) ($t['source_type'] ?? '');
        $id = (int) ($t['source_id'] ?? 0);
        if ($id === 0) {
            return '';
        }
        if ($type === 'expenses' && hasPermission('finance.view')) {
            return '<a href="' . e(route('expenses.show', ['id' => $id])) . '">Expense #' . $id . '</a>';
        }
        if ($type === 'payments' && hasPermission('sales.view')) {
            $order = \App\Core\Database::instance()->fetchValue('SELECT sales_order_id FROM payments WHERE id = ?', [$id]);
            return $order ? '<a href="' . e(route('sales.show', ['id' => (int) $order])) . '">View sale</a>' : '';
        }
        if ($type === 'supplier_payments' && hasPermission('purchases.view')) {
            $po = \App\Core\Database::instance()->fetchValue('SELECT purchase_id FROM supplier_payments WHERE id = ?', [$id]);
            return $po ? '<a href="' . e(route('purchases.show', ['id' => (int) $po])) . '">View purchase</a>' : '<a href="' . e(route('funds.deposit')) . '">Supplier deposits</a>';
        }
        return '';
    }
}

/*
 * ---------------------------------------------------------------------
 * Report display helpers (Phase 11)
 * ---------------------------------------------------------------------
 */

if (!function_exists('report_cell')) {
    /** A report value formatted for screen and print, escaped. Negative money in red. */
    function report_cell(mixed $value, string $type): string
    {
        if ($value === null || $value === '') {
            return $type === 'text' ? '' : '<span class="text-slate-500">—</span>';
        }
        return match ($type) {
            'money' => (float) $value < 0 ? '<span class="text-red-600">' . e(peso($value)) . '</span>' : e(peso($value)),
            'int' => (int) $value < 0 ? '<span class="text-red-600">' . e(number_format((int) $value)) . '</span>' : e(number_format((int) $value)),
            'pct' => e(number_format((float) $value, 1) . '%'),
            'date' => e(local_date((string) $value)),
            'datetime' => e(local_datetime((string) $value, 'M j, Y g:i A')),
            default => e((string) $value),
        };
    }
}

if (!function_exists('user_status_badges')) {
    /** Badges for an account: active/deactivated, locked, must change password. */
    function user_status_badges(array $u): string
    {
        if ((int) $u['is_active'] !== 1) {
            return '<span class="badge badge-soft-neutral">Deactivated</span>';
        }
        $out = '<span class="badge badge-soft-success">Active</span>';
        if (!empty($u['locked_until']) && strtotime($u['locked_until'] . ' UTC') > time()) {
            $out .= ' <span class="badge badge-soft-danger">Locked</span>';
        }
        if ((int) $u['must_change_password'] === 1) {
            $out .= ' <span class="badge badge-soft-warning">Must change password</span>';
        }
        return $out;
    }
}

if (!function_exists('import_status_badge')) {
    function import_status_badge(string $status): string
    {
        [$label, $class] = match ($status) {
            'imported' => ['Imported', 'badge-soft-success'],
            'previewed' => ['Ready to confirm', 'badge-soft-warning'],
            'uploaded' => ['Choose columns', 'badge-soft-info'],
            'cancelled' => ['Cancelled', 'badge-soft-neutral'],
            default => ['Failed', 'badge-soft-danger'],
        };
        return '<span class="badge ' . $class . '">' . e($label) . '</span>';
    }
}

if (!function_exists('import_row_badge')) {
    /** Preview status (new/update/duplicate/unchanged/error) or saved result (inserted/updated/skipped/error). */
    function import_row_badge(string $status): string
    {
        [$label, $class] = match ($status) {
            'new' => ['New', 'badge-soft-success'],
            'inserted' => ['Added', 'badge-soft-success'],
            'update', 'updated' => [$status === 'update' ? 'Update' : 'Updated', 'badge-soft-info'],
            'duplicate' => ['Duplicate, skip', 'badge-soft-neutral'],
            'unchanged' => ['No change', 'badge-soft-neutral'],
            'skipped' => ['Skipped', 'badge-soft-neutral'],
            default => ['Error', 'badge-soft-danger'],
        };
        return '<span class="badge ' . $class . '">' . e($label) . '</span>';
    }
}
