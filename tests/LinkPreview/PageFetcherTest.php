<?php

declare(strict_types=1);

namespace Notebook\Tests\LinkPreview;

use Notebook\LinkPreview\PageFetcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PageFetcher(resolver, transport)->fetch(url) returns ['url' => finalUrl, 'html' => body] or null.
 *
 * Seams: resolver(string $host): list<string> gives the addresses of a host; transport(string $url, array $options)
 * makes ONE request and returns ['status' => int, 'headers' => array<lowercase name, value>, 'body' => string] or null.
 * The transport never follows redirects; the fetcher checks every hop. Options: timeout (seconds), maxBytes, headers.
 * No test here opens a socket.
 */
final class PageFetcherTest extends TestCase
{
    private const PUBLIC_IP = '93.184.216.34';
    private const HTML = ['status' => 200, 'headers' => ['content-type' => 'text/html; charset=utf-8'], 'body' => '<title>Page</title>'];

    /** @var list<array{0: string, 1: array<string, mixed>}> every transport call: [url, options] */
    private array $calls = [];

    /**
     * @param array<string, list<string>> $dns host => addresses (hosts not listed resolve to the public address)
     * @param callable(string, array<string, mixed>): ?array<string, mixed> $respond
     */
    private function fetcher(callable $respond, array $dns = []): PageFetcher
    {
        return new PageFetcher(
            resolver: fn (string $host): array => $dns[$host] ?? [self::PUBLIC_IP],
            transport: function (string $url, array $options) use ($respond): ?array {
                $this->calls[] = [$url, $options];
                return $respond($url, $options);
            },
        );
    }

    /** Responds with the same canned answer to every request. @param array<string, mixed>|null $answer */
    private function always(?array $answer): callable
    {
        return static fn (string $url, array $options): ?array => $answer;
    }

    /** @param array<string, array<string, mixed>> $byUrl url => answer; anything else is a 500. */
    private function byUrl(array $byUrl): callable
    {
        return static fn (string $url, array $options): ?array => $byUrl[$url] ?? ['status' => 500, 'headers' => [], 'body' => ''];
    }

    private function redirect(string $location): array
    {
        return ['status' => 302, 'headers' => ['location' => $location], 'body' => ''];
    }

    public function testFetchesPublicHtmlPage(): void
    {
        $result = $this->fetcher($this->always(self::HTML))->fetch('https://example.com/page');

        $this->assertIsArray($result);
        $this->assertSame('<title>Page</title>', $result['html']);
        $this->assertSame('https://example.com/page', $result['url']);
        $this->assertCount(1, $this->calls);
    }

    /** @return iterable<string, array{0: list<string>}> */
    public static function hostsWithANonPublicAddress(): iterable
    {
        yield 'loopback' => [['127.0.0.1']];
        yield 'private' => [['10.0.0.5']];
        yield 'link-local metadata' => [['169.254.169.254']];
        yield 'ipv6 loopback' => [['::1']];
        yield 'unique-local v6' => [['fd00::1']];
        yield 'mapped private' => [['::ffff:192.168.1.1']];
        yield 'one private among public' => [['93.184.216.34', '10.0.0.9']];
        yield 'private first' => [['192.168.0.7', '93.184.216.34']];
    }

    /** @param list<string> $addresses */
    #[DataProvider('hostsWithANonPublicAddress')]
    public function testHostResolvingToNonPublicAddressIsRefused(array $addresses): void
    {
        $result = $this->fetcher($this->always(self::HTML), ['example.com' => $addresses])->fetch('https://example.com/');

        $this->assertNull($result);
        $this->assertCount(0, $this->calls, 'no request is made');
    }

    public function testHostWithNoAddressIsRefused(): void
    {
        $result = $this->fetcher($this->always(self::HTML), ['example.com' => []])->fetch('https://example.com/');

        $this->assertNull($result);
        $this->assertCount(0, $this->calls);
    }

    /** @return iterable<string, array{0: string}> */
    public static function ipLiteralUrls(): iterable
    {
        yield 'loopback' => ['http://127.0.0.1/'];
        yield 'private' => ['http://192.168.1.10:8080/'];
        yield 'metadata' => ['http://169.254.169.254/latest/meta-data/'];
        yield 'ipv6 loopback' => ['http://[::1]/'];
    }

    #[DataProvider('ipLiteralUrls')]
    public function testIpLiteralNonPublicUrlIsRefused(string $url): void
    {
        $result = $this->fetcher($this->always(self::HTML))->fetch($url);

        $this->assertNull($result);
        $this->assertCount(0, $this->calls);
    }

    /** @return iterable<string, array{0: string}> */
    public static function badUrls(): iterable
    {
        yield 'file' => ['file:///etc/passwd'];
        yield 'gopher' => ['gopher://example.com/'];
        yield 'ftp' => ['ftp://example.com/file'];
        yield 'credentials' => ['https://user:pw@example.com/'];
        yield 'relative' => ['/just/a/path'];
    }

    #[DataProvider('badUrls')]
    public function testUnsupportedSchemesAndCredentialsAreRefused(string $url): void
    {
        $result = $this->fetcher($this->always(self::HTML))->fetch($url);

        $this->assertNull($result);
        $this->assertCount(0, $this->calls);
    }

    public function testRedirectIsFollowedAndEveryHopIsChecked(): void
    {
        $respond = $this->byUrl([
            'https://example.com/start' => $this->redirect('https://other.example/final'),
            'https://other.example/final' => self::HTML,
        ]);

        $result = $this->fetcher($respond)->fetch('https://example.com/start');

        $this->assertIsArray($result);
        $this->assertSame('https://other.example/final', $result['url']);
        $this->assertSame(['https://example.com/start', 'https://other.example/final'], array_column($this->calls, 0));
    }

    public function testRelativeRedirectIsResolvedAgainstCurrentUrl(): void
    {
        $respond = $this->byUrl([
            'https://example.com/a/start' => $this->redirect('/next'),
            'https://example.com/next' => self::HTML,
        ]);

        $result = $this->fetcher($respond)->fetch('https://example.com/a/start');

        $this->assertIsArray($result);
        $this->assertSame('https://example.com/next', $this->calls[1][0]);
    }

    public function testRedirectToLoopbackIsRefusedBeforeRequesting(): void
    {
        $respond = $this->byUrl([
            'https://example.com/' => $this->redirect('http://127.0.0.1/admin'),
            'http://127.0.0.1/admin' => self::HTML,
        ]);

        $result = $this->fetcher($respond)->fetch('https://example.com/');

        $this->assertNull($result);
        $this->assertSame(['https://example.com/'], array_column($this->calls, 0), 'the loopback hop is never requested');
    }

    public function testRedirectToHostResolvingPrivateIsRefused(): void
    {
        $respond = $this->byUrl([
            'https://example.com/' => $this->redirect('https://internal.example/'),
            'https://internal.example/' => self::HTML,
        ]);

        $result = $this->fetcher($respond, ['internal.example' => ['10.1.1.1']])->fetch('https://example.com/');

        $this->assertNull($result);
        $this->assertSame(['https://example.com/'], array_column($this->calls, 0));
    }

    /** @return iterable<string, array{0: string}> */
    public static function redirectTargets(): iterable
    {
        yield 'file' => ['file:///etc/passwd'];
        yield 'gopher' => ['gopher://127.0.0.1:70/'];
        yield 'ftp' => ['ftp://example.com/'];
        yield 'javascript' => ['javascript:alert(1)'];
    }

    #[DataProvider('redirectTargets')]
    public function testRedirectToOtherSchemeIsRefused(string $target): void
    {
        $respond = $this->byUrl(['https://example.com/' => $this->redirect($target)]);

        $result = $this->fetcher($respond)->fetch('https://example.com/');

        $this->assertNull($result);
        $this->assertCount(1, $this->calls);
    }

    public function testThreeRedirectsAreFollowed(): void
    {
        $respond = $this->byUrl([
            'https://example.com/1' => $this->redirect('https://example.com/2'),
            'https://example.com/2' => $this->redirect('https://example.com/3'),
            'https://example.com/3' => $this->redirect('https://example.com/4'),
            'https://example.com/4' => self::HTML,
        ]);

        $result = $this->fetcher($respond)->fetch('https://example.com/1');

        $this->assertIsArray($result, 'three redirects are allowed');
        $this->assertCount(4, $this->calls);
    }

    public function testFourthRedirectIsNotFollowed(): void
    {
        $respond = $this->byUrl([
            'https://example.com/1' => $this->redirect('https://example.com/2'),
            'https://example.com/2' => $this->redirect('https://example.com/3'),
            'https://example.com/3' => $this->redirect('https://example.com/4'),
            'https://example.com/4' => $this->redirect('https://example.com/5'),
            'https://example.com/5' => self::HTML,
        ]);

        $result = $this->fetcher($respond)->fetch('https://example.com/1');

        $this->assertNull($result);
        $this->assertCount(4, $this->calls, 'at most 3 redirects: 4 requests, the 5th URL is never asked for');
    }

    public function testRedirectWithoutLocationIsAFailure(): void
    {
        $result = $this->fetcher($this->always(['status' => 302, 'headers' => [], 'body' => '']))->fetch('https://example.com/');

        $this->assertNull($result);
    }

    /** @return iterable<string, array{0: string}> */
    public static function nonHtmlTypes(): iterable
    {
        yield 'pdf' => ['application/pdf'];
        yield 'json' => ['application/json'];
        yield 'plain text' => ['text/plain'];
        yield 'image' => ['image/png'];
        yield 'missing' => [''];
    }

    #[DataProvider('nonHtmlTypes')]
    public function testNonHtmlContentIsRefused(string $type): void
    {
        $answer = ['status' => 200, 'headers' => $type === '' ? [] : ['content-type' => $type], 'body' => '{"title":"x"}'];

        $result = $this->fetcher($this->always($answer))->fetch('https://example.com/');

        $this->assertNull($result);
    }

    public function testHtmlContentTypeWithCharsetIsAccepted(): void
    {
        $answer = ['status' => 200, 'headers' => ['content-type' => 'TEXT/HTML; charset=ISO-8859-1'], 'body' => '<title>x</title>'];

        $result = $this->fetcher($this->always($answer))->fetch('https://example.com/');

        $this->assertIsArray($result);
    }

    /** @return iterable<string, array{0: int}> */
    public static function errorStatuses(): iterable
    {
        yield 'not found' => [404];
        yield 'server error' => [500];
        yield 'forbidden' => [403];
    }

    #[DataProvider('errorStatuses')]
    public function testErrorStatusIsAFailure(int $status): void
    {
        $answer = ['status' => $status, 'headers' => ['content-type' => 'text/html'], 'body' => '<title>error</title>'];

        $result = $this->fetcher($this->always($answer))->fetch('https://example.com/');

        $this->assertNull($result);
    }

    public function testBodyIsCutAt512KilobytesAndTransportIsToldTheLimit(): void
    {
        $big = ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => str_repeat('a', 600 * 1024)];

        $result = $this->fetcher($this->always($big))->fetch('https://example.com/');

        $this->assertIsArray($result);
        $this->assertLessThanOrEqual(512 * 1024, strlen($result['html']));
        $this->assertSame(512 * 1024, $this->calls[0][1]['maxBytes']);
    }

    public function testTimeoutIsSixSeconds(): void
    {
        $this->fetcher($this->always(self::HTML))->fetch('https://example.com/');

        $this->assertEqualsWithDelta(6.0, $this->calls[0][1]['timeout'], 0.0001);
    }

    public function testDeadlineGivesTheFirstHopTheTimeLeft(): void
    {
        $this->fetcher($this->always(self::HTML))->fetch('https://example.com/', microtime(true) + 2.0);

        $this->assertEqualsWithDelta(2.0, $this->calls[0][1]['timeout'], 0.1);
    }

    public function testPassedDeadlineMakesNoRequest(): void
    {
        $result = $this->fetcher($this->always(self::HTML))->fetch('https://example.com/', microtime(true) - 1.0);

        $this->assertNull($result);
        $this->assertCount(0, $this->calls);
    }

    public function testLaterHopsGetOnlyTheTimeLeftOfTheDeadline(): void
    {
        $respond = function (string $url, array $options): ?array {
            if ($url === 'https://example.com/start') {
                usleep(500000);
                return $this->redirect('https://example.com/final');
            }
            return self::HTML;
        };

        $result = $this->fetcher($respond)->fetch('https://example.com/start', microtime(true) + 2.0);

        $this->assertIsArray($result);
        $this->assertCount(2, $this->calls);
        $this->assertLessThan(1.6, $this->calls[1][1]['timeout'], 'the second hop gets the time left (about 1.5 s)');
        $this->assertGreaterThan(0.5, $this->calls[1][1]['timeout']);
    }

    public function testDeadlineExpiringBetweenHopsMakesNoFurtherRequest(): void
    {
        $respond = function (string $url, array $options): ?array {
            if ($url === 'https://example.com/start') {
                usleep(400000);
                return $this->redirect('https://example.com/final');
            }
            return self::HTML;
        };

        $result = $this->fetcher($respond)->fetch('https://example.com/start', microtime(true) + 0.3);

        $this->assertNull($result);
        $this->assertCount(1, $this->calls, 'no request is made once the deadline has passed');
    }

    public function testDeadlineIsNotForwardedToTheTransport(): void
    {
        $this->fetcher($this->always(self::HTML))->fetch('https://example.com/', microtime(true) + 3.0);

        $this->assertArrayNotHasKey('deadline', $this->calls[0][1]);
    }

    /** @var array{status: int, headers: array<string, string>, body: string} a PNG-typed answer for image tests */
    private const IMAGE = ['status' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => 'IMAGEBYTES'];

    /** @return iterable<string, array{0: string}> */
    public static function imageTypes(): iterable
    {
        yield 'jpeg' => ['image/jpeg'];
        yield 'png' => ['image/png'];
        yield 'gif' => ['image/gif'];
        yield 'webp' => ['image/webp'];
        yield 'upper case with parameters' => ['Image/JPEG; x=1'];
    }

    #[DataProvider('imageTypes')]
    public function testFetchImageReturnsTheRawBytesOfAllowedTypes(string $type): void
    {
        $answer = ['status' => 200, 'headers' => ['content-type' => $type], 'body' => "\x89PNG-ish bytes"];

        $bytes = $this->fetcher($this->always($answer))->fetchImage('https://example.com/a.img');

        $this->assertSame("\x89PNG-ish bytes", $bytes);
    }

    /** @return iterable<string, array{0: string}> */
    public static function imageRefusedTypes(): iterable
    {
        yield 'svg' => ['image/svg+xml'];
        yield 'html' => ['text/html'];
        yield 'missing' => [''];
        yield 'octet-stream' => ['application/octet-stream'];
        yield 'avif' => ['image/avif'];
    }

    #[DataProvider('imageRefusedTypes')]
    public function testFetchImageRefusesOtherContentTypes(string $type): void
    {
        $answer = ['status' => 200, 'headers' => $type === '' ? [] : ['content-type' => $type], 'body' => '<svg></svg>'];

        $this->assertNull($this->fetcher($this->always($answer))->fetchImage('https://example.com/a.svg'));
    }

    public function testFetchImageAsksTheTransportForTwoMegabytesAndSixSeconds(): void
    {
        $this->fetcher($this->always(self::IMAGE))->fetchImage('https://example.com/a.png');

        $this->assertSame(2 * 1024 * 1024, $this->calls[0][1]['maxBytes']);
        $this->assertEqualsWithDelta(6.0, $this->calls[0][1]['timeout'], 0.0001);
    }

    public function testFetchImageRefusesABodyLargerThanTwoMegabytes(): void
    {
        $answer = ['status' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => str_repeat('a', 2 * 1024 * 1024 + 1)];

        $this->assertNull($this->fetcher($this->always($answer))->fetchImage('https://example.com/big.png'));
    }

    public function testFetchImageRefusesNonPublicHostsBeforeRequesting(): void
    {
        $result = $this->fetcher($this->always(self::IMAGE), ['cdn.example.com' => ['10.0.0.8']])->fetchImage('https://cdn.example.com/a.png');

        $this->assertNull($result);
        $this->assertCount(0, $this->calls);
    }

    public function testFetchImageRefusesIpLiteralsOfNonPublicAddresses(): void
    {
        $this->assertNull($this->fetcher($this->always(self::IMAGE))->fetchImage('http://127.0.0.1/a.png'));
        $this->assertNull($this->fetcher($this->always(self::IMAGE))->fetchImage('http://[::1]/a.png'));
        $this->assertCount(0, $this->calls);
    }

    public function testFetchImageRefusesOtherSchemesAndPorts(): void
    {
        $this->assertNull($this->fetcher($this->always(self::IMAGE))->fetchImage('file:///etc/passwd'));
        $this->assertNull($this->fetcher($this->always(self::IMAGE))->fetchImage('https://example.com:8443/a.png'));
        $this->assertCount(0, $this->calls);
    }

    public function testFetchImageChecksEveryRedirectHop(): void
    {
        $respond = $this->byUrl([
            'https://example.com/a.png' => $this->redirect('http://10.0.0.1/a.png'),
            'http://10.0.0.1/a.png' => self::IMAGE,
        ]);

        $this->assertNull($this->fetcher($respond)->fetchImage('https://example.com/a.png'));
        $this->assertSame(['https://example.com/a.png'], array_column($this->calls, 0), 'the private hop is never requested');
    }

    public function testFetchImageFollowsARedirectToAPublicHost(): void
    {
        $respond = $this->byUrl([
            'https://example.com/a.png' => $this->redirect('https://cdn.example.net/real.png'),
            'https://cdn.example.net/real.png' => self::IMAGE,
        ]);

        $this->assertSame('IMAGEBYTES', $this->fetcher($respond)->fetchImage('https://example.com/a.png'));
    }

    public function testFetchImageErrorStatusIsAFailure(): void
    {
        $answer = ['status' => 404, 'headers' => ['content-type' => 'image/png'], 'body' => ''];

        $this->assertNull($this->fetcher($this->always($answer))->fetchImage('https://example.com/gone.png'));
    }

    public function testFetchImageTransportFailureIsAFailure(): void
    {
        $this->assertNull($this->fetcher($this->always(null))->fetchImage('https://example.com/a.png'));
    }

    public function testFetchImageSendsNoCookiesOrAuthorization(): void
    {
        $this->fetcher($this->always(self::IMAGE))->fetchImage('https://example.com/a.png');

        $names = array_map('strtolower', array_keys($this->calls[0][1]['headers'] ?? []));
        $this->assertNotContains('cookie', $names);
        $this->assertNotContains('authorization', $names);
        $this->assertFalse(isset($this->calls[0][1]['cookies']));
    }

    public function testFetchImageHonoursADeadline(): void
    {
        $this->assertNull($this->fetcher($this->always(self::IMAGE))->fetchImage('https://example.com/a.png', microtime(true) - 1.0));
        $this->assertCount(0, $this->calls);

        $this->fetcher($this->always(self::IMAGE))->fetchImage('https://example.com/a.png', microtime(true) + 2.0);
        $this->assertEqualsWithDelta(2.0, $this->calls[0][1]['timeout'], 0.1);
    }

    public function testNoCookiesOrAuthorizationAreSent(): void
    {
        $this->fetcher($this->always(self::HTML))->fetch('https://example.com/');

        $names = array_map('strtolower', array_keys($this->calls[0][1]['headers'] ?? []));
        $this->assertNotContains('cookie', $names);
        $this->assertNotContains('authorization', $names);
        $this->assertFalse(isset($this->calls[0][1]['cookies']), 'no cookie jar is passed to the transport');
    }

    public function testTransportReturningNullIsAFailure(): void
    {
        $this->assertNull($this->fetcher($this->always(null))->fetch('https://example.com/'));
    }

    public function testTransportExceptionIsAFailure(): void
    {
        $fetcher = new PageFetcher(
            resolver: static fn (string $host): array => [self::PUBLIC_IP],
            transport: static function (string $url, array $options): never {
                throw new \RuntimeException('connection reset');
            },
        );

        $this->assertNull($fetcher->fetch('https://example.com/'));
    }
}
