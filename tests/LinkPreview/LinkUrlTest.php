<?php

declare(strict_types=1);

namespace Notebook\Tests\LinkPreview;

use Notebook\LinkPreview\LinkUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** LinkUrl::parse accepts only plain host names (no percent escapes, no Unicode) so PHP and curl read the same host. */
final class LinkUrlTest extends TestCase
{
    /** @return iterable<string, array{0: string}> */
    public static function refused(): iterable
    {
        yield 'percent-encoded host' => ['http://%61.attacker.example/'];
        yield 'percent-encoded dot' => ['http://a%2eexample/'];
        yield 'unicode host' => ['http://ä.example/'];
        yield 'underscore' => ['http://a_b.example/'];
        yield 'leading hyphen' => ['http://-a.example/'];
        yield 'empty label' => ['http://a..example/'];
        yield 'credentials' => ['http://user@example.com/'];
        yield 'port 8080' => ['http://example.com:8080/'];
        yield 'space' => ['http://example.com/a b'];
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function accepted(): iterable
    {
        yield 'plain' => ['https://example.com/a?b=c#d', 'example.com'];
        yield 'subdomain and digits' => ['http://a-1.b2.example.org/', 'a-1.b2.example.org'];
        yield 'upper case' => ['HTTPS://Example.COM/', 'example.com'];
        yield 'trailing dot' => ['https://example.com./', 'example.com.'];
        yield 'ipv4' => ['http://93.184.216.34/', '93.184.216.34'];
        yield 'ipv6' => ['http://[2606:4700:4700::1111]/', '2606:4700:4700::1111'];
    }

    #[DataProvider('refused')]
    public function testRefused(string $url): void
    {
        $this->assertNull(LinkUrl::parse($url), $url);
    }

    #[DataProvider('accepted')]
    public function testAccepted(string $url, string $host): void
    {
        $parts = LinkUrl::parse($url);

        $this->assertIsArray($parts, $url);
        $this->assertSame($host, $parts['host']);
    }
}
