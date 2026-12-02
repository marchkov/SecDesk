<?php

declare(strict_types=1);

namespace SecDesk\Auth;

use SecDesk\Http\Request;
use SecDesk\Repositories\AuditRepository;
use SecDesk\Repositories\LoginAttemptRepository;
use SecDesk\Repositories\UserRepository;

final class AuthManager
{
    /** @var array<string, mixed>|null */
    private ?array $user = null;

    /**
     * @param array<string, mixed> $securityConfig
     */
    public function __construct(
        private readonly AuthProviderInterface $provider,
        private readonly SessionManager $sessions,
        private readonly UserRepository $users,
        private readonly LoginAttemptRepository $attempts,
        private readonly AuditRepository $audit,
        private readonly array $securityConfig,
    ) {
    }

    public function attempt(string $username, string $password, Request $request): bool
    {
        $normalized = UserRepository::normalizeUsername($username);
        $window = (int) ($this->securityConfig['login_rate_window_seconds'] ?? 900);
        $max = (int) ($this->securityConfig['login_rate_max_attempts'] ?? 5);
        $failures = $this->attempts->countRecentFailures($request->ip(), $normalized, $window);
        if ($failures >= $max) {
            $this->audit->write(null, 'auth.login_rate_limited', 'user', $normalized, $request->ip());
            return false;
        }

        $user = $this->provider->authenticate($username, $password);
        if ($user === null) {
            $this->attempts->record($normalized, $request->ip(), false);
            $this->audit->write(null, 'auth.login_failed', 'user', $normalized, $request->ip());
            return false;
        }

        $this->attempts->record($normalized, $request->ip(), true);
        $this->sessions->establish($user, $request);
        $this->user = $user;
        $this->audit->write((int) $user['id'], 'auth.login_succeeded', 'user', (string) $user['id'], $request->ip(), [
            'provider' => $this->provider->getName(),
        ]);
        return true;
    }

    public function logout(Request $request): void
    {
        $userId = $this->userId();
        $this->sessions->destroyCurrent();
        $this->user = null;
        if ($userId !== null) {
            $this->audit->write($userId, 'auth.logout', 'user', (string) $userId, $request->ip());
        }
    }

    public function refreshFromSession(Request $request): void
    {
        $state = $this->sessions->validate($request);
        if (!$state['valid'] || $state['user_id'] === null) {
            if ($state['reason'] !== null && $state['reason'] !== 'anonymous') {
                $this->auditSessionInvalidation($state['user_id'], $state['reason'], $request);
                $this->sessions->destroyCurrent();
            }
            $this->user = null;
            return;
        }
        $user = $this->users->findById($state['user_id']);
        if ($user === null || !UserRepository::isActiveFlag($user['is_active'] ?? 0)) {
            $this->auditSessionInvalidation(
                $state['user_id'],
                $user === null ? 'user_missing' : 'user_inactive',
                $request
            );
            $this->sessions->destroyCurrent();
            $this->user = null;
            return;
        }
        $this->user = $user;
    }

    private function auditSessionInvalidation(?int $userId, string $reason, Request $request): void
    {
        // Never log raw session IDs or tokens — reason codes only.
        $this->audit->write(
            $userId,
            'auth.session_invalidated',
            'session',
            null,
            $request->ip(),
            [
                'reason' => $reason,
                'session_bind_ip' => (bool) ($this->securityConfig['session_bind_ip'] ?? true),
                'session_bind_user_agent' => (bool) ($this->securityConfig['session_bind_user_agent'] ?? true),
            ]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function user(): ?array
    {
        return $this->user;
    }

    public function check(): bool
    {
        return $this->user !== null;
    }

    public function userId(): ?int
    {
        return $this->user !== null ? (int) $this->user['id'] : null;
    }
}
