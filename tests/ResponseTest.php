<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Response;
use PHPUnit\Framework\TestCase;

final class ResponseTest extends TestCase
{
    public function testConstructorStoresStatusBodyAndHeaders(): void
    {
        $response = new Response(201, 'created', ['X-Custom' => 'yes']);

        $this->assertSame(201, $response->status());
        $this->assertSame('created', $response->body());
        $this->assertSame('yes', $response->header('X-Custom'));
    }

    public function testDefaultsAreStatus200EmptyBody(): void
    {
        $response = new Response();

        $this->assertSame(200, $response->status());
        $this->assertSame('', $response->body());
        $this->assertIsArray($response->headers());
    }

    public function testHeaderLookupIsCaseInsensitiveAndMissingIsNull(): void
    {
        $response = new Response(200, '', ['Content-Type' => 'text/plain']);

        $this->assertSame('text/plain', $response->header('content-type'));
        $this->assertNull($response->header('X-Missing'));
    }

    public function testHeadersReturnsAllHeaders(): void
    {
        $response = new Response(200, '', ['A' => '1', 'B' => '2']);

        $headers = $response->headers();

        $this->assertSame('1', $headers['A']);
        $this->assertSame('2', $headers['B']);
    }

    public function testJsonSetsStatusBodyAndContentType(): void
    {
        $response = Response::json(['ok' => true], 201);

        $this->assertSame(201, $response->status());
        $this->assertStringStartsWith('application/json', (string) $response->header('Content-Type'));
        $this->assertSame(['ok' => true], $response->decoded());
    }

    public function testJsonDefaultsToStatus200(): void
    {
        $this->assertSame(200, Response::json([])->status());
    }

    public function testJsonKeepsUnicodeAndSlashesUnescaped(): void
    {
        $response = Response::json(['title' => 'Grüße/Café']);

        $this->assertStringContainsString('Grüße/Café', $response->body());
        $this->assertStringNotContainsString('\\u', $response->body());
        $this->assertStringNotContainsString('\\/', $response->body());
    }

    public function testDecodedReturnsParsedBody(): void
    {
        $response = Response::json(['error' => 'not found'], 404);

        $this->assertSame(['error' => 'not found'], $response->decoded());
        $this->assertSame(404, $response->status());
    }
}
