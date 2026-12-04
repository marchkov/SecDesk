<?php

declare(strict_types=1);

namespace SecDesk\Http;

final class Request
{
    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, mixed> $server
     * @param array<string, mixed> $cookies
     * @param array<string, mixed> $files
     */
    public function __construct(
        private readonly string $method,
        private readonly string $path,
        private readonly array $query,
        private readonly array $body,
        private readonly array $server,
        private readonly array $cookies,
        private readonly ?string $resolvedClientIp = null,
        private readonly array $files = [],
    ) {
    }

    /**
     * Return a copy with a resolved client IP (from ClientIpResolver).
     */
    public function withClientIp(string $clientIp): self
    {
        return new self(
            $this->method,
            $this->path,
            $this->query,
            $this->body,
            $this->server,
            $this->cookies,
            $clientIp,
            $this->files
        );
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';
        $path = rawurldecode($path);

        $body = $_POST;
        $contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
        if ($method !== 'GET' && str_contains($contentType, 'application/json')) {
            $raw = file_get_contents('php://input');
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $body = $decoded;
                }
            }
        }

        return new self($method, $path, $_GET, $body, $_SERVER, $_COOKIE, null, $_FILES);
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    /**
     * Non-sensitive input: body first, then query. Values are trimmed.
     */
    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $this->query[$key] ?? $default;
    }

    /**
     * Trimmed string from body or query (never for passwords/tokens).
     */
    public function string(string $key, string $default = ''): string
    {
        $value = $this->input($key, $default);
        return is_scalar($value) ? trim((string) $value) : $default;
    }

    /**
     * Trimmed string accepted only from the request body.
     */
    public function bodyString(string $key, string $default = ''): string
    {
        $value = $this->body[$key] ?? $default;
        return is_scalar($value) ? trim((string) $value) : $default;
    }

    /**
     * Exact body value without trimming (passwords, setup tokens, CSRF).
     */
    public function bodyRaw(string $key, string $default = ''): string
    {
        $value = $this->body[$key] ?? null;
        if ($value === null) {
            return $default;
        }
        return is_scalar($value) ? (string) $value : $default;
    }

    /**
     * Password / secret from body only; preserves exact bytes (no trim).
     */
    public function password(string $key, string $default = ''): string
    {
        return $this->bodyRaw($key, $default);
    }

    public function ip(): string
    {
        if (is_string($this->resolvedClientIp) && $this->resolvedClientIp !== '') {
            return $this->resolvedClientIp;
        }
        $ip = $this->server['REMOTE_ADDR'] ?? '0.0.0.0';
        return is_string($ip) && $ip !== '' ? $ip : '0.0.0.0';
    }

    /**
     * @return array<string, mixed>
     */
    public function server(): array
    {
        return $this->server;
    }

    public function userAgent(): string
    {
        $ua = $this->server['HTTP_USER_AGENT'] ?? '';
        return is_string($ua) ? substr($ua, 0, 512) : '';
    }

    public function cookie(string $name): ?string
    {
        $value = $this->cookies[$name] ?? null;
        return is_string($value) ? $value : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function body(): array
    {
        return $this->body;
    }

    /**
     * @return array<string, mixed>
     */
    public function query(): array
    {
        return $this->query;
    }

    /**
     * @return array<string, mixed>
     */
    public function files(): array
    {
        return $this->files;
    }

    /**
     * Safe internal redirect path from body only (relative, same-origin path).
     */
    public function safeRedirectPath(string $key = 'redirect', string $fallback = '/'): string
    {
        $redirect = $this->bodyString($key);
        if (
            $redirect !== ''
            && str_starts_with($redirect, '/')
            && !str_starts_with($redirect, '//')
            && !str_contains($redirect, '\\')
            && !str_contains($redirect, "\0")
        ) {
            return $redirect;
        }
        return $fallback;
    }
}
