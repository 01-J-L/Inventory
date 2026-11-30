<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Request;
use App\Core\Response;
use App\Services\AuditService;
use Throwable;

/**
 * Route guard: 'permission:sales.create' lets the request through only if the
 * signed-in user's role holds that permission. Several codes separated by
 * commas mean "any of them": 'permission:reports.view,audit.view'.
 *
 * Must come after 'auth' on the route. A refused request gets 403 (the page
 * or JSON), and the attempt is written to the audit trail with the path.
 */
final class PermissionMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    private array $permissions;

    private static ?string $currentPath = null;

    public function __construct(string ...$permissions)
    {
        $permissions = array_values(array_filter(array_map('trim', $permissions), static fn ($p) => $p !== ''));
        if ($permissions === []) {
            throw new \LogicException("The 'permission' middleware needs at least one permission code.");
        }
        $this->permissions = $permissions;
    }

    public function handle(Request $request, callable $next): Response
    {
        self::$currentPath = $request->method() . ' ' . $request->path();
        requirePermission(...$this->permissions);
        return $next($request);
    }

    /** @param list<string> $permissions */
    public static function recordDenial(array $permissions): void
    {
        try {
            AuditService::log('access.denied', null, null, null, [
                'required_any_of' => $permissions,
                'request' => self::$currentPath
                    ?? (($_SERVER['REQUEST_METHOD'] ?? 'CLI') . ' ' . (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH)),
            ]);
        } catch (Throwable) {
            // Never let audit problems turn a 403 into a 500.
        }
    }
}
