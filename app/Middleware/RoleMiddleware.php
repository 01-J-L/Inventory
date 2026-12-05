<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Request;
use App\Core\Response;
use App\Exceptions\HttpException;

/**
 * Route guard for pages that belong to exactly one role:
 * 'role:owner' lets only Owner accounts through, 'role:admin' only Admins.
 *
 * Unlike 'permission:', this is not widened by the Admin's "every permission"
 * grant, so an Admin who types /owner into the address bar gets 403, and an
 * Owner who types /admin gets 403. The role is read from the database on every
 * request (Auth::user()), never from the session or the page.
 * Must come after 'auth'. Each refusal is written to the audit trail.
 */
final class RoleMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    private array $roles;

    public function __construct(string ...$roles)
    {
        $roles = array_values(array_filter(array_map('trim', $roles), static fn ($r) => $r !== ''));
        if ($roles === []) {
            throw new \LogicException("The 'role' middleware needs at least one role code.");
        }
        $this->roles = $roles;
    }

    public function handle(Request $request, callable $next): Response
    {
        $user = requireLogin();
        if (!in_array((string) $user['role_code'], $this->roles, true)) {
            \App\Services\AuditService::log('access.denied', null, null, null, [
                'required_role' => $this->roles,
                'actual_role' => (string) $user['role_code'],
                'request' => $request->method() . ' ' . $request->path(),
            ]);
            throw new HttpException(403, 'This page is only for ' . implode(' / ', array_map('ucfirst', $this->roles)) . ' accounts.');
        }
        return $next($request);
    }
}
