<?php

declare(strict_types=1);

namespace App\Core;

use App\Exceptions\HttpException;
use App\Middleware\MiddlewareInterface;
use Closure;
use InvalidArgumentException;
use LogicException;

/**
 * Framework-free router.
 *
 *   $router->get('/products/{id:\d+}', [ProductController::class, 'show'])
 *          ->name('products.show')
 *          ->middleware('auth', 'permission:items.view');
 *
 *   $router->group(['prefix' => '/admin', 'middleware' => ['auth']], function (Router $r) { ... });
 *
 * Unknown path -> 404. Known path, wrong method -> 405 with an Allow header.
 * Global middleware (CSRF) runs for every route; route middleware runs after it.
 */
final class Router
{
    /** @var list<Route> */
    private array $routes = [];

    /** @var array<string, Route> */
    private array $named = [];

    /** @var array<string, class-string<MiddlewareInterface>> */
    private array $aliases = [];

    /** @var list<string> */
    private array $global = [];

    /** @var list<array{prefix: string, middleware: list<string>}> */
    private array $groupStack = [];

    /** @param class-string<MiddlewareInterface> $class */
    public function aliasMiddleware(string $alias, string $class): void
    {
        $this->aliases[$alias] = $class;
    }

    /** Middleware that runs on every matched route, in the order given. */
    public function globalMiddleware(string ...$middleware): void
    {
        array_push($this->global, ...$middleware);
    }

    public function get(string $path, array|Closure $handler): Route
    {
        return $this->add(['GET', 'HEAD'], $path, $handler);
    }

    public function post(string $path, array|Closure $handler): Route
    {
        return $this->add(['POST'], $path, $handler);
    }

    public function put(string $path, array|Closure $handler): Route
    {
        return $this->add(['PUT'], $path, $handler);
    }

    public function patch(string $path, array|Closure $handler): Route
    {
        return $this->add(['PATCH'], $path, $handler);
    }

    public function delete(string $path, array|Closure $handler): Route
    {
        return $this->add(['DELETE'], $path, $handler);
    }

    /**
     * @param array{prefix?: string, middleware?: list<string>} $attributes
     * @param callable(Router): void $routes
     */
    public function group(array $attributes, callable $routes): void
    {
        $this->groupStack[] = [
            'prefix' => rtrim($attributes['prefix'] ?? '', '/'),
            'middleware' => $attributes['middleware'] ?? [],
        ];
        try {
            $routes($this);
        } finally {
            array_pop($this->groupStack);
        }
    }

    /** @param list<string> $methods */
    private function add(array $methods, string $path, array|Closure $handler): Route
    {
        if (is_array($handler) && (count($handler) !== 2 || !is_string($handler[0]) || !is_string($handler[1]))) {
            throw new InvalidArgumentException('Route handler must be [Controller::class, "method"] or a Closure.');
        }

        $prefix = '';
        $middleware = [];
        foreach ($this->groupStack as $group) {
            $prefix .= $group['prefix'];
            array_push($middleware, ...$group['middleware']);
        }

        $route = new Route($methods, Request::normalizePath($prefix . '/' . ltrim($path, '/')), $handler, $this);
        $route->middleware(...$middleware);
        $this->routes[] = $route;
        return $route;
    }

    /** @internal called by Route::name() */
    public function registerName(string $name, Route $route): void
    {
        if (isset($this->named[$name])) {
            throw new LogicException("Duplicate route name: {$name}");
        }
        $this->named[$name] = $route;
    }

    /**
     * Builds the path for a named route.
     *
     * @param array<string, string|int> $params
     */
    public function pathFor(string $name, array $params = []): string
    {
        $route = $this->named[$name] ?? throw new InvalidArgumentException("Unknown route name: {$name}");
        return $route->buildPath($params);
    }

    public function has(string $name): bool
    {
        return isset($this->named[$name]);
    }

    /** @return list<Route> */
    public function routes(): array
    {
        return $this->routes;
    }

    public function dispatch(Request $request): Response
    {
        $method = $request->method();
        $path = $request->path();
        $allowed = [];

        foreach ($this->routes as $route) {
            $params = $route->match($path);
            if ($params === null) {
                continue;
            }
            if (!in_array($method, $route->methods(), true)) {
                array_push($allowed, ...$route->methods());
                continue;
            }
            return $this->run($route, $request->withParams($params));
        }

        if ($allowed !== []) {
            $allowed = array_values(array_unique($allowed));
            throw new HttpException(405, 'This action is not allowed here.', ['Allow' => implode(', ', $allowed)]);
        }

        throw new HttpException(404, 'The page you requested was not found.');
    }

    private function run(Route $route, Request $request): Response
    {
        $stack = array_merge($this->global, $route->getMiddleware());

        $core = function (Request $req) use ($route): Response {
            return $this->callHandler($route->handler(), $req);
        };

        $pipeline = array_reduce(
            array_reverse($stack),
            fn (callable $next, string $spec) => function (Request $req) use ($spec, $next): Response {
                return $this->resolveMiddleware($spec)->handle($req, $next);
            },
            $core
        );

        return $pipeline($request);
    }

    private function resolveMiddleware(string $spec): MiddlewareInterface
    {
        [$name, $args] = array_pad(explode(':', $spec, 2), 2, null);
        $class = $this->aliases[$name] ?? $name;
        if (!class_exists($class) || !is_subclass_of($class, MiddlewareInterface::class)) {
            throw new LogicException("Unknown middleware: {$spec}");
        }
        $arguments = $args === null || $args === '' ? [] : explode(',', $args);
        return new $class(...$arguments);
    }

    private function callHandler(array|Closure $handler, Request $request): Response
    {
        if ($handler instanceof Closure) {
            $result = $handler($request);
        } else {
            [$class, $method] = $handler;
            if (!class_exists($class)) {
                throw new LogicException("Controller not found: {$class}");
            }
            $controller = new $class();
            if (!method_exists($controller, $method)) {
                throw new LogicException("Action not found: {$class}::{$method}");
            }
            $result = $controller->{$method}($request);
        }

        if ($result instanceof Response) {
            return $result;
        }
        if (is_string($result)) {
            return Response::html($result);
        }
        if (is_array($result)) {
            return Response::json($result);
        }
        throw new LogicException('A controller action must return a Response, string or array.');
    }
}
