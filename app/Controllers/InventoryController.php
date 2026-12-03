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
use SecDesk\Services\Translator;
use SecDesk\Services\View;

final class InventoryController
{
    public function __construct(
        private readonly VulnerabilityReadRepository $read,
        private readonly View $view,
        private readonly Gate $gate,
        private readonly AuthManager $auth,
        private readonly Translator $translator,
    ) {
    }

    public function networks(Request $request): Response
    {
        $this->requireRead();
        return $this->page('networks/index', $request, [
            'networks' => $this->read->networks(),
            'title' => $this->translator->get('networks.title'),
        ]);
    }

    public function network(Request $request, int $id): Response
    {
        $this->requireRead();
        $network = $this->read->network($id);
        if ($network === null) {
            return Response::html('Not found', 404);
        }
        return $this->page('networks/show', $request, [
            'network' => $network,
            'title' => (string) $network['label'],
        ]);
    }

    public function hosts(Request $request): Response
    {
        $this->requireRead();
        return $this->page('hosts/index', $request, [
            'pageData' => $this->read->hosts($request->query()),
            'hostQuery' => $request->string('host'),
            'title' => $this->translator->get('hosts.title'),
        ]);
    }

    public function host(Request $request, int $id): Response
    {
        $this->requireRead();
        $host = $this->read->host($id);
        if ($host === null) {
            return Response::html('Not found', 404);
        }
        return $this->page('hosts/show', $request, [
            'host' => $host,
            'title' => (string) ($host['hostname'] ?: $host['display_name']),
        ]);
    }

    public function findings(Request $request): Response
    {
        $this->requireRead();
        $page = $this->read->findings($request->query());
        return $this->page('vulnerabilities/index', $request, [
            'pageData' => $page,
            'filter' => $page['filter'],
            'networkOptions' => $this->read->networkOptions(),
            'title' => $this->translator->get('findings.title'),
        ]);
    }

    public function finding(Request $request, int $id): Response
    {
        $this->requireRead();
        $finding = $this->read->finding($id);
        if ($finding === null) {
            return Response::html('Not found', 404);
        }
        return $this->page('vulnerabilities/show', $request, [
            'finding' => $finding,
            'title' => (string) $finding['plugin_name'],
        ]);
    }

    public function scans(Request $request): Response
    {
        $this->requireRead();
        return $this->page('scans/index', $request, [
            'scans' => $this->read->scans(),
            'batches' => $this->read->batches(),
            'highlight' => (int) $request->string('batch'),
            'title' => $this->translator->get('scans.title'),
        ]);
    }

    public function scan(Request $request, int $id): Response
    {
        $this->requireRead();
        $scan = $this->read->scan($id);
        if ($scan === null) {
            return Response::html('Not found', 404);
        }
        return $this->page('scans/show', $request, [
            'scan' => $scan,
            'title' => (string) $scan['name'],
        ]);
    }

    private function requireRead(): void
    {
        $user = $this->auth->user();
        if ($user === null) {
            throw new AuthorizationException('Unauthenticated');
        }
        $this->gate->denyUnless($user, Permission::FINDINGS_READ);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function page(string $template, Request $request, array $data): Response
    {
        unset($request);
        $html = $this->view->render($template, array_merge($data, [
            'authUser' => $this->auth->user(),
            'theme' => \SecDesk\Support\Theme::normalize($_SESSION['theme'] ?? null),
            'locale' => $_SESSION['locale'] ?? 'cs',
            'csrf' => $_SESSION['_csrf'] ?? '',
        ]));
        return Response::html($html);
    }
}
