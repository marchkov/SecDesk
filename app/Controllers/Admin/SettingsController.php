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
        unset($_SESSION['flash']);
        return Response::html($this->view->render('admin/settings', [
            'settings' => $this->settings->all(),
            'flash' => $flash,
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
        $locale = in_array($request->string('locale'), ['cs', 'en'], true)
            ? $request->string('locale') : 'cs';
        $theme = Theme::normalize($request->string('theme', Theme::DEFAULT));
        $timezone = $request->string('timezone', 'UTC') ?: 'UTC';
        $this->settings->set('app.locale', $locale);
        $this->settings->set('app.theme', $theme);
        $this->settings->set('app.timezone', $timezone);
        $_SESSION['locale'] = $locale;
        $_SESSION['theme'] = $theme;
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ((string) ($_SERVER['SERVER_PORT'] ?? '') === '443');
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

    private function authorize(): void
    {
        $user = $this->auth->user();
        if ($user === null) {
            throw new AuthorizationException('Unauthenticated');
        }
        $this->gate->denyUnless($user, Permission::ADMIN_SETTINGS_MANAGE);
    }
}
