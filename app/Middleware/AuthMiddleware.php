<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;

/**
 * Lets the request through only for a signed-in user with a valid session
 * (see AuthService::resolveSessionUser). Otherwise: browser -> login page,
 * API -> 401.
 *
 * A user who must change their password (first sign-in with a one-time
 * password, or after an Admin reset) can only reach the change-password
 * page and sign out until they do.
 */
final class AuthMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): Response
    {
        $user = requireLogin();

        // MAIN / KMB: staff always work in their home business; Owner and
        // Admin in the one they chose. Applied before any business query runs.
        \App\Core\Business::applyForUser($user, \App\Core\Auth::service()->database());

        if ((int) $user['must_change_password'] === 1) {
            $router = App::router();
            $allowed = [$router->pathFor('account.password'), $router->pathFor('account.password.update'), $router->pathFor('logout')];
            if (!in_array($request->path(), $allowed, true)) {
                Session::flash('message', ['type' => 'warning', 'text' => 'Please set a new password before continuing.']);
                return Response::redirect(route('account.password'));
            }
        }

        return $next($request);
    }
}
