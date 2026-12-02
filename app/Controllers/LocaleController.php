<?php

declare(strict_types=1);

namespace SecDesk\Controllers;

use SecDesk\Auth\AuthManager;
use SecDesk\Auth\Csrf;
use SecDesk\Authorization\AuthorizationException;
use SecDesk\Http\Request;
use SecDesk\Http\Response;
use SecDesk\Repositories\UserRepository;
use SecDesk\Support\Locale;

final class LocaleController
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

        $locale = Locale::normalize($request->bodyString('locale', Locale::DEFAULT));
        Locale::persistCookie($locale, $this->https);
        $_SESSION['locale'] = $locale;

        // Locale-only update — never clears preferred_theme.
        if ($this->auth !== null && $this->auth->check() && $this->users !== null) {
            $userId = $this->auth->userId();
            if ($userId !== null) {
                $this->users->setPreferredLocale($userId, $locale);
            }
        }

        return Response::redirect($request->safeRedirectPath('redirect', '/'));
    }
}
