<?php

declare(strict_types=1);

namespace Notebook;

final class Router
{
    private const UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    /** @var list<array{string, string, callable}> */
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler): void
    {
        // preg_quote escapes the braces, so the placeholders are matched in their escaped form.
        $regex = preg_replace_callback(
            '/\\\\\{(\w+)\\\\\}/',
            fn (array $m): string => '(?P<' . $m[1] . '>' . self::UUID . ')',
            preg_quote($pattern, '#'),
        );
        $this->routes[] = [strtoupper($method), '#^' . $regex . '$#', $handler];
    }

    public function dispatch(Request $request): Response
    {
        $allowed = [];
        foreach ($this->routes as [$method, $regex, $handler]) {
            if (!preg_match($regex, $request->path(), $matches)) {
                continue;
            }
            if ($method !== '*' && $method !== $request->method()) {
                $allowed[] = $method;
                continue;
            }
            $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
            return $handler($request, $params);
        }
        if ($allowed) {
            return Response::json(['error' => 'method not allowed'], 405)
                ->withHeader('Allow', implode(', ', array_values(array_unique($allowed))));
        }
        return Response::json(['error' => 'not found'], 404);
    }
}
