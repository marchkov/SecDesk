<?php

declare(strict_types=1);

namespace SecDesk\Controllers;

use SecDesk\Auth\AuthManager;
use SecDesk\Auth\Csrf;
use SecDesk\Authorization\AuthorizationException;
use SecDesk\Http\Request;
use SecDesk\Http\Response;
use SecDesk\Repositories\SettingsRepository;
use SecDesk\Support\Theme;

final class ThemeController
{
    public function __construct(
        private readonly Csrf $csrf,
        private readonly ?AuthManager $auth,
        private readonly ?SettingsRepository $settings,
        private readonly bool $https,
    ) {
    }

    public function update(Request $request): Response
    {
        if (!$this->csrf->validate($request)) {
            throw new AuthorizationException('CSRF');
        }

        $theme = Theme::normalize($request->string('theme', Theme::DEFAULT));
        Theme::persistCookie($theme, $this->https);
        $_SESSION['theme'] = $theme;

        if ($this->auth !== null && $this->auth->check() && $this->settings !== null) {
            $this->settings->set('app.theme', $theme);
        }

        return Response::redirect($this->safeRedirect($request));
    }

    private function safeRedirect(Request $request): string
    {
        $redirect = $request->string('redirect');
        if ($redirect !== '' && str_starts_with($redirect, '/') && !str_starts_with($redirect, '//')) {
            return $redirect;
        }

        $referer = $_SERVER['HTTP_REFERER'] ?? null;
        if (is_string($referer) && $referer !== '') {
            $path = parse_url($referer, PHP_URL_PATH);
            if (is_string($path) && str_starts_with($path, '/') && !str_starts_with($path, '//')) {
                return $path;
            }
        }

        return '/';
    }
}
