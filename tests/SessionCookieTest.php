<?php

declare(strict_types=1);

namespace Notebook\Tests;

final class SessionCookieTest extends AppTestCase
{
    public function testLoginPageSetsSessionCookieWithFlags(): void
    {
        $response = $this->makeApp()->handle($this->get('/accounts/login/'));

        $header = (string) $response->header('Set-Cookie');
        $this->assertMatchesRegularExpression('/^session=[0-9a-f]{64};/', $header);
        $this->assertStringContainsString('HttpOnly', $header);
        $this->assertStringContainsString('SameSite=Lax', $header);
        $this->assertStringContainsString('Path=/', $header);
        $this->assertStringNotContainsString('Secure', $header);
    }

    public function testCookieIsSecureWhenServerIsHttps(): void
    {
        $response = $this->makeApp()->handle($this->get('/accounts/login/', null, [], ['HTTPS' => 'on']));

        $this->assertStringContainsString('Secure', (string) $response->header('Set-Cookie'));
    }

    public function testSessionRowIsKeyedBySha256OfCookie(): void
    {
        $response = $this->makeApp()->handle($this->get('/accounts/login/'));
        $cookie = $this->cookieFrom($response);

        $this->assertNotNull($cookie);
        $row = $this->sessionRow($cookie);
        $this->assertNotNull($row, 'session row must be keyed by sha256 of the cookie value');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $row['csrf_token']);
        $this->assertNull($row['user_id']);
    }

    public function testUnknownCookieGetsNewSession(): void
    {
        $unknown = str_repeat('f', 64);

        $response = $this->makeApp()->handle($this->get('/accounts/login/', $unknown));

        $cookie = $this->cookieFrom($response);
        $this->assertNotNull($cookie);
        $this->assertNotSame($unknown, $cookie);
    }

    public function testExpiredSessionIsTreatedAsMissing(): void
    {
        $app = $this->makeApp();
        $cookie = $this->cookieFrom($app->handle($this->get('/accounts/login/')));
        $this->assertNotNull($cookie);
        $this->expireSession($cookie, '15 DAY');

        $response = $app->handle($this->get('/accounts/login/', $cookie));

        $newCookie = $this->cookieFrom($response);
        $this->assertNotNull($newCookie);
        $this->assertNotSame($cookie, $newCookie);
    }

    public function testSessionWithinFourteenDaysIsStillValid(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->login($app, 'alice', 'secret-pass');
        $this->expireSession($cookie, '13 DAY');

        $response = $app->handle($this->get('/', $cookie));

        $this->assertSame(200, $response->status());
    }
}
