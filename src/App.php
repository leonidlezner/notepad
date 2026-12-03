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
        $this->auth = new Auth($this->sessions, $this->users);
        $this->registerRoutes();
    }

    private Sessions $sessions;
    private UserRepository $users;
    private Auth $auth;

    private function registerRoutes(): void
    {
        $auth = new AuthController($this);
        $this->router->add('GET', '/accounts/login/', $auth->showLogin(...));
        $this->router->add('POST', '/accounts/login/', $auth->login(...));
        $this->router->add('POST', '/accounts/logout/', $auth->logout(...));
        $this->router->add('GET', '/', (new PageController($this->sessions, $this->users))->index(...));
        $this->registerApi();
    }

    private function registerApi(): void
    {
        $guard = new ApiGuard($this->auth);
        $folders = new FolderRepository($this->pdo);
        $notes = new NoteRepository($this->pdo);
        (new TreeController($folders, $notes))->register($this->router, $guard);
        (new FolderController($this->pdo, $folders, $notes, $this->users))->register($this->router, $guard);
        (new NoteController($folders, $notes))->register($this->router, $guard);
        (new BulkController($this->pdo, $folders, $notes, $this->users))->register($this->router, $guard);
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
        return $this->auth->isSecure($request);
    }

    /** @return array{user: array<string, mixed>, session: array<string, mixed>}|Response */
    public function authenticate(Request $request): array|Response
    {
        return $this->auth->authenticate($request);
    }

    public function checkCsrf(Request $request, array $session): ?Response
    {
        return $this->auth->checkCsrf($request, $session);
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
        return SecurityHeaders::apply($response);
    }
}
