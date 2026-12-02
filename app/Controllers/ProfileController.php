<?php

declare(strict_types=1);

namespace SecDesk\Controllers;

use SecDesk\Auth\AuthManager;
use SecDesk\Auth\Csrf;
use SecDesk\Auth\PasswordHasher;
use SecDesk\Auth\SessionManager;
use SecDesk\Authorization\AuthorizationException;
use SecDesk\Http\Request;
use SecDesk\Http\Response;
use SecDesk\Repositories\AuditRepository;
use SecDesk\Repositories\UserRepository;
use SecDesk\Services\Translator;
use SecDesk\Services\View;

final class ProfileController
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly SessionManager $sessions,
        private readonly PasswordHasher $hasher,
        private readonly AuditRepository $audit,
        private readonly AuthManager $auth,
        private readonly Csrf $csrf,
        private readonly View $view,
        private readonly Translator $translator,
    ) {
    }

    public function index(Request $request): Response
    {
        $user = $this->requireUser();
        $flash = $_SESSION['flash'] ?? null;
        $error = $_SESSION['flash_error'] ?? null;
        unset($_SESSION['flash'], $_SESSION['flash_error']);
        return Response::html($this->view->render('profile/index', [
            'user' => $user,
            'flash' => $flash,
            'error' => $error,
            'authUser' => $user,
            'theme' => \SecDesk\Support\Theme::normalize($_SESSION['theme'] ?? null),
            'locale' => $this->translator->locale(),
            'csrf' => $this->csrf->token(),
            'title' => $this->translator->get('profile.title'),
        ]));
    }

    public function changePassword(Request $request): Response
    {
        $user = $this->requireUser();
        if (!$this->csrf->validate($request)) {
            throw new AuthorizationException('CSRF');
        }
        $current = $request->password('current_password');
        $new = $request->password('new_password');
        $confirm = $request->password('confirm_password');
        if (!$this->hasher->verify($current, (string) $user['password_hash'])) {
            $_SESSION['flash_error'] = $this->translator->get('auth.failed');
            return Response::redirect('/profile');
        }
        if (strlen($new) < 12 || $new !== $confirm) {
            $_SESSION['flash_error'] = 'Password must be at least 12 characters and match confirmation.';
            return Response::redirect('/profile');
        }
        $this->users->updatePassword((int) $user['id'], $this->hasher->hash($new));
        $this->sessions->revokeAllForUser((int) $user['id']);
        $this->audit->write(
            (int) $user['id'],
            'profile.password_changed',
            'user',
            (string) $user['id'],
            $request->ip()
        );
        $_SESSION['flash'] = $this->translator->get('profile.password_changed');
        // Re-login required after password change/session revoke.
        $this->auth->logout($request);
        return Response::redirect('/login');
    }

    /**
     * @return array<string, mixed>
     */
    private function requireUser(): array
    {
        $user = $this->auth->user();
        if ($user === null) {
            throw new AuthorizationException('Unauthenticated');
        }
        return $user;
    }
}
