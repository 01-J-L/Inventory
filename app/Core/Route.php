<?php

declare(strict_types=1);

namespace App\Core;

use Closure;
use InvalidArgumentException;

/**
 * One registered route. Path placeholders:
 *   {id}         any single segment (no "/")
 *   {id:\d+}     segment that must match the given regex
 */
final class Route
{
    private string $regex;

    /** @var list<string> */
    private array $paramNames = [];

    /** @var list<string> */
    private array $middleware = [];

    private ?string $name = null;

    /** @param list<string> $methods */
    public function __construct(
        private array $methods,
        private string $path,
        private array|Closure $handler,
        private Router $router,
    ) {
        $this->regex = $this->compile($path);
    }

    private function compile(string $path): string
    {
        $regex = '';
        foreach ($this->segments($path) as $part) {
            if (is_string($part)) {
                $regex .= preg_quote($part, '#');
                continue;
            }
            [$name, $pattern] = $part;
            $this->paramNames[] = $name;
            $regex .= '(?P<' . $name . '>' . ($pattern ?? '[^/]+') . ')';
        }
        if (@preg_match('#^' . $regex . '$#u', '') === false) {
            throw new InvalidArgumentException("Invalid route pattern: {$path}");
        }
        return '#^' . $regex . '$#u';
    }

    /**
     * Splits a route path into literal text and {name} / {name:pattern}
     * placeholders. Braces inside a pattern are allowed, e.g. {token:[0-9a-f]{64}}.
     *
     * @return list<string|array{0: string, 1: string|null}>
     */
    private function segments(string $path): array
    {
        $parts = [];
        $literal = '';
        $len = strlen($path);
        for ($i = 0; $i < $len; $i++) {
            if ($path[$i] !== '{') {
                $literal .= $path[$i];
                continue;
            }
            $depth = 1;
            $j = $i + 1;
            while ($j < $len && $depth > 0) {
                $depth += $path[$j] === '{' ? 1 : ($path[$j] === '}' ? -1 : 0);
                $j++;
            }
            if ($depth !== 0) {
                throw new InvalidArgumentException("Unclosed placeholder in route: {$path}");
            }
            $inner = substr($path, $i + 1, $j - $i - 2);
            [$name, $pattern] = array_pad(explode(':', $inner, 2), 2, null);
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $name)) {
                throw new InvalidArgumentException("Invalid placeholder name in route: {$path}");
            }
            if ($literal !== '') {
                $parts[] = $literal;
                $literal = '';
            }
            $parts[] = [$name, $pattern];
            $i = $j - 1;
        }
        if ($literal !== '') {
            $parts[] = $literal;
        }
        return $parts;
    }

    /** @return array<string, string>|null parameters if the path matches */
    public function match(string $path): ?array
    {
        if (!preg_match($this->regex, $path, $m)) {
            return null;
        }
        $params = [];
        foreach ($this->paramNames as $name) {
            $params[$name] = $m[$name];
        }
        return $params;
    }

    public function name(string $name): self
    {
        $this->name = $name;
        $this->router->registerName($name, $this);
        return $this;
    }

    public function middleware(string ...$middleware): self
    {
        foreach ($middleware as $m) {
            if (!in_array($m, $this->middleware, true)) {
                $this->middleware[] = $m;
            }
        }
        return $this;
    }

    /** @param array<string, string|int> $params */
    public function buildPath(array $params): string
    {
        $path = '';
        foreach ($this->segments($this->path) as $part) {
            if (is_string($part)) {
                $path .= $part;
                continue;
            }
            [$name, $pattern] = $part;
            if (!array_key_exists($name, $params)) {
                throw new InvalidArgumentException("Missing route parameter: {$name}");
            }
            $value = (string) $params[$name];
            if ($pattern !== null && !preg_match('#^(?:' . $pattern . ')$#u', $value)) {
                throw new InvalidArgumentException("Route parameter {$name} does not match its pattern.");
            }
            $path .= rawurlencode($value);
            unset($params[$name]);
        }

        // Leftover parameters become the query string.
        if ($params !== []) {
            $path .= '?' . http_build_query($params);
        }
        return $path;
    }

    /** @return list<string> */
    public function methods(): array
    {
        return $this->methods;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function handler(): array|Closure
    {
        return $this->handler;
    }

    /** @return list<string> */
    public function getMiddleware(): array
    {
        return $this->middleware;
    }

    public function getName(): ?string
    {
        return $this->name;
    }
}
