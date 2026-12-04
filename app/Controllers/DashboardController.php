<?php

declare(strict_types=1);

namespace SecDesk\Controllers;

use SecDesk\Auth\AuthManager;
use SecDesk\Authorization\AuthorizationException;
use SecDesk\Authorization\Gate;
use SecDesk\Authorization\Permission;
use SecDesk\Http\Request;
use SecDesk\Http\Response;
use SecDesk\Repositories\VulnerabilityReadRepository;
use SecDesk\Services\View;

final class DashboardController
{
    public function __construct(
        private readonly View $view,
        private readonly Gate $gate,
        private readonly AuthManager $auth,
        private readonly ?VulnerabilityReadRepository $read = null,
    ) {
    }

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect('/login');
        }
        $this->gate->denyUnless($user, Permission::DASHBOARD_VIEW);
        $dashboard = $this->read?->dashboard($request->query()) ?? [
            'filter' => ['from' => '', 'to' => '', 'network' => 0, 'host' => '', 'severity' => '', 'include_info' => false, 'page' => 1],
            'severities' => [],
            'assets' => 0,
            'findings' => 0,
            'observations' => 0,
            'networks' => [],
            'has_scans' => false,
        ];

        return Response::html($this->view->render('dashboard/index', [
            'authUser' => $user,
            'theme' => \SecDesk\Support\Theme::normalize($_SESSION['theme'] ?? null),
            'locale' => $_SESSION['locale'] ?? 'cs',
            'csrf' => $_SESSION['_csrf'] ?? '',
            'title' => 'Dashboard',
            'dashboard' => $dashboard,
            'filter' => $dashboard['filter'],
            'networkOptions' => $this->read?->networkOptions() ?? [],
        ]));
    }
}
