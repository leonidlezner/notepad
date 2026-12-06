<?php

declare(strict_types=1);

namespace Notebook;

final class Request
{
    /** @var array<string, string> */
    private array $headers = [];

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $query
     * @param array<string, string> $cookies
     * @param array<string, mixed> $server
     */
    public function __construct(
        private string $method,
        private string $path,
        array $headers = [],
        private string $body = '',
        private array $query = [],
        private array $cookies = [],
        private array $server = [],
    ) {
        foreach ($headers as $name => $value) {
            $this->headers[strtolower($name)] = (string) $value;
        }
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[str_replace('_', '-', substr($key, 5))] = (string) $value;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $headers[str_replace('_', '-', $key)] = (string) $value;
            }
        }
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            $path === '' ? '/' : $path,
            $headers,
            (string) file_get_contents('php://input'),
            $_GET,
            $_COOKIE,
            $_SERVER,
        );
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function body(): string
    {
        return $this->body;
    }

    /** @return array<string, mixed>|null */
    public function json(): ?array
    {
        if ($this->body === '') {
            return null;
        }
        try {
            $data = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            return null;
        }
        return $data;
    }

    /** @return array<string, string> fields of an application/x-www-form-urlencoded body */
    public function form(): array
    {
        parse_str($this->body, $fields);
        $strings = [];
        foreach ($fields as $name => $value) {
            if (is_string($value)) {
                $strings[(string) $name] = $value;
            }
        }
        return $strings;
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    /** True for HTTPS, also behind a trusted proxy that says so in X-Forwarded-Proto (its last value counts). */
    public function isSecure(bool $trustProxy = false): bool
    {
        if (strtolower((string) ($this->server['HTTPS'] ?? '')) === 'on') {
            return true;
        }
        if (!$trustProxy) {
            return false;
        }
        $values = explode(',', (string) $this->header('X-Forwarded-Proto'));
        return strtolower(trim((string) end($values))) === 'https';
    }

    /** The client address: REMOTE_ADDR, or the last X-Forwarded-For entry (added by the trusted proxy). */
    public function clientIp(bool $trustProxy = false): string
    {
        $remote = (string) ($this->server['REMOTE_ADDR'] ?? '');
        if (!$trustProxy || $this->header('X-Forwarded-For') === null) {
            return $remote;
        }
        $entries = explode(',', (string) $this->header('X-Forwarded-For'));
        $last = trim((string) end($entries));
        return filter_var($last, FILTER_VALIDATE_IP) !== false ? $last : $remote;
    }

    /** The session cookie of this request: `__Host-session` over HTTPS, `session` otherwise. */
    public function sessionCookie(bool $trustProxy = false): ?string
    {
        return $this->cookie($this->isSecure($trustProxy) ? Sessions::HOST_COOKIE : Sessions::COOKIE);
    }

    /** @return array<string, mixed> */
    public function query(): array
    {
        return $this->query;
    }

    /** @return array<string, string> */
    public function cookies(): array
    {
        return $this->cookies;
    }

    /** @return array<string, mixed> */
    public function server(): array
    {
        return $this->server;
    }
}
