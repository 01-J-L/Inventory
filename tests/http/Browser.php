<?php

declare(strict_types=1);

use App\Core\Config;

/** A tiny browser: one cookie jar, no automatic redirects. */
final class Browser
{
    private string $jar;

    public function __construct(private string $base)
    {
        $this->jar = tempnam(sys_get_temp_dir(), 'jar');
    }

    public function __destruct()
    {
        @unlink($this->jar);
    }

    /** @return array{status: int, headers: array<string, list<string>>, body: string} */
    public function request(string $method, string $path, array $fields = [], array $extraHeaders = []): array
    {
        $ch = curl_init(str_starts_with($path, 'http') ? $path : $this->base . $path);
        $headers = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_USERAGENT => 'NaturganicSecurityCheck/1.0',
            CURLOPT_HTTPHEADER => $extraHeaders,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $headers[strtolower(trim($k))][] = trim($v);
                }
                return strlen($line);
            },
        ]);
        if ($method === 'POST') {
            $hasFile = array_filter($fields, static fn ($v) => $v instanceof \CURLFile) !== [];
            curl_setopt($ch, CURLOPT_POSTFIELDS, $hasFile ? $fields : http_build_query($fields));   // multipart when a file is attached
        }
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'headers' => $headers, 'body' => $body];
    }

    public function get(string $path): array
    {
        return $this->request('GET', $path);
    }

    public function post(string $path, array $fields): array
    {
        return $this->request('POST', $path, $fields);
    }

    /** CSRF token from the last page that has a form. */
    public static function token(array $page): string
    {
        return preg_match('/name="_token" value="([0-9a-f]{64})"/', $page['body'], $m) ? $m[1] : '';
    }

    public function sessionCookie(): ?string
    {
        foreach (file($this->jar) ?: [] as $line) {
            $cols = explode("\t", trim($line));
            if (count($cols) === 7 && $cols[5] === (string) Config::get('session.name', 'ngc_session')) {
                return $cols[6];
            }
        }
        return null;
    }

    public function setSessionCookie(string $value): void
    {
        $lines = [];
        foreach (file($this->jar) ?: [] as $line) {
            $cols = explode("\t", rtrim($line, "\n"));
            if (count($cols) === 7 && $cols[5] === (string) Config::get('session.name', 'ngc_session')) {
                $cols[6] = $value;
                $line = implode("\t", $cols) . "\n";
            }
            $lines[] = $line;
        }
        file_put_contents($this->jar, implode('', $lines));
    }

    /**
     * Signs in; returns the response to the POST. Each role has its own page:
     * $portal 'staff' (/login: Warehouse, Finance), 'owner' (/ownerlogin), 'admin' (/adminlogin).
     */
    public function login(string $identifier, string $password, string $next = '/', string $portal = 'staff'): array
    {
        $path = ['staff' => '/login', 'owner' => '/ownerlogin', 'admin' => '/adminlogin'][$portal] ?? '/login';
        $page = $this->get($path . ($next !== '/' ? '?next=' . rawurlencode($next) : ''));
        return $this->post($path, ['_token' => self::token($page), 'identifier' => $identifier, 'password' => $password, 'next' => $next]);
    }

    /** The sign-in page for a role code. */
    public static function portalFor(string $role): string
    {
        return match ($role) {
            'owner' => 'owner',
            'admin' => 'admin',
            default => 'staff',
        };
    }

    /** Multipart POST with files: $files = ['field' => [path, upload name, mime]]. */
    public function postFiles(string $path, array $fields, array $files): array
    {
        foreach ($files as $name => [$file, $uploadName, $mime]) {
            $fields[$name] = new \CURLFile($file, $mime, $uploadName);
        }
        return $this->request('POST', $path, $fields);
    }
}
