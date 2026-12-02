<?php

declare(strict_types=1);

namespace SecDesk\Controllers\Admin;

use PDO;
use SecDesk\Auth\AuthManager;
use SecDesk\Authorization\AuthorizationException;
use SecDesk\Authorization\Gate;
use SecDesk\Authorization\Permission;
use SecDesk\Database\MigrationManager;
use SecDesk\Http\Request;
use SecDesk\Http\Response;
use SecDesk\Services\Translator;
use SecDesk\Services\View;

final class DatabaseController
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly array $config,
        private readonly MigrationManager $migrations,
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
        $this->gate->denyUnless($user, Permission::ADMIN_DATABASE_READ);

        $driver = (string) ($this->config['database']['driver'] ?? 'unknown');
        $appVersion = (string) ($this->config['app']['version'] ?? 'unknown');
        return Response::html($this->view->render('admin/database', [
            'driver' => $driver,
            'appVersion' => $appVersion,
            'version' => $this->migrations->currentVersion($this->pdo),
            'applied' => $this->migrations->listApplied($this->pdo),
            'authUser' => $user,
            'theme' => \SecDesk\Support\Theme::normalize($_SESSION['theme'] ?? null),
            'locale' => $this->translator->locale(),
            'csrf' => $_SESSION['_csrf'] ?? '',
            'title' => $this->translator->get('database.title'),
        ]));
    }
}
