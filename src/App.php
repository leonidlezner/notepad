<?php

declare(strict_types=1);

namespace Notebook;

use PDO;
use Throwable;

final class App
{
    private Router $router;

    /** @param array<string, string> $config */
    public function __construct(private PDO $pdo, private array $config)
    {
        $this->router = new Router();
        $this->sessions = new Sessions($pdo);
        $this->users = new UserRepository($pdo);
        $this->registerRoutes();
    }

    private Sessions $sessions;
    private UserRepository $users;

    private function registerRoutes(): void
    {
        $auth = new AuthController($this);
        $this->router->add('GET', '/accounts/login/', $auth->showLogin(...));
        $this->router->add('POST', '/accounts/login/', $auth->login(...));
        $this->router->add('POST', '/accounts/logout/', $auth->logout(...));
        $this->router->add('GET', '/', $this->index(...));
        (new ApiController($this))->register($this->router);
    }

    public function sessions(): Sessions
    {
        return $this->sessions;
    }

    public function users(): UserRepository
    {
        return $this->users;
    }

    public function isSecure(Request $request): bool
    {
        return strtolower((string) ($request->server()['HTTPS'] ?? '')) === 'on';
    }

    /**
     * Authenticates an API request: a logged-in session (else 401), then a CSRF check for unsafe methods (else 403).
     *
     * @return array{user: array<string, mixed>, session: array<string, mixed>}|Response
     */
    public function authenticate(Request $request): array|Response
    {
        $session = $this->sessions->find($request->cookie(Sessions::COOKIE));
        $user = $session !== null && $session['user_id'] !== null ? $this->users->find((int) $session['user_id']) : null;
        if ($session === null || $user === null) {
            return Response::json(['error' => 'authentication required'], 401);
        }
        $csrf = $this->checkCsrf($request, $session);
        return $csrf ?? ['user' => $user, 'session' => $session];
    }

    /** Returns null when the request is safe or carries the right token, else a 403 response. */
    public function checkCsrf(Request $request, array $session): ?Response
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return null;
        }
        $token = $request->header('X-CSRF-Token') ?? ($request->form()['csrf_token'] ?? '');
        if (hash_equals((string) $session['csrf_token'], $token)) {
            return null;
        }
        return str_starts_with($request->path(), '/api/')
            ? Response::json(['error' => 'CSRF verification failed'], 403)
            : new Response(403, 'CSRF verification failed', ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function index(Request $request): Response
    {
        $session = $this->sessions->find($request->cookie(Sessions::COOKIE));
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

    public function router(): Router
    {
        return $this->router;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** @return array<string, string> */
    public function config(): array
    {
        return $this->config;
    }

    public function handle(Request $request): Response
    {
        try {
            $response = $this->router->dispatch($request);
            if ($response->status() === 404 && !str_starts_with($request->path(), '/api/')) {
                $response = new Response(404, 'Not found', ['Content-Type' => 'text/plain; charset=utf-8']);
            }
        } catch (Throwable $error) {
            error_log((string) $error);
            $response = Response::json(['error' => 'internal error'], 500);
        }
        return $this->withSecurityHeaders($response);
    }

    private function withSecurityHeaders(Response $response): Response
    {
        $csp = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
            . "object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'";
        return $response
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Referrer-Policy', 'same-origin')
            ->withHeader('Content-Security-Policy', $csp);
    }
}
