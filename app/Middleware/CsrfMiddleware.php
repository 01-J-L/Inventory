<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Csrf;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\HttpException;

/**
 * Rejects any state-changing request without a valid CSRF token (HTTP 419).
 * Registered globally, so no POST route can forget it.
 */
final class CsrfMiddleware implements MiddlewareInterface
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function handle(Request $request, callable $next): Response
    {
        if (!in_array($request->method(), self::SAFE_METHODS, true)) {
            $token = $request->input(Csrf::FIELD);
            if (!is_string($token)) {
                $token = $request->header(Csrf::HEADER);
            }
            if (!Csrf::validate(is_string($token) ? $token : null)) {
                throw new HttpException(419, 'Your form has expired. Please reload the page and try again.');
            }
        }
        return $next($request);
    }
}
