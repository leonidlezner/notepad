<?php

declare(strict_types=1);

namespace Notebook;

final class PageController
{
    public function __construct(private Sessions $sessions, private UserRepository $users, private bool $trustProxy = false)
    {
    }

    public function index(Request $request): Response
    {
        $session = $this->sessions->find($request->sessionCookie($this->trustProxy));
        if ($session === null || $session['user_id'] === null) {
            $next = str_replace('%2F', '/', rawurlencode($request->path()));
            return new Response(302, '', ['Location' => '/accounts/login/?next=' . $next]);
        }
        $user = $this->users->find((int) $session['user_id']);
        $html = View::render('index', [
            'userId' => (int) $session['user_id'],
            'username' => (string) ($user['username'] ?? ''),
            'csrf' => $session['csrf_token'],
        ]);
        return new Response(200, $html, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']);
    }
}
