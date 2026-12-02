<?php

declare(strict_types=1);

namespace SecDesk\Auth;

use SecDesk\Http\Request;

final class Csrf
{
    public function __construct(private readonly string $sessionKey = '_csrf')
    {
    }

    public function token(): string
    {
        if (empty($_SESSION[$this->sessionKey]) || !is_string($_SESSION[$this->sessionKey])) {
            $_SESSION[$this->sessionKey] = bin2hex(random_bytes(32));
        }
        return $_SESSION[$this->sessionKey];
    }

    public function validate(Request $request): bool
    {
        // CSRF tokens are accepted only from the request body (never query string).
        $provided = $request->bodyRaw($this->sessionKey);
        $expected = $_SESSION[$this->sessionKey] ?? null;
        return is_string($expected)
            && $provided !== ''
            && hash_equals($expected, $provided);
    }
}
