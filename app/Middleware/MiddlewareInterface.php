<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Request;
use App\Core\Response;

/**
 * A step that runs before the controller. It either returns a Response
 * itself (to stop the request) or calls $next($request) to continue.
 *
 * Arguments after the colon in a route's middleware string are passed to
 * the constructor, e.g. "permission:sales.create" (added in Phase 4).
 */
interface MiddlewareInterface
{
    /** @param callable(Request): Response $next */
    public function handle(Request $request, callable $next): Response;
}
