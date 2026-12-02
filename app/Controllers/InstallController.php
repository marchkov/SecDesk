<?php

declare(strict_types=1);

namespace SecDesk\Controllers;

use SecDesk\Auth\Csrf;
use SecDesk\Http\Request;
use SecDesk\Http\Response;
use SecDesk\Services\InstallerService;
use SecDesk\Services\Translator;
use SecDesk\Services\View;
use Throwable;

final class InstallController
{
    public function __construct(
        private readonly InstallerService $installer,
        private readonly View $view,
        private readonly Csrf $csrf,
        private readonly Translator $translator,
    ) {
    }

    public function handle(Request $request): Response
    {
        if ($this->installer->isInstalled()) {
            return Response::redirect('/login');
        }

        $this->installer->recoverInterrupted();
        $state = $this->installer->readState();
        $step = (int) ($state['step'] ?? 1);

        if ($request->isPost()) {
            if (!$this->csrf->validate($request)) {
                return $this->page($step, $state, [$this->translator->get('csrf.invalid')]);
            }
            try {
                return $this->process($request, $state, $step);
            } catch (Throwable $exception) {
                return $this->page($step, $state, [$this->safeMessage($exception)]);
            }
        }

        return $this->page($step, $state);
    }

    /**
     * @param array<string, mixed> $state
     */
    private function process(Request $request, array $state, int $step): Response
    {
        if ($step === 1) {
            $token = $request->string('setup_token');
            if (!$this->installer->validateSetupToken($token)) {
                return $this->page(1, $state, ['Invalid setup token.']);
            }
            $_SESSION['setup_token_ok'] = true;
            $state['step'] = 2;
            $this->installer->writeState($state);
            return Response::redirect('/install');
        }

        if (empty($_SESSION['setup_token_ok'])) {
            $state['step'] = 1;
            $this->installer->writeState($state);
            return Response::redirect('/install');
        }

        if ($request->string('direction') === 'back') {
            $state['step'] = max(1, $step - 1);
            $this->installer->writeState($state);
            return Response::redirect('/install');
        }

        switch ($step) {
            case 2:
                foreach ($this->installer->phpRequirementChecks() as $check) {
                    if (!$check['ok']) {
                        return $this->page(2, $state, ['Requirements failed: ' . $check['label']]);
                    }
                }
                $state['step'] = 3;
                break;
            case 3:
                foreach ($this->installer->permissionChecks() as $check) {
                    if (!$check['ok']) {
                        return $this->page(3, $state, ['Not writable: ' . $check['path']]);
                    }
                }
                $state['step'] = 4;
                break;
            case 4:
                $driver = $request->string('driver', 'sqlite');
                if (!in_array($driver, ['sqlite', 'mariadb'], true)) {
                    return $this->page(4, $state, ['Unsupported database driver.']);
                }
                $state['database'] = ['driver' => $driver];
                $state['step'] = 5;
                break;
            case 5:
                $driver = (string) (($state['database']['driver'] ?? 'sqlite'));
                if ($driver === 'sqlite') {
                    $path = $request->string(
                        'sqlite_path',
                        dirname(__DIR__, 2) . '/storage/database/secdesk.sqlite'
                    );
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
                            'host' => $request->string('host', '127.0.0.1'),
                            'port' => (int) $request->string('port', '3306'),
                            'database' => $request->string('database'),
                            'username' => $request->string('username'),
                            'password' => $request->string('password'),
                            'charset' => 'utf8mb4',
                            'ssl_ca' => $request->string('ssl_ca') ?: null,
                            'ssl_cert' => $request->string('ssl_cert') ?: null,
                            'ssl_key' => $request->string('ssl_key') ?: null,
                            'ssl_verify' => $request->string('ssl_verify', '1') === '1',
                        ],
                    ];
                }
                $this->installer->validateDatabaseConnection($state['database']);
                $state['step'] = 6;
                break;
            case 6:
                $password = $request->string('password');
                $confirm = $request->string('password_confirm');
                if (strlen($password) < 12) {
                    return $this->page(6, $state, ['Password must be at least 12 characters.']);
                }
                if ($password !== $confirm) {
                    return $this->page(6, $state, ['Password confirmation does not match.']);
                }
                $state['admin'] = [
                    'username' => $request->string('username'),
                    'display_name' => $request->string('display_name'),
                    'password' => $password,
                ];
                if ($state['admin']['username'] === '' || $state['admin']['display_name'] === '') {
                    return $this->page(6, $state, ['Username and display name are required.']);
                }
                $state['step'] = 7;
                break;
            case 7:
                $state['app'] = [
                    'locale' => in_array($request->string('locale', 'cs'), ['cs', 'en'], true)
                        ? $request->string('locale', 'cs') : 'cs',
                    'timezone' => $request->string('timezone', 'UTC') ?: 'UTC',
                    'theme' => in_array($request->string('theme', 'light'), ['light', 'dark'], true)
                        ? $request->string('theme', 'light') : 'light',
                    'url' => $request->string('url', ''),
                ];
                $state['step'] = 8;
                break;
            case 8:
                $this->installer->finalize($state);
                unset($_SESSION['setup_token_ok']);
                return Response::redirect('/login');
            default:
                $state['step'] = 1;
        }

        $this->installer->writeState($state);
        return Response::redirect('/install');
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
            'requirements' => $this->installer->phpRequirementChecks(),
            'permissions' => $this->installer->permissionChecks(),
            'authUser' => null,
            'theme' => 'light',
            'locale' => $this->translator->locale(),
            'title' => $this->translator->get('install.title'),
        ], 'layouts/install'));
    }

    private function safeMessage(Throwable $exception): string
    {
        $message = $exception->getMessage();
        // Never echo connection strings/passwords; keep generic for unexpected PDO issues.
        if (str_contains(strtolower($message), 'password') || str_contains(strtolower($message), 'sqlstate')) {
            return 'Database configuration failed. Check settings and try again.';
        }
        return $message;
    }
}
