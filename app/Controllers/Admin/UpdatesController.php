<?php

declare(strict_types=1);

namespace SecDesk\Controllers\Admin;

use SecDesk\Auth\AuthManager;
use SecDesk\Auth\Csrf;
use SecDesk\Authorization\AuthorizationException;
use SecDesk\Authorization\Gate;
use SecDesk\Authorization\Permission;
use SecDesk\Database\MigrationManager;
use SecDesk\Http\Request;
use SecDesk\Http\Response;
use SecDesk\Repositories\AuditRepository;
use SecDesk\Repositories\UpdateRepository;
use SecDesk\Services\Translator;
use SecDesk\Services\View;
use SecDesk\Update\ReleaseChannel;
use SecDesk\Update\ReleaseInfo;
use SecDesk\Update\RecoveryJournal;
use SecDesk\Update\UpdateServiceFactory;
use SecDesk\Update\VersionComparator;
use SecDesk\Update\WebStatusStore;

final class UpdatesController
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly array $config,
        private readonly string $projectRoot,
        private readonly UpdateRepository $updates,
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
        // Additive schema for update history (safe; never marks failed migrations applied).
        $driver = (string) ($this->config['database']['driver'] ?? 'sqlite');
        MigrationManager::fromProjectRoot($this->projectRoot)->applyPending(
            (new \SecDesk\Database\ConnectionFactory())->createFromConfig($this->config),
            $driver
        );
        $factory = new UpdateServiceFactory($this->projectRoot, $this->config, null);
        $factory->requireTokenAbsentFromConfig();
        $factory->paths();
        // Admin reads the web status mirror; privileged journal is CLI-only.
        $state = (new WebStatusStore($factory->paths()->webStatusPath()))->read();
        $flash = $_SESSION['flash_updates'] ?? null;
        unset($_SESSION['flash_updates']);
        return Response::html($this->view->render('admin/updates', [
            'installedVersion' => (string) ($this->config['app']['version'] ?? ''),
            'channel' => ReleaseChannel::normalize((string) ($this->config['update']['channel'] ?? 'stable')),
            'onlineEnabled' => (bool) ($this->config['update']['online_enabled'] ?? false),
            'lastCheck' => $this->updates->lastCheck(),
            'history' => $this->updates->latest(25),
            'state' => $state,
            'maintenance' => $factory->maintenance()->status(),
            'publicKeyReady' => is_readable($factory->paths()->publicKeyPath($this->config)),
            'flash' => $flash,
            'authUser' => $this->auth->user(),
            'theme' => \SecDesk\Support\Theme::normalize($_SESSION['theme'] ?? null),
            'locale' => $this->translator->locale(),
            'csrf' => $this->csrf->token(),
            'title' => $this->translator->get('updates.title'),
        ]));
    }

    public function check(Request $request): Response
    {
        $this->authorize();
        $this->requireCsrf($request);
        $factory = new UpdateServiceFactory($this->projectRoot, $this->config, null);
        $factory->requireTokenAbsentFromConfig();
        $channel = ReleaseChannel::normalize((string) ($this->config['update']['channel'] ?? 'stable'));
        $source = $request->bodyString('source', 'online');
        $releases = [];
        if ($source === 'offline') {
            $releases = $factory->offlineProvider()->listReleases($channel);
            $sourceName = 'offline';
        } else {
            $online = $factory->onlineProvider();
            if ($online === null) {
                throw new AuthorizationException('Online updates are not configured.');
            }
            $releases = $online->listReleases($channel);
            $sourceName = 'github';
        }
        $cmp = new VersionComparator();
        $newest = null;
        foreach ($releases as $release) {
            if ($newest === null || $cmp->isNewer($release->version, $newest->version)) {
                $newest = $release;
            }
        }
        $this->updates->saveLastCheck($newest?->version, $sourceName, $channel);
        $this->audit->write(
            $this->auth->userId(),
            'admin.updates_checked',
            'update',
            $newest?->version,
            $request->ip(),
            ['source' => $sourceName, 'channel' => $channel]
        );
        $_SESSION['flash_updates'] = $this->translator->get('updates.check_done');
        return Response::redirect('/admin/updates');
    }

    public function importOffline(Request $request): Response
    {
        $this->authorize();
        $this->requireCsrf($request);
        $files = $request->server();
        // Use $_FILES for uploads.
        $package = $_FILES['package'] ?? null;
        $manifest = $_FILES['manifest'] ?? null;
        $signature = $_FILES['signature'] ?? null;
        if (!is_array($package) || !is_array($manifest) || !is_array($signature)) {
            throw new AuthorizationException('Package, manifest and signature uploads are required.');
        }
        foreach ([$package, $manifest, $signature] as $file) {
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new AuthorizationException('Upload failed.');
            }
        }
        $version = $request->bodyString('version');
        $factory = new UpdateServiceFactory($this->projectRoot, $this->config, null);
        $factory->offlineProvider()->importUploadedFiles(
            (string) $package['tmp_name'],
            (string) $manifest['tmp_name'],
            (string) $signature['tmp_name'],
            $version
        );
        $this->audit->write(
            $this->auth->userId(),
            'admin.updates_imported',
            'update',
            $version,
            $request->ip(),
            ['source' => 'offline']
        );
        $_SESSION['flash_updates'] = $this->translator->get('updates.import_done');
        return Response::redirect('/admin/updates');
    }

    public function prepare(Request $request): Response
    {
        $this->authorize();
        $this->requireCsrf($request);
        $version = $request->bodyString('version');
        $source = $request->bodyString('source', 'online');
        $factory = new UpdateServiceFactory($this->projectRoot, $this->config, null);
        $factory->requireTokenAbsentFromConfig();
        $channel = ReleaseChannel::normalize((string) ($this->config['update']['channel'] ?? 'stable'));
        $provider = $source === 'offline'
            ? $factory->offlineProvider()
            : $factory->onlineProvider();
        if ($provider === null) {
            throw new AuthorizationException('Release source is not available.');
        }
        $match = null;
        foreach ($provider->listReleases($channel) as $release) {
            if ($release->version === $version) {
                $match = $release;
                break;
            }
        }
        if (!$match instanceof ReleaseInfo) {
            throw new AuthorizationException('Requested version was not found.');
        }
        $fetchDir = $factory->paths()->stagingRoot() . '/web-fetch-' . bin2hex(random_bytes(4));
        $bundle = $provider->fetchBundle($match, $fetchDir);
        $plan = $factory->planner()->prepareFromBundle(
            $this->config,
            $bundle['package'],
            $bundle['manifest'],
            $bundle['signature'],
            $provider->getName(),
            false
        );
        // Web must not write the privileged journal — only the inbox + status mirror.
        (new WebStatusStore($factory->paths()->webStatusPath()))->write([
            'phase' => RecoveryJournal::PHASE_PREPARED,
            'plan' => $plan,
            'plan_id' => $plan['id'],
            'prepared_by' => $this->auth->userId(),
        ]);
        $this->audit->write(
            $this->auth->userId(),
            'admin.updates_prepared',
            'update',
            $version,
            $request->ip(),
            ['plan_id' => $plan['id'], 'source' => $provider->getName()]
        );
        $_SESSION['flash_updates'] = $this->translator->get('updates.prepare_done');
        return Response::redirect('/admin/updates');
    }

    private function authorize(): void
    {
        $user = $this->auth->user();
        if ($user === null) {
            throw new AuthorizationException('Unauthenticated');
        }
        $this->gate->denyUnless($user, Permission::ADMIN_UPDATES_MANAGE);
    }

    private function requireCsrf(Request $request): void
    {
        if (!$this->csrf->validate($request)) {
            throw new AuthorizationException('CSRF');
        }
    }
}
