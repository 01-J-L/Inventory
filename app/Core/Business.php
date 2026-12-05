<?php

declare(strict_types=1);

namespace App\Core;

/**
 * The active business (MAIN or KMB) for the current request.
 *
 * How the separation works (migration 0012):
 *   - every business-owned table is <name>_all with a business_id column;
 *   - a view with the original name shows only the rows of the business
 *     returned by the SQL function ngc_business(), which reads the
 *     connection variable @ngc_business_id;
 *   - triggers refuse writes for, or links to, another business.
 *
 * This class decides which business is active and makes every Database
 * connection use it (Database::pdo() applies it before each query):
 *   - staff (Warehouse, Finance) always work in their home business
 *     (users.business_id), whatever the session says;
 *   - Owner and Admin may switch between active businesses; the choice is
 *     kept in their session and checked against the database each request;
 *   - before sign-in, in CLI scripts and in tests the default is MAIN (1);
 *   - unscoped() (NULL) is for maintenance scripts that must see everything
 *     (backup, integrity check across businesses). Never used for web pages.
 */
final class Business
{
    public const MAIN = 1;
    public const KMB = 2;

    /** Tables that belong to one business (base table <name>_all, view <name>). */
    public const TABLES = [
        'product_categories', 'suppliers', 'distributors', 'financial_accounts', 'expense_categories',
        'import_batches', 'products', 'product_price_history', 'purchases', 'purchase_items',
        'supplier_payments', 'sales_orders', 'sales_order_items', 'payments', 'funds_transactions',
        'expenses', 'inventory_movements', 'import_rows',
    ];

    /** Roles that may switch between businesses. */
    public const SWITCH_ROLES = ['owner', 'admin'];

    private const SESSION_KEY = 'business_id';

    private static ?int $current = self::MAIN;

    private static bool $scoped = true;

    /** @var array<int, array{id: int, code: string, name: string, is_active: int}>|null */
    private static ?array $list = null;

    /** Active business id, or null in unscoped maintenance mode. */
    public static function id(): ?int
    {
        return self::$scoped ? self::$current : null;
    }

    /** Active business id; refuses to run unscoped. */
    public static function requireId(): int
    {
        return self::id() ?? throw new \LogicException('No active business.');
    }

    /** Makes $id the active business for this request (all connections). */
    public static function use(int $id): void
    {
        if ($id <= 0) {
            throw new \InvalidArgumentException('Invalid business.');
        }
        self::$current = $id;
        self::$scoped = true;
    }

    /** Maintenance only: every business at once. */
    public static function unscoped(): void
    {
        self::$scoped = false;
    }

    /** Back to the default (MAIN, scoped). Tests and scripts. */
    public static function reset(): void
    {
        self::$current = self::MAIN;
        self::$scoped = true;
        self::$list = null;
    }

    public static function canSwitch(?array $user): bool
    {
        return $user !== null && in_array((string) ($user['role_code'] ?? ''), self::SWITCH_ROLES, true);
    }

    /**
     * Decides and applies the business for a signed-in user. Called by the
     * auth middleware on every protected request, before any business query.
     *
     * @param array<string, mixed> $user row from Auth::user() (role_code, business_id)
     */
    public static function applyForUser(array $user, Database $db): int
    {
        $home = (int) ($user['business_id'] ?? self::MAIN) ?: self::MAIN;
        $wanted = $home;
        if (self::canSwitch($user)) {
            $chosen = Session::get(self::SESSION_KEY);
            if (is_int($chosen) && self::isActive($chosen, $db)) {
                $wanted = $chosen;
            } elseif (!self::isActive($home, $db)) {
                $wanted = self::firstActive($db) ?? $home;
            }
        }
        self::use($wanted);
        return $wanted;
    }

    /** Owner/Admin choice of business, kept in the session. */
    public static function choose(int $id, Database $db): void
    {
        if (!self::isActive($id, $db)) {
            throw new \DomainException('That business does not exist or is not active.');
        }
        Session::set(self::SESSION_KEY, $id);
        self::use($id);
    }

    /** @return list<array{id: int, code: string, name: string, is_active: int}> */
    public static function all(Database $db): array
    {
        if (self::$list === null) {
            try {
                $rows = $db->fetchAll('SELECT id, code, name, is_active FROM businesses ORDER BY id');
            } catch (\Throwable) {
                $rows = [];   // before migration 0012
            }
            self::$list = [];
            foreach ($rows as $r) {
                self::$list[(int) $r['id']] = ['id' => (int) $r['id'], 'code' => (string) $r['code'], 'name' => (string) $r['name'], 'is_active' => (int) $r['is_active']];
            }
        }
        return array_values(self::$list);
    }

    /** @return array{id: int, code: string, name: string, is_active: int}|null */
    public static function info(?int $id, Database $db): ?array
    {
        if ($id === null) {
            return null;
        }
        foreach (self::all($db) as $b) {
            if ($b['id'] === $id) {
                return $b;
            }
        }
        return null;
    }

    public static function code(Database $db): string
    {
        return self::info(self::id(), $db)['code'] ?? 'MAIN';
    }

    private static function isActive(int $id, Database $db): bool
    {
        $b = self::info($id, $db);
        return $b !== null && $b['is_active'] === 1;
    }

    private static function firstActive(Database $db): ?int
    {
        foreach (self::all($db) as $b) {
            if ($b['is_active'] === 1) {
                return $b['id'];
            }
        }
        return null;
    }

    /** CREATE OR REPLACE VIEW statements for every business table (after any ALTER of a base table). @return list<string> */
    public static function viewStatements(): array
    {
        $out = [];
        foreach (self::TABLES as $t) {
            $out[] = "CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW `{$t}` AS SELECT * FROM `{$t}_all` WHERE business_id = ngc_business() OR ngc_business() IS NULL";
        }
        $out[] = 'CREATE OR REPLACE ALGORITHM = MERGE SQL SECURITY INVOKER VIEW `audit_logs` AS SELECT * FROM `audit_logs_all` WHERE business_id IS NULL OR business_id = ngc_business() OR ngc_business() IS NULL';
        return $out;
    }
}
