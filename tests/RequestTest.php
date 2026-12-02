<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Request;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    public function testExposesMethodPathAndBody(): void
    {
        $request = new Request('POST', '/api/notes/', [], '{"title":"x"}');

        $this->assertSame('POST', $request->method());
        $this->assertSame('/api/notes/', $request->path());
        $this->assertSame('{"title":"x"}', $request->body());
    }

    public function testHeaderLookupIsCaseInsensitive(): void
    {
        $request = new Request('GET', '/', ['Content-Type' => 'application/json', 'X-Custom' => 'yes']);

        $this->assertSame('application/json', $request->header('content-type'));
        $this->assertSame('application/json', $request->header('CONTENT-TYPE'));
        $this->assertSame('yes', $request->header('x-custom'));
    }

    public function testMissingHeaderReturnsNull(): void
    {
        $request = new Request('GET', '/');

        $this->assertNull($request->header('X-Missing'));
    }

    public function testBodyDefaultsToEmptyString(): void
    {
        $this->assertSame('', (new Request('GET', '/'))->body());
    }

    public function testJsonDecodesObjectBody(): void
    {
        $request = new Request('POST', '/', [], '{"username":"alice","n":3}');

        $this->assertSame(['username' => 'alice', 'n' => 3], $request->json());
    }

    public function testJsonReturnsNullForInvalidJson(): void
    {
        $this->assertNull((new Request('POST', '/', [], '{"username":'))->json());
    }

    public function testJsonReturnsNullForEmptyBody(): void
    {
        $this->assertNull((new Request('POST', '/', [], ''))->json());
    }

    public function testJsonReturnsNullForListOrScalar(): void
    {
        $this->assertNull((new Request('POST', '/', [], '[1,2,3]'))->json());
        $this->assertNull((new Request('POST', '/', [], '42'))->json());
        $this->assertNull((new Request('POST', '/', [], '"text"'))->json());
        $this->assertNull((new Request('POST', '/', [], 'null'))->json());
    }

    public function testJsonDoesNotCrashOnDeeplyNestedInput(): void
    {
        $deep = str_repeat('[', 100000) . str_repeat(']', 100000);

        $this->assertNull((new Request('POST', '/', [], $deep))->json());
    }

    public function testQueryCookiesAndServerAreAccessibleWhenGiven(): void
    {
        $request = new Request('GET', '/', [], '', ['page' => '2'], ['session' => 'abc'], ['REMOTE_ADDR' => '10.0.0.5']);

        $this->assertSame('2', $request->query()['page'] ?? null);
        $this->assertSame('abc', $request->cookies()['session'] ?? null);
        $this->assertSame('10.0.0.5', $request->server()['REMOTE_ADDR'] ?? null);
    }

    public function testFromGlobalsReadsServerSuperglobals(): void
    {
        $saved = $_SERVER;
        try {
            $_SERVER['REQUEST_METHOD'] = 'DELETE';
            $_SERVER['REQUEST_URI'] = '/api/notes/11111111-1111-4111-8111-111111111111/?x=1';
            $_SERVER['HTTP_X_TEST'] = 'global';

            $request = Request::fromGlobals();

            $this->assertSame('DELETE', $request->method());
            $this->assertSame('/api/notes/11111111-1111-4111-8111-111111111111/', $request->path());
            $this->assertSame('global', $request->header('X-Test'));
        } finally {
            $_SERVER = $saved;
        }
    }
}
