<?php

declare(strict_types=1);

namespace SecDesk\Controllers;

use SecDesk\Auth\AuthManager;
use SecDesk\Auth\Csrf;
use SecDesk\Http\Request;
use SecDesk\Http\Response;
use SecDesk\Services\Translator;
use SecDesk\Services\View;

final class AuthController
{
    public function __construct(
        private readonly AuthManager $auth,
        private readonly Csrf $csrf,
        private readonly View $view,
        private readonly Translator $translator,
    ) {
    }

    public function showLogin(Request $request): Response
    {
        if ($this->auth->check()) {
            return Response::redirect('/dashboard');
        }
        return Response::html($this->view->render('auth/login', [
            'csrf' => $this->csrf->token(),
            'error' => null,
            'authUser' => null,
            'theme' => \SecDesk\Support\Theme::normalize($_SESSION['theme'] ?? null),
            'locale' => $this->translator->locale(),
            'title' => $this->translator->get('auth.login_title'),
        ], 'layouts/auth'));
    }

    public function login(Request $request): Response
    {
        if (!$this->csrf->validate($request)) {
            return Response::html($this->view->render('auth/login', [
                'csrf' => $this->csrf->token(),
                'error' => $this->translator->get('csrf.invalid'),
                'authUser' => null,
                'theme' => \SecDesk\Support\Theme::normalize($_SESSION['theme'] ?? null),
                'locale' => $this->translator->locale(),
                'title' => $this->translator->get('auth.login_title'),
            ], 'layouts/auth'), 400);
        }

        $ok = $this->auth->attempt($request->bodyString('username'), $request->password('password'), $request);
        if (!$ok) {
            return Response::html($this->view->render('auth/login', [
                'csrf' => $this->csrf->token(),
                'error' => $this->translator->get('auth.failed'),
                'authUser' => null,
                'theme' => \SecDesk\Support\Theme::normalize($_SESSION['theme'] ?? null),
                'locale' => $this->translator->locale(),
                'title' => $this->translator->get('auth.login_title'),
            ], 'layouts/auth'), 401);
        }

        return Response::redirect('/dashboard');
    }

    public function logout(Request $request): Response
    {
        if ($this->csrf->validate($request)) {
            $this->auth->logout($request);
        }
        return Response::redirect('/login');
    }
}
