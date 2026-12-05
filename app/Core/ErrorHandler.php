<?php

declare(strict_types=1);

namespace App\Core;

use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;
use ErrorException;
use Throwable;

/**
 * Turns every PHP warning, notice and uncaught exception into one of:
 *  - a redirect back with form errors (ValidationException, HTML request);
 *  - a 422 JSON body (ValidationException, JSON request);
 *  - an error page or JSON body with the right status (HttpException);
 *  - a generic 500 page with a reference ID (anything else).
 *
 * Details (message, file, trace) are shown only when APP_DEBUG=true.
 * In production the user sees the reference ID; the details go to the log.
 */
final class ErrorHandler
{
    private static ?Request $request = null;

    public static function register(): void
    {
        error_reporting(E_ALL);
        ini_set('display_errors', '0');
        ini_set('log_errors', '1');

        set_error_handler([self::class, 'handleError']);
        set_exception_handler([self::class, 'handleUncaught']);
        register_shutdown_function([self::class, 'handleShutdown']);
    }

    public static function setRequest(Request $request): void
    {
        self::$request = $request;
    }

    /** Converts warnings/notices into exceptions so they cannot be silently ignored. */
    public static function handleError(int $severity, string $message, string $file = '', int $line = 0): bool
    {
        if (!(error_reporting() & $severity)) {
            return false; // suppressed with @
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }

    public static function handleUncaught(Throwable $e): void
    {
        try {
            self::render($e, self::$request)->send();
        } catch (Throwable $inner) {
            // Last resort: never show a raw stack trace to the browser.
            Logger::critical('Error while rendering an error page', Logger::exceptionContext($inner));
            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: text/plain; charset=UTF-8');
            }
            echo 'An unexpected error occurred.';
        }
    }

    public static function handleShutdown(): void
    {
        $error = error_get_last();
        if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            self::handleUncaught(new ErrorException($error['message'], 0, $error['type'], $error['file'], $error['line']));
        }
    }

    public static function render(Throwable $e, ?Request $request): Response
    {
        $wantsJson = $request?->wantsJson() ?? false;

        if ($e instanceof ValidationException) {
            if ($wantsJson) {
                return Response::json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
            }
            Session::flash('errors', $e->errors());
            Session::flash('old', $e->oldInput());
            $back = $request?->back() ?? url('/');
            return Response::redirect($back);
        }

        if ($e instanceof HttpException && $e->status() === 401 && !$wantsJson && PHP_SAPI !== 'cli') {
            // Not signed in: send the browser to the login page, then back here.
            $failure = Auth::failure();
            $notice = match ($failure) {
                'expired' => 'You were signed out after a period of inactivity. Please sign in again.',
                'revoked' => 'Your session has ended. Please sign in again.',
                'inactive' => 'This account has been deactivated. Please contact your Administrator.',
                'role_changed' => 'Your account role was changed. Please sign in again on the matching sign-in page.',
                default => null,
            };
            if ($notice !== null) {
                Session::flash('message', ['type' => $failure === 'inactive' ? 'danger' : 'warning', 'text' => $notice]);
            }
            $next = $request !== null && $request->isMethod('GET') ? $request->path() : '/';
            $params = $next !== '/' ? ['next' => $next] : [];
            $path = $request?->path() ?? '/';
            $loginRoute = match (true) {
                $path === '/owner' || str_starts_with($path, '/owner/') => 'owner.login',
                $path === '/admin' || str_starts_with($path, '/admin/') => 'admin.login',
                default => 'login',
            };
            return Response::redirect(route($loginRoute, $params));
        }

        if ($e instanceof HttpException) {
            $status = $e->status();
            $message = $e->getMessage() !== '' ? $e->getMessage() : self::defaultMessage($status);
            if ($status >= 500) {
                Logger::error('HTTP ' . $status, Logger::exceptionContext($e));
            } elseif (in_array($status, [403, 419], true)) {
                Logger::warning('HTTP ' . $status, [
                    'path' => $request?->path(), 'method' => $request?->method(), 'ip' => $request?->ip(),
                ]);
            }
            $response = self::page($status, $message, null, $request, $wantsJson);
            foreach ($e->headers() as $name => $value) {
                $response->header($name, $value);
            }
            return $response;
        }

        $reference = strtoupper(bin2hex(random_bytes(4)));
        Logger::error("Unhandled exception [ref {$reference}]", Logger::exceptionContext($e) + [
            'path' => $request?->path(),
            'method' => $request?->method(),
        ]);

        $debug = (bool) Config::get('app.debug', false);
        $detail = $debug
            ? get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getFile() . ':' . $e->getLine() . "\n\n" . $e->getTraceAsString()
            : null;

        return self::page(500, "Something went wrong on our side. Reference: {$reference}", $detail, $request, $wantsJson);
    }

    private static function page(int $status, string $message, ?string $detail, ?Request $request, bool $json): Response
    {
        if ($json || PHP_SAPI === 'cli') {
            if (PHP_SAPI === 'cli' && !$json) {
                return new Response("Error {$status}: {$message}\n" . ($detail ?? '') . "\n", $status);
            }
            $body = ['status' => $status, 'message' => $message];
            if ($detail !== null) {
                $body['detail'] = $detail;
            }
            return Response::json($body, $status);
        }

        $template = in_array($status, [403, 404, 405, 419], true) ? "errors/{$status}" : 'errors/500';
        try {
            $html = View::render($template, [
                'title' => self::defaultMessage($status),
                'status' => $status,
                'message' => $message,
                'detail' => $detail,
            ], 'layouts/minimal');
        } catch (Throwable) {
            $html = '<!doctype html><meta charset="utf-8"><title>Error</title><p>'
                . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';
        }
        return Response::html($html, $status);
    }

    public static function defaultMessage(int $status): string
    {
        return match ($status) {
            400 => 'Bad request',
            401 => 'Please sign in',
            403 => 'Access denied',
            404 => 'Page not found',
            405 => 'Method not allowed',
            419 => 'Page expired',
            422 => 'Invalid data',
            429 => 'Too many attempts',
            503 => 'Service unavailable',
            default => 'Server error',
        };
    }
}
