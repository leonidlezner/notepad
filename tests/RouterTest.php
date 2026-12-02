<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Request;
use Notebook\Response;
use Notebook\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private const UUID = '11111111-aaaa-4bbb-8ccc-ddddeeeeffff';

    private function ok(): callable
    {
        return static fn (Request $r, array $params): Response => Response::json(['params' => $params]);
    }

    public function testMatchingRouteCallsHandlerWithRequestAndParams(): void
    {
        $router = new Router();
        $received = null;
        $router->add('GET', '/api/notes/{id}/', function (Request $r, array $params) use (&$received): Response {
            $received = ['request' => $r, 'params' => $params];
            return Response::json(['ok' => true]);
        });

        $request = new Request('GET', '/api/notes/' . self::UUID . '/');
        $response = $router->dispatch($request);

        $this->assertSame(200, $response->status());
        $this->assertSame(['id' => self::UUID], $received['params']);
        $this->assertSame($request, $received['request']);
    }

    public function testHandlerResponseIsReturnedUnchanged(): void
    {
        $router = new Router();
        $router->add('POST', '/api/things/', fn () => new Response(201, 'made', ['X-Thing' => '1']));

        $response = $router->dispatch(new Request('POST', '/api/things/'));

        $this->assertSame(201, $response->status());
        $this->assertSame('made', $response->body());
        $this->assertSame('1', $response->header('X-Thing'));
    }

    public function testIdPlaceholderAcceptsUpperAndLowerCaseUuid(): void
    {
        $router = new Router();
        $router->add('GET', '/api/notes/{id}/', $this->ok());

        $upper = $router->dispatch(new Request('GET', '/api/notes/' . strtoupper(self::UUID) . '/'));
        $lower = $router->dispatch(new Request('GET', '/api/notes/' . strtolower(self::UUID) . '/'));

        $this->assertSame(200, $upper->status());
        $this->assertSame(200, $lower->status());
    }

    public function testIdPlaceholderRejectsNonUuidWith404(): void
    {
        $router = new Router();
        $router->add('GET', '/api/notes/{id}/', $this->ok());

        foreach (['abc', 'not-a-uuid', '11111111-aaaa-4bbb-8ccc-ddddeeeefff', '11111111-aaaa-4bbb-8ccc-ddddeeeeffffz', '../etc/passwd'] as $bad) {
            $response = $router->dispatch(new Request('GET', '/api/notes/' . $bad . '/'));
            $this->assertSame(404, $response->status(), "id '$bad' should not match");
        }
    }

    public function testUnknownPathReturns404JsonError(): void
    {
        $router = new Router();
        $router->add('GET', '/api/notes/', $this->ok());

        $response = $router->dispatch(new Request('GET', '/api/nope/'));

        $this->assertSame(404, $response->status());
        $this->assertStringStartsWith('application/json', (string) $response->header('Content-Type'));
        $this->assertSame(['error' => 'not found'], $response->decoded());
    }

    public function testKnownPathWithOtherMethodReturns405WithAllowHeader(): void
    {
        $router = new Router();
        $router->add('GET', '/api/notes/{id}/', $this->ok());
        $router->add('PUT', '/api/notes/{id}/', $this->ok());
        $router->add('DELETE', '/api/notes/{id}/', $this->ok());

        $response = $router->dispatch(new Request('PATCH', '/api/notes/' . self::UUID . '/'));

        $this->assertSame(405, $response->status());
        $this->assertSame(['error' => 'method not allowed'], $response->decoded());

        $allow = array_map('trim', explode(',', (string) $response->header('Allow')));
        $this->assertEqualsCanonicalizing(['GET', 'PUT', 'DELETE'], $allow);
    }

    public function testMethodMatchingIsExact(): void
    {
        $router = new Router();
        $router->add('GET', '/api/notes/', $this->ok());

        $this->assertSame(405, $router->dispatch(new Request('POST', '/api/notes/'))->status());
    }

    public function testTrailingSlashPatternsAreExactWithoutRedirect(): void
    {
        $router = new Router();
        $router->add('GET', '/api/notes/', $this->ok());

        $response = $router->dispatch(new Request('GET', '/api/notes'));

        $this->assertSame(404, $response->status());
        $this->assertNull($response->header('Location'));
    }

    public function testPatternWithoutTrailingSlashDoesNotMatchSlashedPath(): void
    {
        $router = new Router();
        $router->add('GET', '/api/notes', $this->ok());

        $this->assertSame(404, $router->dispatch(new Request('GET', '/api/notes/'))->status());
        $this->assertSame(200, $router->dispatch(new Request('GET', '/api/notes'))->status());
    }

    public function testFirstMatchingRouteWins(): void
    {
        $router = new Router();
        $router->add('GET', '/api/notes/search/', fn () => new Response(200, 'search'));
        $router->add('GET', '/api/notes/{id}/', fn () => new Response(200, 'by-id'));

        $this->assertSame('search', $router->dispatch(new Request('GET', '/api/notes/search/'))->body());
    }
}
