<?php

declare(strict_types=1);

namespace SecDesk\Controllers;

use SecDesk\Auth\AuthManager;
use SecDesk\Auth\Csrf;
use SecDesk\Authorization\AuthorizationException;
use SecDesk\Authorization\Gate;
use SecDesk\Authorization\Permission;
use SecDesk\Http\Request;
use SecDesk\Http\Response;
use SecDesk\Repositories\AuditRepository;
use SecDesk\Services\Import\ImportException;
use SecDesk\Services\Import\ImportLimits;
use SecDesk\Services\Import\NessusImportService;
use SecDesk\Services\Translator;
use SecDesk\Services\View;

final class ImportController
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly string $projectRoot,
        private readonly \PDO $pdo,
        private readonly array $config,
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
        $this->requireImport();
        return $this->page('import/index', $request, ['error' => null]);
    }

    public function stage(Request $request): Response
    {
        $user = $this->requireImport();
        $this->requireCsrf($request);
        if ($this->postTooLarge($request)) {
            return $this->page('import/index', $request, [
                'error' => $this->translator->get('import.err.limit_file'),
            ], 422);
        }
        try {
            $token = $this->service()->stage((int) $user['id'], $this->uploads($request), $request->ip());
        } catch (ImportException $e) {
            return $this->page('import/index', $request, ['error' => $this->error($e)], 422);
        }
        return Response::redirect('/import/' . $token);
    }

    public function preview(Request $request, string $token): Response
    {
        $user = $this->requireImport();
        try {
            $loaded = $this->service()->previewFor((int) $user['id'], $token);
        } catch (ImportException $e) {
            return $this->page('import/index', $request, ['error' => $this->error($e)], 404);
        }
        return $this->page('import/preview', $request, [
            'token' => $token,
            'files' => $loaded['files'],
            'error' => null,
        ]);
    }

    public function accept(Request $request, string $token): Response
    {
        $user = $this->requireImport();
        $this->requireCsrf($request);
        try {
            $result = $this->service()->accept((int) $user['id'], $token, $request->body(), $request->ip());
        } catch (ImportException $e) {
            return $this->page('import/index', $request, ['error' => $this->error($e)], 422);
        }
        return Response::redirect('/scans?batch=' . $result['batch_id']);
    }

    /**
     * @return array<string, mixed>
     */
    private function requireImport(): array
    {
        $user = $this->auth->user();
        if ($user === null) {
            throw new AuthorizationException('Unauthenticated');
        }
        $this->gate->denyUnless($user, Permission::SCANS_IMPORT);
        return $user;
    }

    private function requireCsrf(Request $request): void
    {
        if (!$this->csrf->validate($request)) {
            throw new AuthorizationException('CSRF');
        }
    }

    private function service(): NessusImportService
    {
        return new NessusImportService(
            $this->projectRoot,
            $this->pdo,
            ImportLimits::fromConfig($this->config),
            audit: $this->audit,
        );
    }

    private function error(ImportException $e): string
    {
        $key = 'import.err.' . $e->errorCode;
        $text = $this->translator->get($key);
        return $text === $key ? $e->getMessage() : $text;
    }

    private function postTooLarge(Request $request): bool
    {
        $length = (int) ($request->server()['CONTENT_LENGTH'] ?? 0);
        return $request->isPost() && $request->body() === [] && $request->files() === [] && $length > 0;
    }

    /**
     * @return list<array{tmp_name:string,name:string,error:int,size:int}>
     */
    private function uploads(Request $request): array
    {
        $files = $request->files()['csvs'] ?? null;
        if (!is_array($files) || !isset($files['name']) || !is_array($files['name'])) {
            return [];
        }
        $uploads = [];
        foreach ($files['name'] as $index => $name) {
            $uploads[] = [
                'name' => is_string($name) ? $name : '',
                'tmp_name' => is_string($files['tmp_name'][$index] ?? null) ? $files['tmp_name'][$index] : '',
                'error' => (int) ($files['error'][$index] ?? UPLOAD_ERR_NO_FILE),
                'size' => (int) ($files['size'][$index] ?? 0),
            ];
        }
        return $uploads;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function page(string $template, Request $request, array $data, int $status = 200): Response
    {
        unset($request);
        $user = $this->auth->user();
        $html = $this->view->render($template, array_merge($data, [
            'authUser' => $user,
            'theme' => \SecDesk\Support\Theme::normalize($_SESSION['theme'] ?? null),
            'locale' => $_SESSION['locale'] ?? 'cs',
            'csrf' => $this->csrf->token(),
            'title' => $this->translator->get('import.title'),
        ]));
        return Response::html($html, $status);
    }
}
