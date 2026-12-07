<?php

declare(strict_types=1);

namespace Notebook;

final class AuthController
{
    private const MAX_FAILURES = 5;
    private const MAX_PER_IP = 20;
    private const WINDOW_MINUTES = 15;

    public function __construct(private App $app)
    {
    }

    public function showLogin(Request $request): Response
    {
        // Reflected (escaped) here; it is validated when the form is posted.
        $next = $request->query()['next'] ?? '';
        return $this->loginPage($request, null, is_string($next) ? $next : '', 200, '');
    }

    public function login(Request $request): Response
    {
        $sessions = $this->app->sessions();
        $session = $sessions->find($request->sessionCookie($this->app->trustProxy()));
        $form = $request->form();
        if ($session === null || !hash_equals($session['csrf_token'], $form['csrf_token'] ?? '')) {
            return $this->forbidden();
        }
        $rawUsername = $form['username'] ?? '';
        $username = Username::normalize($rawUsername);
        // Names that break the rule get a hashed key, so they fit the column and can't share a key with a real account.
        $key = [
            $username !== null ? mb_strtolower($username) : 'invalid:' . hash('sha256', $rawUsername),
            $request->clientIp($this->app->trustProxy()),
        ];
        $next = $this->safeNext($form['next'] ?? '');

        // Record the attempt first, then count: parallel requests can't all pass the limit before anyone is counted.
        $this->recordAttempt($key);
        if ($this->attemptCount($key) > self::MAX_FAILURES || $this->ipAttemptCount($key[1]) > self::MAX_PER_IP) {
            return $this->loginPage($request, 'Too many failed attempts. Please try again later.', $next, 429, $username ?? '');
        }
        $user = $this->app->users()->verify($rawUsername, $form['password'] ?? '');
        if ($user === null) {
            return $this->loginPage($request, 'Please enter a correct username and password.', $next, 200, $username ?? '');
        }
        $this->pdo()->prepare('DELETE FROM login_attempts WHERE username = ? AND ip = ?')->execute($key);
        $sessions->destroy($request->sessionCookie($this->app->trustProxy()));
        $remember = ($form['remember'] ?? '') === '1';
        [$cookie] = $sessions->create((int) $user['id'], $remember);
        return (new Response(302, '', ['Location' => $next !== '' ? $next : '/']))
            ->withHeader('Set-Cookie', Sessions::cookieHeader($cookie, $this->app->isSecure($request), false, $remember));
    }

    public function logout(Request $request): Response
    {
        $session = $this->app->sessions()->find($request->sessionCookie($this->app->trustProxy()));
        if ($session === null || $this->app->checkCsrf($request, $session) !== null) {
            return $this->forbidden();
        }
        $this->app->sessions()->destroy($request->sessionCookie($this->app->trustProxy()));
        return (new Response(302, '', ['Location' => '/accounts/login/']))
            ->withHeader('Set-Cookie', Sessions::cookieHeader('', $this->app->isSecure($request), true))
            ->withHeader('Clear-Site-Data', '"cache", "storage"');
    }

    /**
     * @param string $username the name to keep in the form: valid names only, so odd input is never reflected
     */
    private function loginPage(Request $request, ?string $error, string $next, int $status, string $username): Response
    {
        $sessions = $this->app->sessions();
        $session = $sessions->find($request->sessionCookie($this->app->trustProxy()));
        $cookie = null;
        if ($session === null) {
            [$cookie, $session] = $sessions->create(null);
        }
        $html = View::render('login', ['csrf' => $session['csrf_token'], 'next' => $next, 'error' => $error, 'username' => $username]);
        $response = new Response($status, $html, ['Content-Type' => 'text/html; charset=utf-8']);
        return $cookie === null
            ? $response
            : $response->withHeader('Set-Cookie', Sessions::cookieHeader($cookie, $this->app->isSecure($request)));
    }

    /**
     * Stores an attempt and drops attempts that are out of the window.
     *
     * @param array{0: string, 1: string} $key
     */
    private function recordAttempt(array $key): void
    {
        $this->pdo()->exec('DELETE FROM login_attempts WHERE attempted_at < NOW(6) - INTERVAL ' . self::WINDOW_MINUTES . ' MINUTE');
        $this->pdo()->prepare('INSERT INTO login_attempts (username, ip) VALUES (?, ?)')->execute($key);
    }

    /**
     * @param array{0: string, 1: string} $key
     */
    private function attemptCount(array $key): int
    {
        $stmt = $this->pdo()->prepare(
            'SELECT COUNT(*) FROM login_attempts WHERE username = ? AND ip = ? '
            . 'AND attempted_at > NOW(6) - INTERVAL ' . self::WINDOW_MINUTES . ' MINUTE'
        );
        $stmt->execute($key);
        return (int) $stmt->fetchColumn();
    }

    private function ipAttemptCount(string $ip): int
    {
        $stmt = $this->pdo()->prepare(
            'SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at > NOW(6) - INTERVAL ' . self::WINDOW_MINUTES . ' MINUTE'
        );
        $stmt->execute([$ip]);
        return (int) $stmt->fetchColumn();
    }

    /** Only same-site relative paths are allowed as redirect targets. */
    private function safeNext(mixed $next): string
    {
        if (!is_string($next) || !preg_match('#^/(?!/)[^\\\\\x00-\x1f]*$#', $next)) {
            return '';
        }
        return $next;
    }

    private function forbidden(): Response
    {
        return new Response(403, 'CSRF verification failed', ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function pdo(): \PDO
    {
        return $this->app->pdo();
    }
}
