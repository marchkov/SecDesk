<?php

declare(strict_types=1);

namespace SecDesk\Controllers;

use SecDesk\Auth\Csrf;
use SecDesk\Auth\PasswordHasher;
use SecDesk\Http\Request;
use SecDesk\Http\Response;
use SecDesk\Repositories\UserRepository;
use SecDesk\Services\InstallerService;
use SecDesk\Services\Translator;
use SecDesk\Services\View;
use SecDesk\Support\Theme;
use Throwable;

final class InstallController
{
    public function __construct(
        private readonly InstallerService $installer,
        private readonly View $view,
        private readonly Csrf $csrf,
        private readonly Translator $translator,
        private readonly PasswordHasher $hasher,
        private readonly bool $https = false,
        private readonly bool $allowInsecureInstall = false,
    ) {
    }

    public function handle(Request $request): Response
    {
        if ($this->installer->isInstalled()) {
            return Response::redirect('/login');
        }

        $this->installer->recoverInterrupted();

        // HTTPS required before rendering or processing any setup credential form (including token).
        try {
            $this->installer->assertSecureTransportForSecrets($this->https, $this->allowInsecureInstall);
        } catch (Throwable $exception) {
            return $this->transportBlockedPage($this->safeMessage($exception));
        }

        $authorized = !empty($_SESSION['setup_token_ok']);
        $state = $authorized ? $this->installer->readSessionState() : ['step' => 1, 'authorized' => false];
        $step = $authorized ? (int) ($state['step'] ?? 2) : 1;

        if ($request->isPost()) {
            if (!$this->csrf->validate($request)) {
                return $this->page($step, $this->publicState($state, $authorized), [$this->translator->get('csrf.invalid')]);
            }
            try {
                return $this->process($request, $state, $step, $authorized);
            } catch (Throwable $exception) {
                return $this->page($step, $this->publicState($state, $authorized), [$this->safeMessage($exception)]);
            }
        }

        return $this->page($step, $this->publicState($state, $authorized));
    }

    /**
     * @param array<string, mixed> $state
     */
    private function process(Request $request, array $state, int $step, bool $authorized): Response
    {
        if ($step === 1 || !$authorized) {
            $token = $request->bodyRaw('setup_token');
            if (!$this->installer->validateSetupToken($token)) {
                return $this->page(1, ['step' => 1], ['Invalid setup token.']);
            }
            $_SESSION['setup_token_ok'] = true;
            $state = ['step' => 2, 'authorized' => true];
            $this->installer->writeSessionState($state);
            return Response::redirect('/install');
        }

        if ($request->bodyString('direction') === 'back') {
            $state['step'] = max(1, $step - 1);
            if ((int) $state['step'] === 1) {
                $this->installer->clearSessionState();
                return Response::redirect('/install');
            }
            $this->installer->writeSessionState($this->installer->scrubCredentials($state));
            return Response::redirect('/install');
        }

        if ($request->bodyString('action') === 'cancel') {
            $this->installer->clearSessionState();
            return Response::redirect('/install');
        }

        switch ($step) {
            case 2:
                foreach ($this->installer->phpRequirementChecks() as $check) {
                    if (!$check['ok']) {
                        return $this->page(2, $this->publicState($state, true), ['Requirements failed: ' . $check['label']]);
                    }
                }
                $state['step'] = 3;
                break;
            case 3:
                foreach ($this->installer->permissionChecks() as $check) {
                    if (!$check['ok']) {
                        return $this->page(3, $this->publicState($state, true), ['Not writable: ' . $check['path']]);
                    }
                }
                $state['step'] = 4;
                break;
            case 4:
                $driver = $request->bodyString('driver', 'sqlite');
                if (!in_array($driver, ['sqlite', 'mariadb'], true)) {
                    return $this->page(4, $this->publicState($state, true), ['Unsupported database driver.']);
                }
                $state['database'] = ['driver' => $driver];
                $state['step'] = 5;
                break;
            case 5:
                $this->installer->assertSecureTransportForSecrets($this->https, $this->allowInsecureInstall);
                $driver = (string) (($state['database']['driver'] ?? 'sqlite'));
                if ($driver === 'sqlite') {
                    $path = $request->bodyString(
                        'sqlite_path',
                        dirname(__DIR__, 2) . '/storage/database/secdesk.sqlite'
                    );
                    $path = $this->installer->validateSqlitePath($path);
                    $state['database'] = [
                        'driver' => 'sqlite',
                        'sqlite' => ['path' => $path],
                        'mariadb' => [
                            'host' => '127.0.0.1',
                            'port' => 3306,
                            'database' => 'secdesk',
                            'username' => 'secdesk',
                            'password' => '',
                            'charset' => 'utf8mb4',
                        ],
                    ];
                } else {
                    $state['database'] = [
                        'driver' => 'mariadb',
                        'sqlite' => [
                            'path' => dirname(__DIR__, 2) . '/storage/database/secdesk.sqlite',
                        ],
                        'mariadb' => [
                            'host' => $request->bodyString('host', '127.0.0.1'),
                            'port' => (int) $request->bodyString('port', '3306'),
                            'database' => $request->bodyString('database'),
                            'username' => $request->bodyString('username'),
                            'password' => $request->password('password'),
                            'charset' => 'utf8mb4',
                            'ssl_ca' => $request->bodyString('ssl_ca') ?: null,
                            'ssl_cert' => $request->bodyString('ssl_cert') ?: null,
                            'ssl_key' => $request->bodyString('ssl_key') ?: null,
                            'ssl_verify' => $request->bodyString('ssl_verify', '1') === '1',
                        ],
                    ];
                }
                $this->installer->validateDatabaseConnection($state['database']);
                $state['step'] = 6;
                break;
            case 6:
                $this->installer->assertSecureTransportForSecrets($this->https, $this->allowInsecureInstall);
                $password = $request->password('password');
                $confirm = $request->password('password_confirm');
                if ($password !== $confirm) {
                    return $this->page(6, $this->publicState($state, true), ['Password confirmation does not match.']);
                }
                try {
                    $username = UserRepository::assertValidUsername($request->bodyString('username'));
                    $displayName = UserRepository::assertValidDisplayName($request->bodyString('display_name'));
                    $passwordHash = $this->hasher->hash($password);
                } catch (\InvalidArgumentException $exception) {
                    return $this->page(6, $this->publicState($state, true), [$exception->getMessage()]);
                }
                $state['admin'] = [
                    'username' => $username,
                    'display_name' => $displayName,
                    'password_hash' => $passwordHash,
                ];
                unset($password, $confirm, $passwordHash);
                $state['step'] = 7;
                break;
            case 7:
                $state['app'] = [
                    'locale' => in_array($request->bodyString('locale', 'cs'), ['cs', 'en'], true)
                        ? $request->bodyString('locale', 'cs') : 'cs',
                    'timezone' => $request->bodyString('timezone', 'UTC') ?: 'UTC',
                    'theme' => Theme::normalize($request->bodyString('theme', Theme::DEFAULT)),
                    'url' => $request->bodyString('url', ''),
                ];
                $state['step'] = 8;
                break;
            case 8:
                $this->installer->finalize($state, $this->allowInsecureInstall);
                $this->installer->clearSessionState();
                return Response::redirect('/login');
            default:
                $state['step'] = 1;
        }

        $this->installer->writeSessionState($state);
        return Response::redirect('/install');
    }

    /**
     * Strip secrets before rendering views.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function publicState(array $state, bool $authorized): array
    {
        if (!$authorized) {
            return ['step' => 1];
        }
        $public = $this->installer->scrubCredentials($state);
        if (isset($public['admin']['password_hash'])) {
            $public['admin']['password_hash'] = '[set]';
        }
        return $public;
    }

    /**
     * @param array<string, mixed> $state
     * @param list<string> $errors
     */
    private function page(int $step, array $state, array $errors = []): Response
    {
        return Response::html($this->view->render('install/wizard', [
            'step' => $step,
            'state' => $state,
            'errors' => $errors,
            'csrf' => $this->csrf->token(),
            'requirements' => $step >= 2 ? $this->installer->phpRequirementChecks() : [],
            'permissions' => $step >= 3 ? $this->installer->permissionChecks() : [],
            'transport_blocked' => false,
            'authUser' => null,
            'theme' => Theme::normalize($_SESSION['theme'] ?? null),
            'locale' => $this->translator->locale(),
            'title' => $this->translator->get('install.title'),
        ], 'layouts/install'));
    }

    private function transportBlockedPage(string $message): Response
    {
        return Response::html($this->view->render('install/wizard', [
            'step' => 0,
            'state' => ['step' => 0],
            'errors' => [$message],
            'csrf' => $this->csrf->token(),
            'requirements' => [],
            'permissions' => [],
            'transport_blocked' => true,
            'authUser' => null,
            'theme' => Theme::normalize($_SESSION['theme'] ?? null),
            'locale' => $this->translator->locale(),
            'title' => $this->translator->get('install.title'),
        ], 'layouts/install'));
    }

    private function safeMessage(Throwable $exception): string
    {
        $message = $exception->getMessage();
        // Transport policy messages must surface before generic credential redaction.
        if (str_starts_with($message, 'HTTPS is required')) {
            return $message;
        }
        $lower = strtolower($message);
        if (str_contains($lower, 'password') || str_contains($lower, 'sqlstate') || str_contains($lower, 'credentials')) {
            return 'Database configuration failed. Check settings and try again.';
        }
        // Known installer validation messages are safe to surface.
        if (
            str_starts_with($message, 'SQLite')
            || str_starts_with($message, 'MariaDB')
            || str_starts_with($message, 'Remote MariaDB')
            || str_starts_with($message, 'Incomplete')
            || str_starts_with($message, 'Another installation')
            || str_starts_with($message, 'Administrator')
            || str_starts_with($message, 'Username')
            || str_starts_with($message, 'Display name')
            || str_starts_with($message, 'Unsupported')
            || str_starts_with($message, 'Cannot')
            || str_starts_with($message, 'Application is already')
        ) {
            return $message;
        }
        return 'Installation failed. Check logs and try again.';
    }
}
