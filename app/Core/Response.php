<?php

declare(strict_types=1);

namespace App\Core;

use JsonException;

/**
 * An HTTP response that is built first and sent once, so middleware can
 * inspect or change it and every page receives the same security headers.
 */
final class Response
{
    /** @var array<string, string> */
    private array $headers = [];

    public function __construct(
        private string $body = '',
        private int $status = 200,
        array $headers = [],
    ) {
        foreach ($headers as $name => $value) {
            $this->header($name, $value);
        }
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($body, $status, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    /** @throws JsonException */
    public static function json(mixed $data, int $status = 200): self
    {
        $body = json_encode(
            $data,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
        );
        return new self($body, $status, ['Content-Type' => 'application/json; charset=UTF-8']);
    }

    /**
     * A stored file (receipts are capped at 5 MB, so reading it whole is fine).
     * The type comes from the server's own record, never the request, and the
     * browser is told not to second-guess it.
     */
    public static function file(string $absolutePath, string $mime, string $downloadName, bool $inline = true): self
    {
        $body = (string) file_get_contents($absolutePath);
        $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $downloadName) ?: 'file';
        return new self($body, 200, [
            'Content-Type' => $mime,
            'Content-Length' => (string) strlen($body),
            'Content-Disposition' => ($inline ? 'inline' : 'attachment') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
        ]);
    }

    public static function redirect(string $url, int $status = 302): self
    {
        // Only same-site redirects: an absolute URL to another host is refused
        // to prevent open-redirect abuse through ?next= style parameters.
        if (preg_match('#^(https?:)?//#i', $url)) {
            $appUrl = (string) Config::get('app.url', '');
            $appHost = parse_url($appUrl, PHP_URL_HOST);
            $target = parse_url(str_starts_with($url, '//') ? 'http:' . $url : $url, PHP_URL_HOST);
            if ($appHost === null || $target !== $appHost) {
                $url = url('/');
            }
        }
        return new self('', $status, ['Location' => $url]);
    }

    public function header(string $name, string $value): self
    {
        if (preg_match('/[\r\n]/', $name . $value)) {
            throw new \InvalidArgumentException('Header injection attempt blocked.');
        }
        $this->headers[$this->normalize($name)] = $value;
        return $this;
    }

    public function withStatus(int $status): self
    {
        $this->status = $status;
        return $this;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function getHeader(string $name): ?string
    {
        return $this->headers[$this->normalize($name)] ?? null;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            // An explicit status line with a reason phrase: Apache's mod_php turns
            // status codes it does not know (such as 419) into 500 otherwise.
            $protocol = (string) ($_SERVER['SERVER_PROTOCOL'] ?? 'HTTP/1.1');
            if (!preg_match('#^HTTP/\d(\.\d)?$#', $protocol)) {
                $protocol = 'HTTP/1.1';
            }
            header("{$protocol} {$this->status} " . self::reasonPhrase($this->status), true, $this->status);
            foreach ($this->defaultSecurityHeaders() as $name => $value) {
                if (!isset($this->headers[$name])) {
                    header("{$name}: {$value}");
                }
            }
            foreach ($this->headers as $name => $value) {
                header("{$name}: {$value}");
            }
        }
        echo $this->body;
    }

    public static function reasonPhrase(int $status): string
    {
        return match ($status) {
            200 => 'OK', 201 => 'Created', 204 => 'No Content',
            301 => 'Moved Permanently', 302 => 'Found', 303 => 'See Other', 304 => 'Not Modified',
            400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found',
            405 => 'Method Not Allowed', 410 => 'Gone', 419 => 'Page Expired', 422 => 'Unprocessable Content',
            429 => 'Too Many Requests', 500 => 'Internal Server Error', 503 => 'Service Unavailable',
            default => 'Status',
        };
    }

    /** @return array<string, string> */
    public function defaultSecurityHeaders(): array
    {
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'same-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            // Everything is served from our own origin; no inline scripts.
            'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self'; "
                . "img-src 'self' data:; font-src 'self'; connect-src 'self'; object-src 'none'; "
                . "base-uri 'self'; form-action 'self'; frame-ancestors 'none'",
        ];
        // Pages and API answers may contain business data: never store them in
        // browser or proxy caches (the Back button cannot reveal them after logout).
        $type = (string) $this->getHeader('Content-Type');
        if (str_starts_with($type, 'text/html') || str_starts_with($type, 'application/json')) {
            $headers['Cache-Control'] = 'no-store, private';
            $headers['Pragma'] = 'no-cache';
        }
        if ((bool) Config::get('app.force_https', false)) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }
        if ($this->getHeader('Content-Type') !== null && !str_starts_with((string) $this->getHeader('Content-Type'), 'text/html')) {
            unset($headers['Content-Security-Policy']);
        }
        return $headers;
    }

    private function normalize(string $name): string
    {
        return implode('-', array_map('ucfirst', explode('-', strtolower($name))));
    }
}
