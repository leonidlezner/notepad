<?php

declare(strict_types=1);

namespace Notebook;

use Notebook\LinkPreview\ImageRepository;
use Notebook\LinkPreview\PageFetcher;
use PDO;
use Throwable;

final class App
{
    /** Matches post_max_size: PHP silently drops bigger bodies, so they are refused up front. */
    private const MAX_BODY_BYTES = 2 * 1024 * 1024;

    private Router $router;

    /**
     * @param array<string, string> $config
     */
    public function __construct(private PDO $pdo, private array $config, private ?PageFetcher $pageFetcher = null)
    {
        $this->router = new Router();
        $this->sessions = new Sessions($pdo);
        $this->users = new UserRepository($pdo);
        $this->trustProxy = ($config['trust_proxy'] ?? '0') === '1';
        $this->auth = new Auth($this->sessions, $this->users, $this->trustProxy);
        $this->registerRoutes();
    }

    private Sessions $sessions;
    private UserRepository $users;
    private Auth $auth;
    private bool $trustProxy;

    private function registerRoutes(): void
    {
        $auth = new AuthController($this);
        $this->router->add('GET', '/accounts/login/', $auth->showLogin(...));
        $this->router->add('POST', '/accounts/login/', $auth->login(...));
        $this->router->add('POST', '/accounts/logout/', $auth->logout(...));
        $page = new PageController($this->sessions, $this->users, $this->trustProxy);
        $this->router->add('GET', '/', $page->index(...));
        $this->router->add('*', '/notes/{id}/', function (Request $request) use ($page): Response {
            if ($request->method() === 'GET') {
                return $page->index($request);
            }
            $auth = $this->auth->authenticate($request);
            return $auth instanceof Response ? $auth : Response::json(['error' => 'method not allowed'], 405)->withHeader('Allow', 'GET');
        });
        $this->registerApi();
    }

    private function registerApi(): void
    {
        $guard = new ApiGuard($this->auth);
        $folders = new FolderRepository($this->pdo);
        $notes = new NoteRepository($this->pdo);
        (new TreeController($folders, $notes))->register($this->router, $guard);
        $trash = new TrashService($folders, $notes, $this->users, $this->pdo);
        (new FolderController($folders, $notes, $this->users, $trash))->register($this->router, $guard);
        (new NoteController($this->pdo, $folders, $notes, $this->users, $trash))->register($this->router, $guard);
        (new LibraryController(new LibraryRepository($this->pdo)))->register($this->router, $guard);
        (new BinController($folders, $notes, $trash))->register($this->router, $guard);
        (new LinkPreviewController($this->pageFetcher ?? PageFetcher::live(), new LinkPreviewLimiter($this->pdo), new ImageRepository($this->pdo)))->register($this->router, $guard);
        (new BulkController($folders, $notes, $this->users, $trash))->register($this->router, $guard);
    }

    public function sessions(): Sessions
    {
        return $this->sessions;
    }

    public function users(): UserRepository
    {
        return $this->users;
    }

    /** Whether X-Forwarded-* headers from a reverse proxy are believed (the TRUST_PROXY setting). */
    public function trustProxy(): bool
    {
        return $this->trustProxy;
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

    /**
     * @param array<string, mixed> $session
     */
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
            if ((int) $request->header('Content-Length') > self::MAX_BODY_BYTES) {
                return $this->finish($request, str_starts_with($request->path(), '/api/')
                    ? Response::json(['error' => 'request too large'], 413)
                    : new Response(413, 'Request too large', ['Content-Type' => 'text/plain; charset=utf-8']));
            }
            $response = $this->router->dispatch($request);
            if ($response->status() === 404 && !str_starts_with($request->path(), '/api/')) {
                $response = new Response(404, 'Not found', ['Content-Type' => 'text/plain; charset=utf-8']);
            }
        } catch (Throwable $error) {
            error_log((string) $error);
            $response = Response::json(['error' => 'internal error'], 500);
        }
        return $this->finish($request, $response);
    }

    /** Headers every response gets: nothing from the app is cacheable, plus the security headers (and HSTS over HTTPS). */
    private function finish(Request $request, Response $response): Response
    {
        if ($response->header('Cache-Control') === null) {
            $response = $response->withHeader('Cache-Control', 'no-store');
        }
        return SecurityHeaders::apply($response, $request->isSecure($this->trustProxy));
    }
}
