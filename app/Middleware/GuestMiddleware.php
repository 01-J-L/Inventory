<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;

/**
 * For pages only signed-out visitors need (login, forgot password):
 * a signed-in user is sent to the home page instead.
 */
final class GuestMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): Response
    {
        if (Auth::check()) {
            return Response::redirect(route('home'));
        }
        return $next($request);
    }
}
