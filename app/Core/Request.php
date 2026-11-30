<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Immutable view of the current HTTP request.
 */
final class Request
{
    /** @var array<string, string> route parameters, set by the Router */
    private array $params = [];

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, mixed> $server
     * @param array<string, mixed> $files
     * @param array<string, string> $cookies
     */
    public function __construct(
        private string $method,
        private string $path,
        private array $query = [],
        private array $body = [],
        private array $server = [],
        private array $files = [],
        private array $cookies = [],
        private string $basePath = '',
    ) {
    }

    /**
     * Removes NUL bytes from every submitted value (Phase 14: a NUL in a
     * filter reached PHP's date functions, which throw on it). No form of
     * this application ever needs one.
     *
     * @param array<mixed> $values
     * @return array<mixed>
     */
    private static function clean(array $values, int $depth = 0): array
    {
        if ($depth > 5) {
            return [];
        }
        foreach ($values as $k => $v) {
            if (is_array($v)) {
                $values[$k] = self::clean($v, $depth + 1);
            } elseif (is_string($v) && str_contains($v, "\0")) {
                $values[$k] = str_replace("\0", '', $v);
            }
        }
        return $values;
    }

    public static function fromGlobals(): self
    {
        $server = $_SERVER;
        $basePath = self::detectBasePath($server);

        $uri = (string) ($server['REQUEST_URI'] ?? '/');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
        $path = rawurldecode($path);
        if ($basePath !== '' && str_starts_with($path, $basePath)) {
            $path = substr($path, strlen($basePath));
        }
        if (str_starts_with($path, '/index.php')) {
            $path = substr($path, strlen('/index.php'));
        }

        $body = $_POST;
        $contentType = strtolower((string) ($server['CONTENT_TYPE'] ?? ''));
        if (str_contains($contentType, 'application/json')) {
            $decoded = json_decode((string) file_get_contents('php://input'), true);
            $body = is_array($decoded) ? $decoded : [];
        }

        $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
        // HTML forms can only send GET/POST; allow a hidden _method for PUT/PATCH/DELETE.
        if ($method === 'POST' && isset($body['_method']) && is_string($body['_method'])) {
            $override = strtoupper($body['_method']);
            if (in_array($override, ['PUT', 'PATCH', 'DELETE'], true)) {
                $method = $override;
            }
        }

        return new self($method, self::normalizePath($path), self::clean($_GET), self::clean($body), $server, $_FILES, $_COOKIE, $basePath);
    }

    /**
     * The URL prefix the app is served under, e.g. "/naturganic-pos/public"
     * on XAMPP, or "" when public/ is the document root (Laragon, production).
     */
    public static function detectBasePath(array $server): string
    {
        $script = str_replace('\\', '/', (string) ($server['SCRIPT_NAME'] ?? ''));
        $dir = rtrim(dirname($script), '/');
        return ($dir === '.' || $dir === '/') ? '' : $dir;
    }

    public static function normalizePath(string $path): string
    {
        $path = '/' . trim(preg_replace('#/+#', '/', $path) ?? '', '/');
        return $path;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function basePath(): string
    {
        return $this->basePath;
    }

    public function isMethod(string $method): bool
    {
        return $this->method === strtoupper($method);
    }

    /** Reads from the body first, then the query string. */
    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $this->query[$key] ?? $default;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    /** The whole query string (callers must whitelist what they use). @return array<string, mixed> */
    public function queryAll(): array
    {
        return $this->query;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return array_merge($this->query, $this->body);
    }

    /** @param list<string> $keys @return array<string, mixed> */
    public function only(array $keys): array
    {
        $all = $this->all();
        return array_intersect_key($all, array_flip($keys));
    }

    /** @return array<string, mixed>|null */
    public function file(string $key): ?array
    {
        $f = $this->files[$key] ?? null;
        return is_array($f) ? $f : null;
    }

    public function cookie(string $key): ?string
    {
        return $this->cookies[$key] ?? null;
    }

    public function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        $value = $this->server[$key] ?? null;
        if ($value === null && strcasecmp($name, 'Content-Type') === 0) {
            $value = $this->server['CONTENT_TYPE'] ?? null;
        }
        return $value === null ? null : (string) $value;
    }

    public function ip(): string
    {
        // REMOTE_ADDR only. Forwarded headers are trivially spoofed unless a
        // trusted proxy is configured, which Phase 15 handles explicitly.
        return (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public function userAgent(): string
    {
        return mb_substr((string) ($this->server['HTTP_USER_AGENT'] ?? ''), 0, 255);
    }

    public function isSecure(): bool
    {
        $https = strtolower((string) ($this->server['HTTPS'] ?? ''));
        return ($https !== '' && $https !== 'off') || (int) ($this->server['SERVER_PORT'] ?? 0) === 443;
    }

    public function wantsJson(): bool
    {
        $accept = strtolower((string) ($this->server['HTTP_ACCEPT'] ?? ''));
        return str_contains($accept, 'application/json')
            || strtolower((string) ($this->server['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
    }

    public function referer(): ?string
    {
        $r = $this->server['HTTP_REFERER'] ?? null;
        return is_string($r) ? $r : null;
    }

    /**
     * Where "go back" should lead: the Referer only when it points at this
     * site (never an outside address), otherwise the given fallback.
     */
    public function back(?string $fallback = null): string
    {
        $ref = $this->referer();
        if ($ref !== null) {
            $parts = parse_url($ref);
            $host = strtolower((string) ($this->server['HTTP_HOST'] ?? ''));
            $refHost = strtolower(($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : ''));
            if ($parts !== false && $host !== '' && $refHost === $host && in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
                return $ref;
            }
        }
        if ($fallback !== null) {
            return $fallback;
        }
        return url('/');
    }

    /** @param array<string, string> $params */
    public function withParams(array $params): self
    {
        $clone = clone $this;
        $clone->params = $params;
        return $clone;
    }

    public function param(string $key, ?string $default = null): ?string
    {
        return $this->params[$key] ?? $default;
    }

    /** @return array<string, string> */
    public function params(): array
    {
        return $this->params;
    }
}
