<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Response;
use Notebook\SecurityHeaders;
use PHPUnit\Framework\TestCase;

final class SecurityHeadersTest extends TestCase
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
        . "connect-src 'self' https://libraries.excalidraw.com; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'";

    public function testAddsTheFourSecurityHeaders(): void
    {
        $response = SecurityHeaders::apply(new Response(200, 'ok'));

        $this->assertSame('DENY', $response->header('X-Frame-Options'));
        $this->assertSame('nosniff', $response->header('X-Content-Type-Options'));
        $this->assertSame('same-origin', $response->header('Referrer-Policy'));
        $this->assertSame(self::CSP, $response->header('Content-Security-Policy'));
    }

    public function testCspRestrictsScriptsToSelfAndForbidsFraming(): void
    {
        $csp = SecurityHeaders::apply(new Response(200))->header('Content-Security-Policy');

        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
    }

    public function testAddsNoHeadersBeyondTheFour(): void
    {
        $response = SecurityHeaders::apply(new Response(200, 'ok', ['Content-Type' => 'application/json']));

        $this->assertSame(
            ['Content-Type', 'X-Frame-Options', 'X-Content-Type-Options', 'Referrer-Policy', 'Content-Security-Policy'],
            array_keys($response->headers()),
        );
    }

    public function testKeepsStatusBodyAndExistingHeaders(): void
    {
        $response = SecurityHeaders::apply(new Response(404, 'Not found', ['Content-Type' => 'text/plain; charset=utf-8', 'Allow' => 'GET']));

        $this->assertSame(404, $response->status());
        $this->assertSame('Not found', $response->body());
        $this->assertSame('text/plain; charset=utf-8', $response->header('Content-Type'));
        $this->assertSame('GET', $response->header('Allow'));
    }

    public function testDoesNotModifyTheOriginalResponse(): void
    {
        $original = new Response(200, 'ok');

        SecurityHeaders::apply($original);

        $this->assertNull($original->header('X-Frame-Options'));
    }
}
