<?php

declare(strict_types=1);

namespace SecDesk\Auth;

use SecDesk\Http\Request;
use SecDesk\Repositories\SessionRepository;
use SecDesk\Support\Clock;

final class SessionManager
{
    /**
     * @param array<string, mixed> $securityConfig
     */
    public function __construct(
        private readonly SessionRepository $sessions,
        private readonly array $securityConfig,
    ) {
    }

    /**
     * @param array<string, mixed> $securityConfig
     */
    public static function configureCookieParams(array $securityConfig, bool $https): void
    {
        $name = (string) ($securityConfig['session_name'] ?? 'secdesk_session');
        session_name($name);
        $sameSite = (string) ($securityConfig['cookie_samesite'] ?? 'Lax');
        if (!in_array($sameSite, ['Lax', 'Strict', 'None'], true)) {
            $sameSite = 'Lax';
        }

        // Strict session mode: reject uninitialized session IDs.
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');

        $preferSecure = (bool) ($securityConfig['cookie_secure'] ?? true);
        // Never silently downgrade: if Secure is preferred, require HTTPS detection.
        if ($preferSecure && !$https) {
            throw new \RuntimeException(
                'Refusing to start a session without Secure cookies while cookie_secure is enabled.'
            );
        }

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $preferSecure,
            'httponly' => (bool) ($securityConfig['cookie_httponly'] ?? true),
            'samesite' => $sameSite,
        ]);
    }

    public function start(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
    }

    /**
     * @param array<string, mixed> $user
     */
    public function establish(array $user, Request $request): void
    {
        session_regenerate_id(true);
        $sessionId = session_id();
        if (!is_string($sessionId) || $sessionId === '') {
            throw new \RuntimeException('Unable to establish session id.');
        }
        $absolute = (int) ($this->securityConfig['absolute_timeout_seconds'] ?? 28800);
        $now = Clock::nowUtc();
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['login_at'] = $now->format('Y-m-d H:i:s');
        $_SESSION['last_seen_at'] = $now->format('Y-m-d H:i:s');
        $_SESSION['absolute_expires_at'] = $now->modify('+' . $absolute . ' seconds')->format('Y-m-d H:i:s');
        $_SESSION['auth_provider'] = 'local';
        $_SESSION['bound_ip'] = $request->ip();
        $_SESSION['bound_ua'] = $request->userAgent();

        $this->sessions->create(
            (int) $user['id'],
            $sessionId,
            $request->ip(),
            $request->userAgent(),
            (string) $_SESSION['absolute_expires_at']
        );
    }

    public function destroyCurrent(): void
    {
        $sessionId = session_id();
        if (is_string($sessionId) && $sessionId !== '') {
            $this->sessions->revoke($sessionId);
        }
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            $cookieName = session_name();
            if ($cookieName === false) {
                session_destroy();
                return;
            }
            setcookie($cookieName, '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => (bool) $params['secure'],
                'httponly' => (bool) $params['httponly'],
                'samesite' => $params['samesite'],
            ]);
        }
        session_destroy();
    }

    public function revokeAllForUser(int $userId): void
    {
        $this->sessions->revokeAllForUser($userId);
    }

    /**
     * @return array{valid:bool,user_id:?int,reason:?string}
     */
    public function validate(Request $request): array
    {
        $userId = $_SESSION['user_id'] ?? null;
        if (!is_int($userId) && !(is_string($userId) && ctype_digit($userId))) {
            return ['valid' => false, 'user_id' => null, 'reason' => 'anonymous'];
        }
        $userId = (int) $userId;
        $sessionId = session_id();
        if (!is_string($sessionId) || $sessionId === '') {
            return ['valid' => false, 'user_id' => $userId, 'reason' => 'missing'];
        }
        $row = $this->sessions->findActive($sessionId);
        if ($row === null) {
            return ['valid' => false, 'user_id' => $userId, 'reason' => 'revoked'];
        }

        // Stored session row must belong to the PHP session identity.
        if ((int) ($row['user_id'] ?? 0) !== $userId) {
            $this->sessions->revoke($sessionId);
            return ['valid' => false, 'user_id' => $userId, 'reason' => 'user_mismatch'];
        }

        $bindIp = (bool) ($this->securityConfig['session_bind_ip'] ?? true);
        $bindUa = (bool) ($this->securityConfig['session_bind_user_agent'] ?? true);
        if ($bindIp && isset($_SESSION['bound_ip']) && (string) $_SESSION['bound_ip'] !== $request->ip()) {
            $this->sessions->revoke($sessionId);
            return ['valid' => false, 'user_id' => $userId, 'reason' => 'ip_mismatch'];
        }
        if ($bindUa && isset($_SESSION['bound_ua']) && (string) $_SESSION['bound_ua'] !== $request->userAgent()) {
            $this->sessions->revoke($sessionId);
            return ['valid' => false, 'user_id' => $userId, 'reason' => 'ua_mismatch'];
        }

        $now = Clock::nowUtc();
        $absolute = (string) ($_SESSION['absolute_expires_at'] ?? $row['absolute_expires_at']);
        if ($now->format('Y-m-d H:i:s') > $absolute) {
            $this->sessions->revoke($sessionId);
            return ['valid' => false, 'user_id' => $userId, 'reason' => 'absolute_timeout'];
        }

        $idle = (int) ($this->securityConfig['idle_timeout_seconds'] ?? 1800);
        $lastSeen = (string) ($_SESSION['last_seen_at'] ?? $row['last_seen_at']);
        $lastSeenAt = new \DateTimeImmutable($lastSeen, new \DateTimeZone('UTC'));
        if ($now->getTimestamp() - $lastSeenAt->getTimestamp() > $idle) {
            $this->sessions->revoke($sessionId);
            return ['valid' => false, 'user_id' => $userId, 'reason' => 'idle_timeout'];
        }

        $_SESSION['last_seen_at'] = $now->format('Y-m-d H:i:s');
        $this->sessions->touch($sessionId);
        return ['valid' => true, 'user_id' => $userId, 'reason' => null];
    }
}
