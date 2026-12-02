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
