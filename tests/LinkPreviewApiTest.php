<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\App;
use Notebook\LinkPreview\PageFetcher;
use Notebook\Response;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * POST /api/link-preview/ {"url": ...} (docs/issues/feed-document.md, ADR 0015): login, CSRF, method, validation, then
 * the fetch. The App gets a PageFetcher built from an injected resolver and transport (new App($pdo, $config, $fetcher)),
 * so no test opens a socket. A failed fetch is 200 with empty strings, never an error.
 */
final class LinkPreviewApiTest extends ApiTestCase
{
    private const PATH = '/api/link-preview/';
    private const PAGE = '<html><head><title>Plain title</title><meta property="og:title" content="Social &amp; title">'
        . '<meta property="og:description" content="About it"><meta property="og:site_name" content="Example News"></head></html>';

    /** @var list<string> URLs the transport was asked for */
    private array $requested = [];

    /** @var null|array{status: int, headers: array<string, string>, body: string} canned answer for every request; null = network failure */
    private ?array $answer = null;

    /** @var list<string> addresses the resolver returns for every host */
    private array $addresses = ['93.184.216.34'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->answer = ['status' => 200, 'headers' => ['content-type' => 'text/html; charset=utf-8'], 'body' => self::PAGE];
        $this->app = $this->appWithFetcher();
    }

    private function appWithFetcher(): App
    {
        $fetcher = new PageFetcher(
            resolver: fn (string $host): array => $this->addresses,
            transport: function (string $url, array $options): ?array {
                $this->requested[] = $url;
                return $this->answer;
            },
        );
        return new App($this->pdo, $GLOBALS['NOTEBOOK_TEST_DB_CONFIG'], $fetcher);
    }

    /** @param array<string, mixed> $body */
    private function preview(array $body, ?string $user = 'alice'): Response
    {
        return $this->api('POST', self::PATH, $body, $user);
    }

    public function testAnonymousRequestIsUnauthorized(): void
    {
        $response = $this->preview(['url' => 'https://example.com/'], null);

        $this->assertSame(401, $response->status(), $response->body());
        $this->assertIsString($response->decoded()['error'] ?? null);
        $this->assertSame([], $this->requested);
    }

    public function testMissingCsrfTokenIsForbidden(): void
    {
        $response = $this->rawApi('POST', self::PATH, '{"url":"https://example.com/"}', 'alice', null);

        $this->assertSame(403, $response->status(), $response->body());
        $this->assertSame([], $this->requested);
    }

    public function testOnlyPostIsAllowed(): void
    {
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $response = $this->api($method, self::PATH, ['url' => 'https://example.com/']);

            $this->assertSame(405, $response->status(), $method);
            $this->assertIsString($response->decoded()['error'] ?? null, $method);
        }
        $this->assertSame([], $this->requested);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function invalidBodies(): iterable
    {
        yield 'no url' => [[]];
        yield 'url not a string' => [['url' => 42]];
        yield 'url is a list' => [['url' => ['https://example.com/']]];
        yield 'too long' => [['url' => 'https://example.com/' . str_repeat('a', 2049)]];
        yield 'relative' => [['url' => '/path/only']];
        yield 'no scheme' => [['url' => 'example.com/page']];
        yield 'ftp' => [['url' => 'ftp://example.com/file']];
        yield 'file' => [['url' => 'file:///etc/passwd']];
        yield 'mailto' => [['url' => 'mailto:someone@example.com']];
        yield 'javascript' => [['url' => 'javascript:alert(1)']];
        yield 'credentials' => [['url' => 'https://user:secret@example.com/']];
        yield 'percent-encoded host' => [['url' => 'http://%61.example.com/']];
        yield 'unicode host' => [['url' => 'http://ä.example.com/']];
        yield 'odd port' => [['url' => 'https://example.com:8443/']];
        yield 'empty string' => [['url' => '']];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('invalidBodies')]
    public function testInvalidUrlIsBadRequestAndNothingIsFetched(array $body): void
    {
        $response = $this->preview($body);

        $this->assertSame(400, $response->status(), $response->body());
        $this->assertIsString($response->decoded()['error'] ?? null);
        $this->assertSame([], $this->requested, 'validation happens before any fetch');
    }

    public function testDefaultPortsAreAccepted(): void
    {
        $this->assertSame(200, $this->preview(['url' => 'http://example.com:80/a'])->status());
        $this->assertSame(200, $this->preview(['url' => 'https://example.com:443/b'])->status());
    }

    public function testMaximumLengthIsAccepted(): void
    {
        $url = 'https://example.com/' . str_repeat('a', 2048 - strlen('https://example.com/'));

        $response = $this->preview(['url' => $url]);

        $this->assertSame(200, $response->status(), $response->body());
    }

    public function testAnswerHasTitleDescriptionAndSiteAsPlainText(): void
    {
        $response = $this->preview(['url' => 'https://example.com/a']);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['title' => 'Social & title', 'description' => 'About it', 'site' => 'Example News'], $response->decoded());
        $this->assertSame(['https://example.com/a'], $this->requested);
    }

    public function testFailedFetchAnswersOkWithEmptyStrings(): void
    {
        $this->answer = null;

        $response = $this->preview(['url' => 'https://example.com/a']);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['title' => '', 'description' => '', 'site' => ''], $response->decoded());
    }

    public function testNonHtmlAnswersOkWithEmptyStrings(): void
    {
        $this->answer = ['status' => 200, 'headers' => ['content-type' => 'application/pdf'], 'body' => '%PDF'];

        $response = $this->preview(['url' => 'https://example.com/doc.pdf']);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['title' => '', 'description' => '', 'site' => ''], $response->decoded());
    }

    public function testPrivateAddressAnswersOkWithoutRequesting(): void
    {
        $this->addresses = ['10.0.0.5'];

        $response = $this->preview(['url' => 'https://intranet.example.com/']);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['title' => '', 'description' => '', 'site' => ''], $response->decoded());
        $this->assertSame([], $this->requested);
    }

    public function testRequestsAreRateLimitedPerUserAtThirtyPerMinute(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->assertSame(200, $this->preview(['url' => "https://example.com/$i"])->status(), "request $i");
        }

        $response = $this->preview(['url' => 'https://example.com/31']);

        $this->assertSame(429, $response->status(), $response->body());
        $this->assertIsString($response->decoded()['error'] ?? null);
        $this->assertSame(30, count($this->requested), 'the limited request is not fetched');
    }

    public function testOtherUsersRequestsDoNotCountAgainstTheLimit(): void
    {
        $this->loginAs('bob');
        for ($i = 1; $i <= 30; $i++) {
            $this->preview(['url' => "https://example.com/alice$i"]);
        }

        $response = $this->preview(['url' => 'https://example.com/bob'], 'bob');

        $this->assertSame(200, $response->status(), $response->body());
    }
}
