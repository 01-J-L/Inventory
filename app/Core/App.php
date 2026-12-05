<?php

declare(strict_types=1);

namespace App\Core;

use App\Middleware\CsrfMiddleware;
use RuntimeException;
use Throwable;

/**
 * Application kernel: boots configuration, error handling and the session,
 * loads the routes, dispatches the request and sends the response.
 */
final class App
{
    private static ?Router $router = null;

    private static string $basePath = '';

    private static ?Request $request = null;

    /** The request being handled (null in CLI scripts). */
    public static function request(): ?Request
    {
        return self::$request;
    }

    public static function setRequest(?Request $request): void
    {
        self::$request = $request;
    }

    private static bool $booted = false;

    /** Loads .env and config. Safe to call from web, CLI tools and tests. */
    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }
        Env::load(base_path('.env'));
        Config::loadDirectory(base_path('config'));

        $tz = (string) Config::get('app.timezone', 'Asia/Manila');
        if (!@date_default_timezone_set($tz)) {
            throw new RuntimeException("Invalid APP_TIMEZONE: {$tz}");
        }

        ErrorHandler::register();
        self::$booted = true;
    }

    public static function router(): Router
    {
        if (self::$router === null) {
            $router = new Router();
            $router->aliasMiddleware('csrf', CsrfMiddleware::class);
            $router->aliasMiddleware('auth', \App\Middleware\AuthMiddleware::class);
            $router->aliasMiddleware('guest', \App\Middleware\GuestMiddleware::class);
            $router->aliasMiddleware('permission', \App\Middleware\PermissionMiddleware::class);
            $router->aliasMiddleware('role', \App\Middleware\RoleMiddleware::class);
            $router->globalMiddleware('csrf');

            $routesFile = base_path('routes/web.php');
            (static function (Router $router) use ($routesFile): void {
                require $routesFile;
            })($router);

            self::$router = $router;
        }
        return self::$router;
    }

    /** Replaces the router (tests only). */
    public static function setRouter(?Router $router): void
    {
        self::$router = $router;
    }

    public static function basePath(): string
    {
        return self::$basePath;
    }

    public static function setBasePath(string $basePath): void
    {
        self::$basePath = rtrim($basePath, '/');
    }

    /** Web entry point, called from public/index.php. */
    /**
     * The Admin's time zone (System Settings) replaces APP_TIMEZONE from .env
     * for the request. An invalid or missing value keeps the .env one.
     */
    public static function applyStoredSettings(): void
    {
        $tz = \App\Services\SettingsService::get('company.timezone');
        if (is_string($tz) && $tz !== '' && $tz !== Config::get('app.timezone') && in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            Config::set('app.timezone', $tz);
            date_default_timezone_set($tz);
        }
    }

    public static function run(): void
    {
        self::boot();

        $request = Request::fromGlobals();
        self::$request = $request;
        self::setBasePath($request->basePath());
        ErrorHandler::setRequest($request);
        \App\Services\AuditService::setRequestContext($request->ip(), $request->userAgent());
        self::applyStoredSettings();

        try {
            if ((bool) Config::get('app.force_https', false) && !$request->isSecure()) {
                $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
                $appHost = (string) parse_url((string) Config::get('app.url', ''), PHP_URL_HOST);
                if ($appHost !== '' && strcasecmp($host, $appHost) === 0) {
                    Response::redirect('https://' . $appHost . ($_SERVER['REQUEST_URI'] ?? '/'), 301)->send();
                    return;
                }
            }

            Session::start($request->basePath());
            $response = self::router()->dispatch($request);
        } catch (Throwable $e) {
            $response = ErrorHandler::render($e, $request);
        }

        if ($request->isMethod('HEAD')) {
            $response = new Response('', $response->status(), $response->headers());
        }
        $response->send();
    }
}
