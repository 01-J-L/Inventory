<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Session;
use App\Exceptions\HttpException;
use App\Support\BusinessContext;

/**
 * MAIN and KMB: which business (workspace) a signed-in user works in.
 *
 *  - Owner and Administrator (role owner/admin AND permission businesses.switch)
 *    may work in every active business and switch at any time.
 *  - Finance and Warehouse Staff work only in the one business on their
 *    account (users.business_id); they have no switcher and every switch
 *    request from them is refused (403) and audited.
 *  - The choice is kept in the server-side session, never in a cookie or
 *    form field, and is checked again on every request (resolve()), so a
 *    changed role, permission or deactivated business takes effect on the
 *    user's next click. users.business_id is the business they start in.
 */
final class BusinessService
{
    public const SESSION_KEY = '_business_id';

    /** Roles that may switch businesses (also need the businesses.switch permission). */
    public const SWITCH_ROLES = ['admin', 'owner'];

    private static ?Database $defaultDb = null;

    public function __construct(private Database $db)
    {
    }

    /** Points the request-level lookups (middleware, top bar) at another connection (tests). */
    public static function useDatabase(?Database $db): void
    {
        self::$defaultDb = $db;
    }

    /** The service on the application's database (or the one set by useDatabase()). */
    public static function default(): self
    {
        return new self(self::$defaultDb ?? Database::instance());
    }

    /** @return list<array<string, mixed>> businesses in menu order (sort_order: MAIN, then KMB) */
    public function all(bool $activeOnly = true): array
    {
        return $this->db->fetchAll(
            'SELECT id, code, name, description, logo, number_prefix, theme, is_active FROM businesses'
            . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY sort_order, id'
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetch('SELECT id, code, name, description, logo, number_prefix, theme, is_active FROM businesses WHERE id = ?', [$id]);
    }

    /** @return array<string, mixed>|null */
    public function findByCode(string $code): ?array
    {
        return $this->db->fetch('SELECT id, code, name, description, logo, number_prefix, theme, is_active FROM businesses WHERE code = ?', [strtoupper($code)]);
    }

    /** Owner and Administrator: every business. @param array<string, mixed> $user signed-in user row (role_code, role_id) */
    public static function canAccessAll(array $user): bool
    {
        return in_array((string) ($user['role_code'] ?? ''), self::SWITCH_ROLES, true)
            && in_array('businesses.switch', PermissionService::forRole((int) $user['role_id']), true);
    }

    /**
     * The active businesses this user may work in, in menu order (MAIN, KMB).
     *
     * @param array<string, mixed> $user
     * @return list<array<string, mixed>>
     */
    public function accessibleFor(array $user): array
    {
        if (self::canAccessAll($user)) {
            return $this->all();
        }
        // Finance and Warehouse Staff: only the business on their account.
        return $this->db->fetchAll(
            'SELECT id, code, name, description, logo, number_prefix, theme, is_active
               FROM businesses WHERE is_active = 1 AND id = ?',
            [(int) $user['business_id']]
        );
    }

    /** True for Owner and Administrator when there is more than one business to switch to. */
    public function canSwitch(array $user): bool
    {
        return self::canAccessAll($user) && count($this->all()) > 1;
    }

    /**
     * The business this request works in, checked against the user's access.
     * Also stores it in the session.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     * @throws HttpException 403 when the user has no active business to work in
     */
    public function resolve(array $user): array
    {
        $allowed = array_column($this->accessibleFor($user), null, 'id');
        $chosen = null;
        $sessionId = Session::get(self::SESSION_KEY);
        if ((is_int($sessionId) || (is_string($sessionId) && ctype_digit($sessionId))) && isset($allowed[(int) $sessionId])) {
            $chosen = $allowed[(int) $sessionId];
        }
        $chosen ??= $allowed[(int) $user['business_id']] ?? (array_values($allowed)[0] ?? null);

        if ($chosen === null) {
            throw new HttpException(403, 'Your account has no active business to work in. Ask an Administrator to assign one.');
        }
        if (Session::get(self::SESSION_KEY) !== (int) $chosen['id']) {
            Session::set(self::SESSION_KEY, (int) $chosen['id']);
        }
        return $chosen;
    }

    /**
     * Switches the user's workspace. Audited with the previous and the selected
     * business, the user's role and (via AuditService) the IP address.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed> the selected business
     * @throws HttpException 403 when the business is unknown, inactive or not one of the user's
     */
    public function switchTo(array $user, mixed $target): array
    {
        $business = null;
        // Only Owner and Administrator switch; a request from anyone else is refused
        // whatever it names, even their own business (the role is checked every time).
        if (self::canAccessAll($user) && is_string($target) && preg_match('/^[A-Za-z0-9_]{1,20}$/', $target)) {
            $wanted = strtoupper($target);
            foreach ($this->accessibleFor($user) as $b) {
                if ($b['code'] === $wanted || (ctype_digit($target) && (int) $b['id'] === (int) $target)) {
                    $business = $b;
                }
            }
        }
        if ($business === null) {
            AuditService::log('business.switch_denied', 'businesses', null, null, [
                'requested' => is_scalar($target) ? mb_substr((string) $target, 0, 40) : null,
                'role' => $user['role_code'] ?? null,
            ], actorId: (int) $user['id'], businessId: BusinessContext::isSet() ? BusinessContext::id() : null);
            throw new HttpException(403, 'You do not have access to that business.');
        }

        $previous = BusinessContext::isSet() ? BusinessContext::current() : null;
        Session::set(self::SESSION_KEY, (int) $business['id']);
        BusinessContext::set($business);

        if ($previous === null || (int) $previous['id'] !== (int) $business['id']) {
            AuditService::log('business.switched', 'businesses', (int) $business['id'],
                ['business_id' => $previous['id'] ?? null, 'business' => $previous['code'] ?? null],
                ['business_id' => (int) $business['id'], 'business' => $business['code'], 'role' => $user['role_code'] ?? null],
                actorId: (int) $user['id'], businessId: (int) $business['id']);
        }
        return $business;
    }
}
