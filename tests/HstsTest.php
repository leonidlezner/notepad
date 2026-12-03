<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Response;
use Notebook\SecurityHeaders;

/** Strict-Transport-Security is sent on every response to a secure request and on none to a plain HTTP one. */
final class HstsTest extends AppTestCase
{
    private const HSTS = 'max-age=31536000; includeSubDomains';

    public function testHelperAddsHstsOnlyWhenSecure(): void
    {
        $this->assertSame(self::HSTS, SecurityHeaders::apply(new Response(200), true)->header('Strict-Transport-Security'));
        $this->assertNull(SecurityHeaders::apply(new Response(200))->header('Strict-Transport-Security'));
    }

    public function testSecureLoginPageHasHsts(): void
    {
        $response = $this->makeApp()->handle($this->get('/accounts/login/', null, [], ['HTTPS' => 'on']));

        $this->assertSame(200, $response->status());
        $this->assertSame(self::HSTS, $response->header('Strict-Transport-Security'));
    }

    public function testSecureRedirectHasHsts(): void
    {
        $response = $this->makeApp()->handle($this->get('/', null, [], ['HTTPS' => 'on']));

        $this->assertSame(302, $response->status());
        $this->assertSame(self::HSTS, $response->header('Strict-Transport-Security'));
    }

    public function testSecureNotFoundHasHsts(): void
    {
        $response = $this->makeApp()->handle($this->get('/no-such-page/', null, [], ['HTTPS' => 'on']));

        $this->assertSame(404, $response->status());
        $this->assertSame(self::HSTS, $response->header('Strict-Transport-Security'));
    }

    public function testSecureApiUnauthorizedHasHsts(): void
    {
        $response = $this->makeApp()->handle($this->get('/api/tree/', null, [], ['HTTPS' => 'on']));

        $this->assertSame(401, $response->status());
        $this->assertSame(self::HSTS, $response->header('Strict-Transport-Security'));
    }

    public function testSecureServerErrorHasHsts(): void
    {
        $app = $this->makeApp();
        $app->router()->add('GET', '/boom/', fn () => throw new \RuntimeException('boom'));

        $response = $app->handle($this->get('/boom/', null, [], ['HTTPS' => 'on']));

        $this->assertSame(500, $response->status());
        $this->assertSame(self::HSTS, $response->header('Strict-Transport-Security'));
    }

    public function testForwardedHttpsWithTrustedProxyHasHsts(): void
    {
        $app = $this->makeAppWith(['trust_proxy' => '1']);

        $response = $app->handle($this->buildRequest('GET', '/accounts/login/', ['X-Forwarded-Proto' => 'https']));

        $this->assertSame(self::HSTS, $response->header('Strict-Transport-Security'));
    }

    public function testPlainHttpHasNoHsts(): void
    {
        $app = $this->makeApp();

        $this->assertNull($app->handle($this->get('/accounts/login/'))->header('Strict-Transport-Security'));
        $this->assertNull($app->handle($this->get('/no-such-page/'))->header('Strict-Transport-Security'));
        $this->assertNull($app->handle($this->get('/api/tree/'))->header('Strict-Transport-Security'));
    }

    public function testForwardedHttpsIgnoredWithoutTrustedProxy(): void
    {
        $response = $this->makeApp()->handle($this->buildRequest('GET', '/accounts/login/', ['X-Forwarded-Proto' => 'https']));

        $this->assertNull($response->header('Strict-Transport-Security'));
    }
}
