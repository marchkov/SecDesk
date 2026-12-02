<?php

declare(strict_types=1);

namespace SecDesk\Controllers\Admin;

use SecDesk\Auth\AuthManager;
use SecDesk\Auth\Csrf;
use SecDesk\Auth\PasswordHasher;
use SecDesk\Auth\SessionManager;
use SecDesk\Authorization\Gate;
use SecDesk\Authorization\Permission;
use SecDesk\Authorization\Role;
use SecDesk\Http\Request;
use SecDesk\Http\Response;
use SecDesk\Repositories\AuditRepository;
use SecDesk\Repositories\UserRepository;
use SecDesk\Services\Translator;
use SecDesk\Services\View;
use Throwable;

final class UsersController
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly SessionManager $sessions,
        private readonly PasswordHasher $hasher,
        private readonly AuditRepository $audit,
        private readonly Gate $gate,
        private readonly AuthManager $auth,
        private readonly Csrf $csrf,
        private readonly View $view,
        private readonly Translator $translator,
    ) {
    }

    public function index(Request $request): Response
    {
        $this->authorize();
        $flash = $_SESSION['flash'] ?? null;
        $error = $_SESSION['flash_error'] ?? null;
        unset($_SESSION['flash'], $_SESSION['flash_error']);
        return Response::html($this->view->render('admin/users', [
            'users' => $this->users->allOrdered(),
            'roles' => Role::all(),
            'flash' => $flash,
            'error' => $error,
            'authUser' => $this->auth->user(),
            'theme' => \SecDesk\Support\Theme::normalize($_SESSION['theme'] ?? null),
            'locale' => $this->translator->locale(),
            'csrf' => $this->csrf->token(),
            'title' => $this->translator->get('users.title'),
        ]));
    }

    public function create(Request $request): Response
    {
        $this->authorize();
        $this->requireCsrf($request);
        try {
            $password = $request->string('password');
            if (strlen($password) < 12) {
                throw new \InvalidArgumentException('Password must be at least 12 characters.');
            }
            $role = $request->string('role', Role::VIEWER);
            if (!Role::isValid($role)) {
                throw new \InvalidArgumentException('Invalid role.');
            }
            $user = $this->users->create(
                $request->string('username'),
                $request->string('display_name'),
                $this->hasher->hash($password),
                $role,
                $request->string('is_active', '1') === '1'
            );
            $this->audit->write(
                $this->auth->userId(),
                'admin.user_created',
                'user',
                (string) $user['id'],
                $request->ip(),
                ['role' => $role]
            );
            $_SESSION['flash'] = $this->translator->get('users.created');
        } catch (Throwable $exception) {
            $_SESSION['flash_error'] = $exception->getMessage();
        }
        return Response::redirect('/admin/users');
    }

    public function update(Request $request, int $id): Response
    {
        $this->authorize();
        $this->requireCsrf($request);
        try {
            $target = $this->users->findById($id);
            if ($target === null) {
                throw new \RuntimeException('User not found.');
            }
            $role = $request->string('role');
            $active = $request->string('is_active', '0') === '1';
            if (!Role::isValid($role)) {
                throw new \InvalidArgumentException('Invalid role.');
            }
            $this->guardLastAdmin($target, $role, $active);
            $this->users->updateProfile($id, $request->string('display_name'), $role, $active);
            if (
                ((string) $target['role'] !== $role)
                || ((bool) $target['is_active'] !== $active)
            ) {
                $this->sessions->revokeAllForUser($id);
            }
            $this->audit->write(
                $this->auth->userId(),
                'admin.user_updated',
                'user',
                (string) $id,
                $request->ip(),
                ['role' => $role, 'active' => $active]
            );
            $_SESSION['flash'] = $this->translator->get('users.updated');
        } catch (Throwable $exception) {
            $_SESSION['flash_error'] = $exception->getMessage();
        }
        return Response::redirect('/admin/users');
    }

    public function resetPassword(Request $request, int $id): Response
    {
        $this->authorize();
        $this->requireCsrf($request);
        try {
            $password = $request->string('password');
            if (strlen($password) < 12) {
                throw new \InvalidArgumentException('Password must be at least 12 characters.');
            }
            $this->users->updatePassword($id, $this->hasher->hash($password));
            $this->sessions->revokeAllForUser($id);
            $this->audit->write(
                $this->auth->userId(),
                'admin.user_password_reset',
                'user',
                (string) $id,
                $request->ip()
            );
            $_SESSION['flash'] = $this->translator->get('users.updated');
        } catch (Throwable $exception) {
            $_SESSION['flash_error'] = $exception->getMessage();
        }
        return Response::redirect('/admin/users');
    }

    public function revokeSessions(Request $request, int $id): Response
    {
        $this->authorize();
        $this->requireCsrf($request);
        $this->sessions->revokeAllForUser($id);
        $this->audit->write(
            $this->auth->userId(),
            'admin.user_sessions_revoked',
            'user',
            (string) $id,
            $request->ip()
        );
        $_SESSION['flash'] = $this->translator->get('users.updated');
        return Response::redirect('/admin/users');
    }

    /**
     * @param array<string, mixed> $target
     */
    private function guardLastAdmin(array $target, string $newRole, bool $active): void
    {
        if ((string) $target['role'] !== Role::ADMIN || !(bool) $target['is_active']) {
            return;
        }
        $demoting = $newRole !== Role::ADMIN || !$active;
        if (!$demoting) {
            return;
        }
        if ($this->users->countActiveAdmins() <= 1) {
            throw new \RuntimeException($this->translator->get('users.last_admin'));
        }
    }

    private function authorize(): void
    {
        $user = $this->auth->user();
        if ($user === null) {
            throw new \SecDesk\Authorization\AuthorizationException('Unauthenticated');
        }
        $this->gate->denyUnless($user, Permission::ADMIN_USERS_MANAGE);
    }

    private function requireCsrf(Request $request): void
    {
        if (!$this->csrf->validate($request)) {
            throw new \SecDesk\Authorization\AuthorizationException('CSRF');
        }
    }
}
