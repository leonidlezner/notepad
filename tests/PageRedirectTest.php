<?php

declare(strict_types=1);

namespace Notebook\Tests;

final class PageRedirectTest extends AppTestCase
{
    public function testRootWithoutSessionRedirectsToLogin(): void
    {
        $response = $this->makeApp()->handle($this->get('/'));

        $this->assertSame(302, $response->status());
        $this->assertSame('/accounts/login/?next=/', $response->header('Location'));
    }

    public function testRootWithUnknownCookieRedirectsToLogin(): void
    {
        $response = $this->makeApp()->handle($this->get('/', str_repeat('d', 64)));

        $this->assertSame(302, $response->status());
        $this->assertSame('/accounts/login/?next=/', $response->header('Location'));
    }

    public function testRootWithLoggedInSessionIsNotRedirectedToLogin(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->login($app, 'alice', 'secret-pass');

        $response = $app->handle($this->get('/', $cookie));

        $this->assertSame(200, $response->status());
        $this->assertNull($response->header('Location'));
    }
}
