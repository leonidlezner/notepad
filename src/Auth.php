<?php

declare(strict_types=1);

namespace Notebook;

/** Session authentication and CSRF protection. */
final class Auth
{
    public function __construct(private Sessions $sessions, private UserRepository $users, private bool $trustProxy = false)
    {
    }

    public function isSecure(Request $request): bool
    {
        return $request->isSecure($this->trustProxy);
    }

    /**
     * A logged-in session (else 401), then a CSRF check for unsafe methods (else 403).
     *
     * @return array{user: array<string, mixed>, session: array<string, mixed>}|Response
     */
    public function authenticate(Request $request): array|Response
    {
        $session = $this->sessions->find($request->sessionCookie($this->trustProxy));
        $user = $session !== null && $session['user_id'] !== null ? $this->users->find((int) $session['user_id']) : null;
        if ($session === null || $user === null) {
            return Response::json(['error' => 'authentication required'], 401);
        }
        return $this->checkCsrf($request, $session) ?? ['user' => $user, 'session' => $session];
    }

    /**
     * Returns null when the request is safe or carries the right token, else a 403 response.
     *
     * @param array<string, mixed> $session
     */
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
}
