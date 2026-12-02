<?php

declare(strict_types=1);

namespace SecDesk\Controllers;

use SecDesk\Auth\AuthManager;
use SecDesk\Auth\Csrf;
use SecDesk\Authorization\AuthorizationException;
use SecDesk\Http\Request;
use SecDesk\Http\Response;
use SecDesk\Repositories\UserRepository;
use SecDesk\Support\Theme;

final class ThemeController
{
    public function __construct(
        private readonly Csrf $csrf,
        private readonly ?AuthManager $auth,
        private readonly ?UserRepository $users,
        private readonly bool $https,
    ) {
    }

    public function update(Request $request): Response
    {
        if (!$this->csrf->validate($request)) {
            throw new AuthorizationException('CSRF');
        }

        $theme = Theme::normalize($request->bodyString('theme', Theme::DEFAULT));
        Theme::persistCookie($theme, $this->https);
        $_SESSION['theme'] = $theme;

        // Individual preference only — never overwrite administrator global app.theme defaults.
        if ($this->auth !== null && $this->auth->check() && $this->users !== null) {
            $userId = $this->auth->userId();
            if ($userId !== null) {
                $this->users->updatePreferences($userId, $theme, null);
            }
        }

        return Response::redirect($request->safeRedirectPath('redirect', '/'));
    }
}
