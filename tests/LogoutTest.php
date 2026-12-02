<?php

declare(strict_types=1);

namespace Notebook\Tests;

final class LogoutTest extends AppTestCase
{
    public function testLogoutWithCsrfFieldDeletesSessionAndClearsCookie(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->login($app, 'alice', 'secret-pass');

        $response = $app->handle($this->postForm('/accounts/logout/', [
            'csrf_token' => $this->csrfFor($cookie),
        ], $cookie));

        $this->assertSame(302, $response->status());
        $this->assertSame('/accounts/login/', $response->header('Location'));
        $setCookie = (string) $response->header('Set-Cookie');
        $this->assertStringContainsString('session=', $setCookie);
        $this->assertStringContainsString('Max-Age=0', $setCookie);
        $this->assertNull($this->sessionRow($cookie));
    }

    public function testLogoutAcceptsCsrfHeader(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->login($app, 'alice', 'secret-pass');

        $request = new \Notebook\Request(
            'POST',
            '/accounts/logout/',
            ['X-CSRF-Token' => $this->csrfFor($cookie)],
            '',
            [],
            ['session' => $cookie],
            ['REMOTE_ADDR' => self::REMOTE_IP],
        );
        $response = $app->handle($request);

        $this->assertSame(302, $response->status());
        $this->assertNull($this->sessionRow($cookie));
    }

    public function testLogoutWithoutCsrfIsForbiddenAndKeepsSession(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->login($app, 'alice', 'secret-pass');

        $response = $app->handle($this->postForm('/accounts/logout/', [], $cookie));

        $this->assertSame(403, $response->status());
        $this->assertNotNull($this->sessionRow($cookie));
    }

    public function testLogoutWithWrongCsrfIsForbiddenAndKeepsSession(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->login($app, 'alice', 'secret-pass');

        $response = $app->handle($this->postForm('/accounts/logout/', [
            'csrf_token' => str_repeat('0', 64),
        ], $cookie));

        $this->assertSame(403, $response->status());
        $this->assertNotNull($this->sessionRow($cookie));
    }

    public function testGetLogoutIsNotAllowed(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->login($app, 'alice', 'secret-pass');

        $response = $app->handle($this->get('/accounts/logout/', $cookie));

        $this->assertSame(405, $response->status());
        $this->assertStringContainsString('POST', (string) $response->header('Allow'));
        $this->assertNotNull($this->sessionRow($cookie), 'GET must not log out');
    }
}
