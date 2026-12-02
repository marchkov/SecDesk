<?php

declare(strict_types=1);

namespace SecDesk\Controllers\Admin;

use SecDesk\Auth\AuthManager;
use SecDesk\Authorization\AuthorizationException;
use SecDesk\Authorization\Gate;
use SecDesk\Authorization\Permission;
use SecDesk\Http\Request;
use SecDesk\Http\Response;
use SecDesk\Repositories\AuditRepository;
use SecDesk\Services\Translator;
use SecDesk\Services\View;

final class AuditController
{
    public function __construct(
        private readonly AuditRepository $audit,
        private readonly Gate $gate,
        private readonly AuthManager $auth,
        private readonly View $view,
        private readonly Translator $translator,
    ) {
    }

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            throw new AuthorizationException('Unauthenticated');
        }
        $this->gate->denyUnless($user, Permission::ADMIN_AUDIT_READ);

        return Response::html($this->view->render('admin/audit', [
            'entries' => $this->audit->latest(200),
            'authUser' => $user,
            'theme' => \SecDesk\Support\Theme::normalize($_SESSION['theme'] ?? null),
            'locale' => $this->translator->locale(),
            'csrf' => $_SESSION['_csrf'] ?? '',
            'title' => $this->translator->get('audit.title'),
        ]));
    }
}
