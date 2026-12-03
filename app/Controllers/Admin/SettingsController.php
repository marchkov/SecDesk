<?php

declare(strict_types=1);

namespace SecDesk\Controllers\Admin;

use SecDesk\Auth\AuthManager;
use SecDesk\Auth\Csrf;
use SecDesk\Authorization\AuthorizationException;
use SecDesk\Authorization\Gate;
use SecDesk\Authorization\Permission;
use SecDesk\Http\Request;
use SecDesk\Http\Response;
use SecDesk\Repositories\AuditRepository;
use SecDesk\Repositories\SettingsRepository;
use SecDesk\Services\Translator;
use SecDesk\Services\View;
use SecDesk\Support\AppTime;
use SecDesk\Support\Theme;

final class SettingsController
{
    public function __construct(
        private readonly SettingsRepository $settings,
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
        $flashError = $_SESSION['flash_error'] ?? null;
        unset($_SESSION['flash'], $_SESSION['flash_error']);
        return Response::html($this->view->render('admin/settings', [
            'settings' => $this->settings->all(),
            'flash' => $flash,
            'flashError' => $flashError,
            'authUser' => $this->auth->user(),
            'theme' => \SecDesk\Support\Theme::normalize($_SESSION['theme'] ?? null),
            'locale' => $this->translator->locale(),
            'csrf' => $this->csrf->token(),
            'title' => $this->translator->get('settings.title'),
        ]));
    }

    public function save(Request $request): Response
    {
        $this->authorize();
        if (!$this->csrf->validate($request)) {
            throw new AuthorizationException('CSRF');
        }
        $locale = in_array($request->bodyString('locale'), ['cs', 'en'], true)
            ? $request->bodyString('locale') : 'cs';
        $theme = Theme::normalize($request->bodyString('theme', Theme::DEFAULT));
        $timezone = AppTime::normalizeZone($request->bodyString('timezone', AppTime::DEFAULT_ZONE));
        $importError = $request->bodyString('max_files') === '' ? null : $this->saveImportLimits($request);
        if ($importError !== null) {
            $_SESSION['flash_error'] = $importError;
            return Response::redirect('/admin/settings');
        }
        $this->settings->set('app.locale', $locale);
        $this->settings->set('app.theme', $theme);
        $this->settings->set('app.timezone', $timezone);
        $_SESSION['locale'] = $locale;
        $_SESSION['theme'] = $theme;
        $https = \SecDesk\Support\Https::isSecure($_SERVER, []);
        Theme::persistCookie($theme, $https);
        $this->audit->write(
            $this->auth->userId(),
            'admin.settings_updated',
            'settings',
            null,
            $request->ip(),
            ['locale' => $locale, 'theme' => $theme]
        );
        $_SESSION['flash'] = $this->translator->get('settings.saved');
        return Response::redirect('/admin/settings');
    }

    private function saveImportLimits(Request $request): ?string
    {
        $limits = [
            'import.max_files' => $this->bounded($request->bodyString('max_files'), 1, 500),
            'import.max_file_bytes' => $this->bounded($request->bodyString('max_file_bytes'), 1024, 1073741824),
            'import.max_rows' => $this->bounded($request->bodyString('max_rows'), 1, 2000000),
            'import.max_hosts' => $this->bounded($request->bodyString('max_hosts'), 1, 2000000),
            'import.preview_ttl_seconds' => $this->bounded($request->bodyString('preview_ttl_seconds'), 300, 604800),
        ];
        foreach ($limits as $value) {
            if ($value === null) {
                return $this->translator->get('settings.import_invalid');
            }
        }
        foreach ($limits as $key => $value) {
            $this->settings->set($key, (string) $value);
        }

        return null;
    }

    private function bounded(string $raw, int $min, int $max): ?int
    {
        if ($raw === '' || preg_match('/^\d+$/', $raw) !== 1) {
            return null;
        }
        $value = (int) $raw;
        if ($value < $min || $value > $max) {
            return null;
        }

        return $value;
    }

    private function authorize(): void
    {
        $user = $this->auth->user();
        if ($user === null) {
            throw new AuthorizationException('Unauthenticated');
        }
        $this->gate->denyUnless($user, Permission::ADMIN_SETTINGS_MANAGE);
    }
}
