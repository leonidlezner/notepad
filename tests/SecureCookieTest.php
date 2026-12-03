<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\App;
use Notebook\Request;
use Notebook\Response;

/**
 * Over a secure request the session cookie is named __Host-session (Secure, Path=/, no Domain) and only that
 * name authenticates. Secure means HTTPS=on, or X-Forwarded-Proto: https when trust_proxy is '1'.
 */
final class SecureCookieTest extends AppTestCase
{
    private const HOST = '__Host-session';
    private const HTTPS = ['HTTPS' => 'on'];
    private const SET_COOKIE = '/^__Host-session=[0-9a-f]{64}; Path=\/; HttpOnly; SameSite=Lax; Secure$/';
    private const FORM = ['Content-Type' => 'application/x-www-form-urlencoded'];

    /** Sends one request with an explicit cookie name and value (null = no cookie). */
    private function send(App $app, string $method, string $path, ?string $name, ?string $value, array $server, array $headers = [], array $fields = []): Response
    {
        $cookies = $name === null || $value === null ? [] : [$name => $value];
        $body = $fields === [] ? '' : http_build_query($fields);
        return $app->handle($this->buildRequest($method, $path, $headers + ($fields === [] ? [] : self::FORM), $body, $cookies, $server));
    }

    /**
     * Logs alice in over the given transport. The cookie name is whatever the app sets on the login page.
     * @return array{0: string, 1: string, 2: Response} cookie name, cookie value, login response
     */
    private function loginOver(App $app, array $server, array $headers = []): array
    {
        $page = $this->send($app, 'GET', '/accounts/login/', null, null, $server, $headers);
        $setCookie = (string) $page->header('Set-Cookie');
        preg_match('/^([^=]+)=/', $setCookie, $m);
        $name = $m[1];
        $value = $this->cookieFrom($page);
        $this->assertNotNull($value, 'login page must set a session cookie');
        $csrf = $this->csrfFromHtml($page->body());
        $response = $this->send($app, 'POST', '/accounts/login/', $name, $value, $server, $headers, [
            'username' => 'alice',
            'password' => 'secret-pass',
            'csrf_token' => $csrf,
        ]);
        $this->assertSame(302, $response->status(), 'login should succeed');
        return [$name, (string) $this->cookieFrom($response), $response];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->createUser('alice', 'secret-pass');
    }

    public function testSecureLoginPageSetsHostCookie(): void
    {
        $response = $this->makeApp()->handle($this->buildRequest('GET', '/accounts/login/', [], '', [], self::HTTPS));

        $this->assertMatchesRegularExpression(self::SET_COOKIE, (string) $response->header('Set-Cookie'));
        $this->assertStringNotContainsString('Domain', (string) $response->header('Set-Cookie'));
    }

    public function testSecureLoginSetsHostCookieAndHostCookieAuthenticatesApi(): void
    {
        $app = $this->makeApp();
        [$name, $value, $login] = $this->loginOver($app, self::HTTPS);

        $this->assertSame(self::HOST, $name);
        $this->assertMatchesRegularExpression(self::SET_COOKIE, (string) $login->header('Set-Cookie'));
        $this->assertSame(200, $this->send($app, 'GET', '/api/tree/', self::HOST, $value, self::HTTPS)->status());
        $this->assertSame(200, $this->send($app, 'GET', '/', self::HOST, $value, self::HTTPS)->status());
    }

    public function testPlainSessionCookieDoesNotAuthenticateOverHttps(): void
    {
        $app = $this->makeApp();
        [, $value] = $this->loginOver($app, self::HTTPS);

        $this->assertSame(401, $this->send($app, 'GET', '/api/tree/', 'session', $value, self::HTTPS)->status());
        $this->assertSame(302, $this->send($app, 'GET', '/', 'session', $value, self::HTTPS)->status());
    }

    public function testSecureLogoutClearsHostCookie(): void
    {
        $app = $this->makeApp();
        [, $value] = $this->loginOver($app, self::HTTPS);
        $csrf = $this->csrfFor($value);

        $response = $this->send($app, 'POST', '/accounts/logout/', self::HOST, $value, self::HTTPS, [], ['csrf_token' => $csrf]);

        $this->assertSame(302, $response->status());
        $this->assertSame(
            '__Host-session=; Path=/; HttpOnly; SameSite=Lax; Max-Age=0; Secure',
            $response->header('Set-Cookie'),
        );
        $this->assertNull($this->sessionRow($value));
    }

    public function testTrustedProxyForwardedHttpsMakesCookieHostAndSecure(): void
    {
        $app = $this->makeAppWith(['trust_proxy' => '1']);
        $headers = ['X-Forwarded-Proto' => 'https'];
        [$name, $value, $login] = $this->loginOver($app, [], $headers);

        $this->assertSame(self::HOST, $name);
        $this->assertMatchesRegularExpression(self::SET_COOKIE, (string) $login->header('Set-Cookie'));
        $this->assertSame(200, $this->send($app, 'GET', '/api/tree/', self::HOST, $value, [], $headers)->status());
        $this->assertSame(401, $this->send($app, 'GET', '/api/tree/', 'session', $value, [], $headers)->status());
    }

    public function testTrustedProxyForwardedHttpsLogoutClearsHostCookie(): void
    {
        $app = $this->makeAppWith(['trust_proxy' => '1']);
        $headers = ['X-Forwarded-Proto' => 'https'];
        [, $value] = $this->loginOver($app, [], $headers);

        $response = $this->send($app, 'POST', '/accounts/logout/', self::HOST, $value, [], $headers, ['csrf_token' => $this->csrfFor($value)]);

        $this->assertSame('__Host-session=; Path=/; HttpOnly; SameSite=Lax; Max-Age=0; Secure', $response->header('Set-Cookie'));
    }

    public function testUntrustedProxyForwardedHttpsDoesNotMakeCookieSecure(): void
    {
        $app = $this->makeApp();
        $page = $this->send($app, 'GET', '/accounts/login/', null, null, [], ['X-Forwarded-Proto' => 'https']);

        $setCookie = (string) $page->header('Set-Cookie');
        $this->assertMatchesRegularExpression('/^session=[0-9a-f]{64}; Path=\/; HttpOnly; SameSite=Lax$/', $setCookie);
    }

    public function testUntrustedProxyForwardedHttpsDoesNotAcceptHostCookie(): void
    {
        $app = $this->makeApp();
        [, $value] = $this->loginOver($app, self::HTTPS);

        $response = $this->send($app, 'GET', '/api/tree/', self::HOST, $value, [], ['X-Forwarded-Proto' => 'https']);

        $this->assertSame(401, $response->status());
    }

    public function testHostCookieIsNotAcceptedOverPlainHttp(): void
    {
        $app = $this->makeApp();
        [, $value] = $this->loginOver($app, []);

        $this->assertSame(401, $this->send($app, 'GET', '/api/tree/', self::HOST, $value, [])->status());
        $this->assertSame(302, $this->send($app, 'GET', '/', self::HOST, $value, [])->status());
    }

    public function testPlainHttpCookieIsNotSecure(): void
    {
        $app = $this->makeApp();
        $response = $app->handle($this->get('/accounts/login/'));

        $this->assertMatchesRegularExpression('/^session=[0-9a-f]{64}; Path=\/; HttpOnly; SameSite=Lax$/', (string) $response->header('Set-Cookie'));
    }
}
