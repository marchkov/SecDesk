<?php

declare(strict_types=1);

namespace SecDesk;

use PDO;
use SecDesk\Auth\AuthManager;
use SecDesk\Auth\Csrf;
use SecDesk\Auth\LocalAuthProvider;
use SecDesk\Auth\PasswordHasher;
use SecDesk\Auth\SessionManager;
use SecDesk\Authorization\AuthorizationException;
use SecDesk\Authorization\Gate;
use SecDesk\Controllers\Admin\AuditController;
use SecDesk\Controllers\Admin\DatabaseController;
use SecDesk\Controllers\Admin\SettingsController;
use SecDesk\Controllers\Admin\UpdatesController;
use SecDesk\Controllers\Admin\UsersController;
use SecDesk\Controllers\AuthController;
use SecDesk\Controllers\DashboardController;
use SecDesk\Controllers\ImportController;
use SecDesk\Controllers\InventoryController;
use SecDesk\Controllers\InstallController;
use SecDesk\Controllers\ProfileController;
use SecDesk\Controllers\LocaleController;
use SecDesk\Controllers\ThemeController;
use SecDesk\Database\ConnectionFactory;
use SecDesk\Database\MigrationManager;
use SecDesk\Http\Request;
use SecDesk\Http\Response;
use SecDesk\Http\Router;
use SecDesk\Repositories\AuditRepository;
use SecDesk\Repositories\LoginAttemptRepository;
use SecDesk\Repositories\SessionRepository;
use SecDesk\Repositories\SettingsRepository;
use SecDesk\Repositories\UpdateRepository;
use SecDesk\Repositories\VulnerabilityReadRepository;
use SecDesk\Repositories\UserRepository;
use SecDesk\Services\ConfigWriter;
use SecDesk\Services\InstallerService;
use SecDesk\Services\Translator;
use SecDesk\Services\View;
use SecDesk\Support\AppTime;
use SecDesk\Support\ClientIpResolver;
use SecDesk\Support\Escaper;
use SecDesk\Support\Https;
use SecDesk\Support\Locale;
use SecDesk\Support\Theme;
use Throwable;

final class Application
{
    private string $root;
    /** @var array<string, mixed> */
    private array $config = [];
    private bool $installed = false;
    private ?PDO $pdo = null;
    private ?AuthManager $auth = null;
    private ?Gate $gate = null;
    private ?Csrf $csrf = null;
    private ?View $view = null;
    private ?Translator $translator = null;
    private ?InstallerService $installer = null;
    private ?SessionManager $sessions = null;
    private ?UserRepository $users = null;
    private ?SettingsRepository $settings = null;
    private ?AuditRepository $audit = null;
    private PasswordHasher $hasher;
    private bool $https = false;
    private string $theme = Theme::DEFAULT;

    public function __construct(string $root)
    {
        $this->root = rtrim($root, '/\\');
        $this->hasher = new PasswordHasher();
        date_default_timezone_set('UTC');
    }

    public function run(): void
    {
        $this->handle(Request::fromGlobals())->send();
    }

    /**
     * Handle a request and return the response (used by HTTP integration tests).
     */
    public function handle(Request $request): Response
    {
        $writerGate = null;
        try {
            // Gate ALL requests (including GET/session) before bootstrap when updater is provisioned.
            $writerGate = $this->acquireWriterGateBeforeBootstrap();
            if ($writerGate !== null) {
                $this->assertMaintenanceClearUnderGate();
            }
            $request = $this->bootstrap($request);
            $response = $this->dispatch($request);
        } catch (AuthorizationException $exception) {
            $message = $exception->getMessage();
            if ($message === 'Unauthenticated' || $message === 'Unauthenticated.') {
                $response = Response::redirect('/login');
            } elseif ($message === 'CSRF') {
                $response = Response::html($this->renderError(400, 'csrf.invalid'), 400);
            } else {
                $response = Response::html($this->renderError(403, 'error.forbidden'), 403);
            }
        } catch (Throwable $exception) {
            $response = $this->errorResponse($exception);
        } finally {
            $writerGate?->release();
        }
        return $this->securityHeaders($response);
    }

    /**
     * Shared writer gate before bootstrap so updates can drain GET/session traffic too.
     */
    private function acquireWriterGateBeforeBootstrap(): ?\SecDesk\Update\WriterGate
    {
        $privileged = \SecDesk\Update\MaintenanceGate::resolvePrivilegedRoot($this->root);
        $lockPath = $privileged . '/writers.lock';
        $provisioned = \SecDesk\Update\PrivilegedWorkspace::isProvisioned($privileged);
        if (!$provisioned) {
            return null;
        }
        // Fail closed once provisioned: missing, symlink, or inaccessible lock.
        if (!is_file($lockPath) || is_link($lockPath)) {
            throw new AuthorizationException('SecDesk is temporarily unavailable for maintenance.');
        }
        try {
            $gate = new \SecDesk\Update\WriterGate($lockPath);
            $gate->acquireShared(3);
            return $gate;
        } catch (Throwable) {
            throw new AuthorizationException('SecDesk is temporarily unavailable for maintenance.');
        }
    }

    private function assertMaintenanceClearUnderGate(): void
    {
        $status = \SecDesk\Update\MaintenanceGate::inspect($this->root);
        if (!empty($status['enabled'])) {
            throw new AuthorizationException('SecDesk is temporarily unavailable for maintenance.');
        }
    }

    private function bootstrap(Request $request): Request
    {
        $configFile = $this->root . '/config/config.php';
        $this->installed = is_file($configFile) && is_file($this->root . '/storage/install/installed.lock');
        if ($this->installed) {
            /** @var mixed $loaded */
            $loaded = require $configFile;
            $this->config = is_array($loaded) ? $loaded : [];
        } else {
            /** @var mixed $example */
            $example = require $this->root . '/config/config.example.php';
            $this->config = is_array($example) ? $example : [];
        }

        $security = is_array($this->config['security'] ?? null) ? $this->config['security'] : [];
        // Resolve client IP once; use Request server (tests) with $_SERVER fallback for HTTPS peers.
        $server = $request->server();
        if ($server === []) {
            $server = $_SERVER;
        }
        $request = $request->withClientIp(ClientIpResolver::resolve($server, $security));
        $this->https = Https::isSecure($server !== [] ? $server : $_SERVER, $security);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            if ($this->installed) {
                Https::requireSecureCookies(
                    is_array($this->config['app'] ?? null) ? $this->config['app'] : [],
                    $security,
                    $this->https
                );
                SessionManager::configureCookieParams($security, $this->https);
            } else {
                // Installer may run on first HTTP boot; Secure cookies only when the request is HTTPS.
                $installSecurity = $security;
                $installSecurity['cookie_secure'] = $this->https;
                SessionManager::configureCookieParams($installSecurity, $this->https);
            }
            session_start();
        } elseif ($this->installed) {
            // Session already active (e.g. integration tests): still enforce HTTPS policy.
            Https::requireSecureCookies(
                is_array($this->config['app'] ?? null) ? $this->config['app'] : [],
                $security,
                $this->https
            );
        }

        $locale = Locale::normalize(
            isset($_SESSION['locale']) ? (string) $_SESSION['locale'] : (
                isset($this->config['app']['locale']) ? (string) $this->config['app']['locale'] : null
            )
        );
        $this->translator = Translator::load($this->root, $locale);
        $this->view = new View($this->root . '/app/Views', $this->translator);
        $this->csrf = new Csrf((string) ($this->config['security']['csrf_token_key'] ?? '_csrf'));
        $this->installer = new InstallerService(
            $this->root,
            new ConnectionFactory(),
            MigrationManager::fromProjectRoot($this->root),
            $this->hasher,
            new ConfigWriter($this->root . '/config/config.php'),
        );

        $dbTheme = null;
        $userTheme = null;
        $userLocale = null;
        if ($this->installed) {
            $this->pdo = (new ConnectionFactory())->createFromConfig($this->config);
            $this->users = new UserRepository($this->pdo);
            $this->settings = new SettingsRepository($this->pdo);
            $this->audit = new AuditRepository($this->pdo);
            $sessionsRepo = new SessionRepository($this->pdo);
            $attempts = new LoginAttemptRepository($this->pdo);
            $this->sessions = new SessionManager($sessionsRepo, $this->config['security'] ?? []);
            $provider = new LocalAuthProvider($this->users, $this->hasher);
            $this->auth = new AuthManager(
                $provider,
                $this->sessions,
                $this->users,
                $attempts,
                $this->audit,
                $this->config['security'] ?? []
            );
            $this->auth->refreshFromSession($request);
            $this->gate = new Gate();

            if ($this->auth->check()) {
                $user = $this->auth->user();
                $userTheme = is_array($user) && isset($user['preferred_theme']) && is_string($user['preferred_theme'])
                    && $user['preferred_theme'] !== ''
                    ? $user['preferred_theme'] : null;
                $userLocale = is_array($user) && isset($user['preferred_locale']) && is_string($user['preferred_locale'])
                    && $user['preferred_locale'] !== ''
                    ? $user['preferred_locale'] : null;
                $dbTheme = $this->settings->get('app.theme');
            } else {
                $dbTheme = $this->settings->get('app.theme');
            }
        }

        // Authenticated explicit preferences take precedence over anonymous cookies after login.
        if ($userTheme !== null) {
            $this->theme = Theme::normalize($userTheme);
        } else {
            $this->theme = Theme::resolve(
                $request->cookie(Theme::COOKIE),
                isset($_SESSION['theme']) ? (string) $_SESSION['theme'] : null,
                is_string($dbTheme) ? $dbTheme : null,
                isset($this->config['app']['theme']) ? (string) $this->config['app']['theme'] : null
            );
        }
        $_SESSION['theme'] = $this->theme;

        if ($userLocale !== null) {
            $locale = Locale::normalize($userLocale);
        } elseif (Locale::isValid($request->cookie(Locale::COOKIE))) {
            $locale = Locale::normalize($request->cookie(Locale::COOKIE));
        } elseif ($this->installed && $this->settings !== null) {
            $adminLocale = $this->settings->get('app.locale');
            if (is_string($adminLocale) && Locale::isValid($adminLocale)) {
                $locale = Locale::normalize($adminLocale);
            }
        }
        $_SESSION['locale'] = $locale;
        $this->translator = Translator::load($this->root, $locale);
        $this->view = new View($this->root . '/app/Views', $this->translator);
        $zone = AppTime::DEFAULT_ZONE;
        if ($this->installed && $this->settings !== null) {
            $zone = AppTime::normalizeZone($this->settings->get('app.timezone', AppTime::DEFAULT_ZONE));
        }
        $this->view->setTimezone($zone);

        return $request;
    }

    private function dispatch(Request $request): Response
    {
        $this->view()->setRequestPath($request->path());
        $path = $request->path();
        $themeController = new ThemeController(
            $this->csrf(),
            $this->auth,
            $this->users,
            $this->https
        );
        $localeController = new LocaleController(
            $this->csrf(),
            $this->auth,
            $this->users,
            $this->https
        );

        if ($request->method() === 'POST' && $path === '/preferences/theme') {
            return $themeController->update($request);
        }
        if ($request->method() === 'POST' && $path === '/preferences/locale') {
            return $localeController->update($request);
        }

        if (!$this->installed) {
            if (!str_starts_with($path, '/install')) {
                return Response::redirect('/install');
            }
            $security = is_array($this->config['security'] ?? null) ? $this->config['security'] : [];
            $allowInsecureInstall = (bool) ($security['allow_insecure_install'] ?? false)
                || getenv('SECDESK_ALLOW_INSECURE_INSTALL') === '1';
            return (new InstallController(
                $this->installer(),
                $this->view(),
                $this->csrf(),
                $this->translator(),
                $this->hasher,
                $this->https,
                $allowInsecureInstall
            ))->handle($request);
        }

        if (str_starts_with($path, '/install')) {
            return Response::redirect('/login');
        }

        $router = new Router();
        $auth = new AuthController($this->auth(), $this->csrf(), $this->view(), $this->translator());
        $read = new VulnerabilityReadRepository($this->pdo());
        $dashboard = new DashboardController($this->view(), $this->gate(), $this->auth(), $read);
        $inventory = new InventoryController($read, $this->view(), $this->gate(), $this->auth(), $this->translator(), $this->users());
        $import = new ImportController(
            $this->root,
            $this->pdo(),
            $this->config,
            $this->audit(),
            $this->gate(),
            $this->auth(),
            $this->csrf(),
            $this->view(),
            $this->translator(),
            $this->settings()
        );
        $users = new UsersController(
            $this->users(),
            $this->sessions(),
            $this->hasher,
            $this->audit(),
            $this->gate(),
            $this->auth(),
            $this->csrf(),
            $this->view(),
            $this->translator()
        );
        $settings = new SettingsController(
            $this->settings(),
            $this->audit(),
            $this->gate(),
            $this->auth(),
            $this->csrf(),
            $this->view(),
            $this->translator()
        );
        $database = new DatabaseController(
            $this->pdo(),
            $this->config,
            MigrationManager::fromProjectRoot($this->root),
            $this->gate(),
            $this->auth(),
            $this->view(),
            $this->translator()
        );
        $audit = new AuditController($this->audit(), $this->gate(), $this->auth(), $this->view(), $this->translator(), $this->users());
        $updates = new UpdatesController(
            $this->config,
            $this->root,
            new UpdateRepository($this->pdo()),
            $this->audit(),
            $this->gate(),
            $this->auth(),
            $this->csrf(),
            $this->view(),
            $this->translator()
        );
        $profile = new ProfileController(
            $this->users(),
            $this->sessions(),
            $this->hasher,
            $this->audit(),
            $this->auth(),
            $this->csrf(),
            $this->view(),
            $this->translator()
        );

        $router->get('/login', fn () => $auth->showLogin($request));
        $router->post('/login', fn () => $auth->login($request));
        $router->post('/logout', fn () => $auth->logout($request));
        $router->get('/', fn () => $dashboard->index($request));
        $router->get('/dashboard', fn () => $dashboard->index($request));
        $router->get('/networks', fn () => $inventory->networks($request));
        $router->get('/networks/{id}', fn (array $p) => $inventory->network($request, (int) $p['id']));
        $router->get('/hosts', fn () => $inventory->hosts($request));
        $router->get('/hosts/{id}', fn (array $p) => $inventory->host($request, (int) $p['id']));
        $router->get('/vulnerabilities', fn () => $inventory->findings($request));
        $router->get('/vulnerabilities/{id}', fn (array $p) => $inventory->finding($request, (int) $p['id']));
        $router->get('/scans', fn () => $inventory->scans($request));
        $router->get('/scans/{id}', fn (array $p) => $inventory->scan($request, (int) $p['id']));
        $router->get('/import', fn () => $import->index($request));
        $router->post('/import', fn () => $import->stage($request));
        $router->get('/import/{token}', fn (array $p) => $import->preview($request, (string) $p['token']));
        $router->post('/import/{token}', fn (array $p) => $import->accept($request, (string) $p['token']));
        $router->get('/admin/users', fn () => $users->index($request));
        $router->post('/admin/users', fn () => $users->create($request));
        $router->post('/admin/users/{id}', fn (array $p) => $users->update($request, (int) $p['id']));
        $router->post('/admin/users/{id}/password', fn (array $p) => $users->resetPassword($request, (int) $p['id']));
        $router->post('/admin/users/{id}/revoke-sessions', fn (array $p) => $users->revokeSessions($request, (int) $p['id']));
        $router->get('/admin/settings', fn () => $settings->index($request));
        $router->post('/admin/settings', fn () => $settings->save($request));
        $router->get('/admin/database', fn () => $database->index($request));
        $router->get('/admin/audit', fn () => $audit->index($request));
        $router->get('/admin/updates', fn () => $updates->index($request));
        $router->post('/admin/updates/check', fn () => $updates->check($request));
        $router->post('/admin/updates/import', fn () => $updates->importOffline($request));
        $router->post('/admin/updates/prepare', fn () => $updates->prepare($request));
        $router->get('/profile', fn () => $profile->index($request));
        $router->post('/profile/password', fn () => $profile->changePassword($request));

        $match = $router->match($request);
        if ($match === null) {
            return Response::html($this->renderError(404, 'error.not_found'), 404);
        }

        $handler = $match['handler'];
        $result = $handler($match['params']);
        return $result instanceof Response ? $result : Response::html((string) $result);
    }

    private function renderError(int $status, string $key): string
    {
        $message = $this->translator?->get($key) ?? $key;
        return '<!DOCTYPE html><html><body><h1>' . Escaper::html((string) $status)
            . '</h1><p>' . Escaper::html($message) . '</p></body></html>';
    }

    private function errorResponse(Throwable $exception): Response
    {
        $debug = (bool) ($this->config['app']['debug'] ?? false);
        if ($debug) {
            return Response::text($exception->getMessage(), 500);
        }
        return Response::html($this->renderError(500, 'error.server'), 500);
    }

    private function securityHeaders(Response $response): Response
    {
        return $response
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate, private')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('Content-Security-Policy', "default-src 'self'; style-src 'self'; script-src 'self'; img-src 'self' data:; frame-ancestors 'none'");
    }

    public function installer(): InstallerService
    {
        return $this->installer ?? throw new \RuntimeException('Installer unavailable.');
    }

    public function view(): View
    {
        return $this->view ?? throw new \RuntimeException('View unavailable.');
    }

    public function csrf(): Csrf
    {
        return $this->csrf ?? throw new \RuntimeException('CSRF unavailable.');
    }

    public function translator(): Translator
    {
        return $this->translator ?? throw new \RuntimeException('Translator unavailable.');
    }

    public function auth(): AuthManager
    {
        return $this->auth ?? throw new \RuntimeException('Auth unavailable.');
    }

    public function gate(): Gate
    {
        return $this->gate ?? throw new \RuntimeException('Gate unavailable.');
    }

    public function users(): UserRepository
    {
        return $this->users ?? throw new \RuntimeException('Users unavailable.');
    }

    public function sessions(): SessionManager
    {
        return $this->sessions ?? throw new \RuntimeException('Sessions unavailable.');
    }

    public function settings(): SettingsRepository
    {
        return $this->settings ?? throw new \RuntimeException('Settings unavailable.');
    }

    public function audit(): AuditRepository
    {
        return $this->audit ?? throw new \RuntimeException('Audit unavailable.');
    }

    public function pdo(): PDO
    {
        return $this->pdo ?? throw new \RuntimeException('PDO unavailable.');
    }

    /**
     * @return array<string, mixed>
     */
    public function config(): array
    {
        return $this->config;
    }

    public function root(): string
    {
        return $this->root;
    }

    public function requireAuth(): void
    {
        if (!$this->auth()->check()) {
            throw new AuthorizationException('Unauthenticated.');
        }
    }

    public function requirePermission(string $permission): void
    {
        $this->requireAuth();
        $this->gate()->denyUnless($this->auth()->user(), $permission);
    }

    public function requireCsrf(Request $request): void
    {
        if (!$this->csrf()->validate($request)) {
            throw new AuthorizationException('CSRF');
        }
    }
}
