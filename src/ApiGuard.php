<?php

declare(strict_types=1);

namespace Notebook;

/** The common wrapper of every JSON API route. */
final class ApiGuard
{
    public function __construct(private Auth $auth)
    {
    }

    /**
     * Authentication and CSRF first (401, 403), then the method check (405), then the handler.
     * ValidationFailed becomes 400 and NotFound becomes 404.
     *
     * @param array<string, callable> $methods HTTP method => handler(Request, int $ownerId, array $params): Response
     */
    public function route(array $methods): callable
    {
        return function (Request $request, array $params) use ($methods): Response {
            $auth = $this->auth->authenticate($request);
            if ($auth instanceof Response) {
                return $auth;
            }
            $handler = $methods[$request->method()] ?? null;
            if ($handler === null) {
                return Response::json(['error' => 'method not allowed'], 405)
                    ->withHeader('Allow', implode(', ', array_keys($methods)));
            }
            try {
                return $handler($request, (int) $auth['user']['id'], $params);
            } catch (ValidationFailed $error) {
                return Response::json(['error' => $error->getMessage()], 400);
            } catch (NotFound) {
                return Response::json(['error' => 'not found'], 404);
            }
        };
    }

    /**
     * The decoded JSON object of a request; an empty body counts as an empty object.
     *
     * @return array<string, mixed>
     * @throws ValidationFailed
     */
    public static function body(Request $request): array
    {
        if ($request->body() === '') {
            return [];
        }
        return $request->json() ?? throw new ValidationFailed('invalid JSON');
    }
}
