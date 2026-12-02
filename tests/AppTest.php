<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\App;
use Notebook\Request;
use Notebook\Response;
use Notebook\Router;
use RuntimeException;

final class AppTest extends DatabaseTestCase
{
    private function app(): App
    {
        return new App($this->pdo, $GLOBALS['NOTEBOOK_TEST_DB_CONFIG']);
    }

    public function testRouterAccessorReturnsRouter(): void
    {
        $this->assertInstanceOf(Router::class, $this->app()->router());
    }

    public function testEveryResponseCarriesSecurityHeaders(): void
    {
        $app = $this->app();
        $app->router()->add('GET', '/ok/', fn () => new Response(200, 'hi'));

        foreach ([
            new Request('GET', '/ok/'),
            new Request('GET', '/api/nope/'),
            new Request('GET', '/nonexistent'),
        ] as $request) {
            $response = $app->handle($request);

            $this->assertSame('DENY', $response->header('X-Frame-Options'), $request->path());
            $this->assertSame('nosniff', $response->header('X-Content-Type-Options'), $request->path());
            $this->assertSame('same-origin', $response->header('Referrer-Policy'), $request->path());

            $csp = (string) $response->header('Content-Security-Policy');
            $this->assertStringContainsString("script-src 'self'", $csp, $request->path());
            $this->assertStringContainsString("frame-ancestors 'none'", $csp, $request->path());
        }
    }

    public function testSecurityHeadersArePresentOn405Too(): void
    {
        $app = $this->app();
        $app->router()->add('GET', '/api/only-get/', fn () => Response::json([]));

        $response = $app->handle(new Request('POST', '/api/only-get/'));

        $this->assertSame(405, $response->status());
        $this->assertSame('DENY', $response->header('X-Frame-Options'));
    }

    public function testRoutedRequestReturnsHandlerResponse(): void
    {
        $app = $this->app();
        $app->router()->add('GET', '/api/ping/', fn () => Response::json(['pong' => true]));

        $response = $app->handle(new Request('GET', '/api/ping/'));

        $this->assertSame(200, $response->status());
        $this->assertSame(['pong' => true], $response->decoded());
    }

    public function testUnknownApiPathReturnsJson404(): void
    {
        $response = $this->app()->handle(new Request('GET', '/api/does-not-exist/'));

        $this->assertSame(404, $response->status());
        $this->assertStringStartsWith('application/json', (string) $response->header('Content-Type'));
        $this->assertSame(['error' => 'not found'], $response->decoded());
    }

    public function testUnknownApiPathWithPostAlsoReturnsJson404(): void
    {
        $response = $this->app()->handle(new Request('POST', '/api/does-not-exist/', [], '{}'));

        $this->assertSame(404, $response->status());
        $this->assertSame(['error' => 'not found'], $response->decoded());
    }

    public function testWrongMethodOnApiPathReturnsJson405(): void
    {
        $app = $this->app();
        $app->router()->add('GET', '/api/items/', fn () => Response::json([]));

        $response = $app->handle(new Request('DELETE', '/api/items/'));

        $this->assertSame(405, $response->status());
        $this->assertStringStartsWith('application/json', (string) $response->header('Content-Type'));
        $this->assertSame(['error' => 'method not allowed'], $response->decoded());
        $this->assertNotNull($response->header('Allow'));
    }

    public function testNonApiUnknownPathReturns404(): void
    {
        $response = $this->app()->handle(new Request('GET', '/nonexistent'));

        $this->assertSame(404, $response->status());
    }

    public function testUncaughtExceptionBecomesGeneric500JsonWithoutLeakingDetails(): void
    {
        $app = $this->app();
        $app->router()->add('GET', '/api/boom/', function (): Response {
            throw new RuntimeException('SECRET-DB-PASSWORD leaked in message');
        });

        $response = $app->handle(new Request('GET', '/api/boom/'));

        $this->assertSame(500, $response->status());
        $this->assertStringStartsWith('application/json', (string) $response->header('Content-Type'));
        $this->assertSame(['error' => 'internal error'], $response->decoded());
        $this->assertStringNotContainsString('SECRET-DB-PASSWORD', $response->body());
        $this->assertStringNotContainsString('RuntimeException', $response->body());
        $this->assertStringNotContainsString('.php', $response->body());
        $this->assertStringNotContainsString('#0', $response->body());
    }

    public function testUncaughtExceptionKeepsSecurityHeaders(): void
    {
        $app = $this->app();
        $app->router()->add('GET', '/api/boom/', function (): Response {
            throw new RuntimeException('boom');
        });

        $response = $app->handle(new Request('GET', '/api/boom/'));

        $this->assertSame('DENY', $response->header('X-Frame-Options'));
        $this->assertSame('nosniff', $response->header('X-Content-Type-Options'));
    }

    public function testUncaughtExceptionOnNonApiPathIsA500WithoutDetails(): void
    {
        $app = $this->app();
        $app->router()->add('GET', '/boom/', function (): Response {
            throw new RuntimeException('SECRET-DETAIL');
        });

        $response = $app->handle(new Request('GET', '/boom/'));

        $this->assertSame(500, $response->status());
        $this->assertStringNotContainsString('SECRET-DETAIL', $response->body());
    }
}
