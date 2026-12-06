<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\App;
use Notebook\Request;
use Notebook\Response;
use Notebook\UserRepository;

/**
 * Base class for HTTP-level tests: builds an App against the test database and
 * offers helpers for users, logins and requests.
 */
abstract class AppTestCase extends DatabaseTestCase
{
    protected const REMOTE_IP = '203.0.113.5';

    protected function makeApp(): App
    {
        return new App($this->pdo, $GLOBALS['NOTEBOOK_TEST_DB_CONFIG']);
    }

    /** @param array<string, string> $overrides merged over the test config, e.g. ['trust_proxy' => '1'] */
    protected function makeAppWith(array $overrides): App
    {
        return new App($this->pdo, $overrides + $GLOBALS['NOTEBOOK_TEST_DB_CONFIG']);
    }

    /**
     * Builds a request with explicit cookies (name => value), headers and server vars.
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     * @param array<string, string> $server
     */
    protected function buildRequest(string $method, string $path, array $headers = [], string $body = '', array $cookies = [], array $server = []): Request
    {
        return new Request($method, $path, $headers, $body, [], $cookies, $this->server($server));
    }

    /** @return array<string, mixed> */
    protected function createUser(string $username, string $password): array
    {
        return (new UserRepository($this->pdo))->create($username, $password);
    }

    /**
     * Real login: GET the login page for a fresh session, then POST the form.
     * Returns the session cookie value after login (regenerated on success).
     */
    protected function login(App $app, string $username, string $password, bool $remember = false): string
    {
        [, $cookie, $csrf] = $this->loginPage($app, null);
        $fields = [
            'username' => $username,
            'password' => $password,
            'csrf_token' => $csrf,
        ];
        if ($remember) {
            $fields['remember'] = '1';
        }
        $response = $app->handle($this->postForm('/accounts/login/', $fields, $cookie));
        $this->assertSame(302, $response->status(), 'login helper expected a redirect');
        $newCookie = $this->cookieFrom($response);
        return $newCookie ?? $cookie;
    }

    /**
     * Submits the login form with a freshly fetched csrf token.
     * @param array<string, string> $server
     */
    protected function attemptLogin(App $app, ?string $cookie, string $username, string $password, ?string $next = null, array $server = []): Response
    {
        [, $cookie, $csrf] = $this->loginPage($app, $cookie);
        $fields = ['username' => $username, 'password' => $password, 'csrf_token' => $csrf];
        if ($next !== null) {
            $fields['next'] = $next;
        }
        return $app->handle($this->postForm('/accounts/login/', $fields, $cookie, $server));
    }

    /**
     * GETs the login page.
     * @return array{0: Response, 1: string, 2: string} response, session cookie, csrf token
     */
    protected function loginPage(App $app, ?string $cookie): array
    {
        $response = $app->handle($this->get('/accounts/login/', $cookie));
        $this->assertSame(200, $response->status(), 'login page should render');
        $cookie = $this->cookieFrom($response) ?? $cookie;
        $this->assertNotNull($cookie, 'login page should set a session cookie');
        return [$response, $cookie, $this->csrfFromHtml($response->body())];
    }

    protected function csrfFromHtml(string $html): string
    {
        $found = preg_match('/<input[^>]*name="csrf_token"[^>]*>/', $html, $input);
        $this->assertSame(1, $found, 'form must contain a csrf_token input');
        preg_match('/value="([^"]*)"/', $input[0], $value);
        return $value[1] ?? '';
    }

    /**
     * Parses the session cookie value from a Set-Cookie header, or null.
     * Accepts both the plain 'session' cookie (HTTP) and '__Host-session' (HTTPS).
     */
    protected function cookieFrom(Response $response): ?string
    {
        $header = $response->header('Set-Cookie');
        if ($header === null) {
            return null;
        }
        return preg_match('/(?:^|[;\s])(?:__Host-)?session=([0-9a-f]{64})(?:;|$)/', $header, $m) ? $m[1] : null;
    }

    /** @return array<string, mixed>|null the sessions row for a cookie value */
    protected function sessionRow(string $cookie): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sessions WHERE id = ?');
        $stmt->execute([hash('sha256', $cookie)]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    protected function csrfFor(string $cookie): string
    {
        $row = $this->sessionRow($cookie);
        $this->assertNotNull($row, 'no session row for cookie');
        return (string) $row['csrf_token'];
    }

    protected function expireSession(string $cookie, string $interval = '15 DAY'): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE sessions SET last_seen = NOW(6) - INTERVAL $interval WHERE id = ?"
        );
        $stmt->execute([hash('sha256', $cookie)]);
    }

    /** @param array<string, string> $server */
    protected function get(string $path, ?string $cookie = null, array $query = [], array $server = []): Request
    {
        return new Request('GET', $path, [], '', $query, $this->cookieArray($cookie), $this->server($server));
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, string> $server
     */
    protected function postForm(string $path, array $fields, ?string $cookie = null, array $server = []): Request
    {
        return new Request(
            'POST',
            $path,
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query($fields),
            [],
            $this->cookieArray($cookie),
            $this->server($server),
        );
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers extra headers, e.g. X-CSRF-Token
     */
    protected function postJson(string $path, array $data, ?string $cookie = null, ?string $csrf = null, array $headers = []): Request
    {
        return $this->jsonRequest('POST', $path, $data, $cookie, $csrf, $headers);
    }

    /** @param array<string, mixed> $data */
    protected function jsonRequest(string $method, string $path, array $data, ?string $cookie, ?string $csrf, array $headers = []): Request
    {
        $headers = ['Content-Type' => 'application/json'] + $headers;
        if ($csrf !== null) {
            $headers['X-CSRF-Token'] = $csrf;
        }
        return new Request($method, $path, $headers, (string) json_encode($data), [], $this->cookieArray($cookie), $this->server([]));
    }

    /** @return array<string, string> */
    protected function cookieArray(?string $cookie): array
    {
        return $cookie === null ? [] : ['session' => $cookie];
    }

    /**
     * @param array<string, string> $extra
     * @return array<string, string>
     */
    protected function server(array $extra): array
    {
        return $extra + ['REMOTE_ADDR' => self::REMOTE_IP];
    }
}
