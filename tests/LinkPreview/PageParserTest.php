<?php

declare(strict_types=1);

namespace Notebook\Tests\LinkPreview;

use Notebook\LinkPreview\PageParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PageParser::parse(html, pageUrl) returns ['title', 'description', 'site', 'image'], all strings, as plain text:
 * title: og:title, then twitter:title (a plain <title> is NOT used);
 * description: og:description, twitter:description, meta description;
 * site: og:site_name, twitter:site without "@", the host without "www.";
 * image: og:image, then twitter:image, resolved against the page URL, http(s) only, else ''.
 * Meta tags may use name= or property=.
 */
final class PageParserTest extends TestCase
{
    private const URL = 'https://www.example.org/articles/1';

    /** @return array{title: string, description: string, site: string, image: string} */
    private function parse(string $html, string $url = self::URL): array
    {
        $parsed = PageParser::parse($html, $url);
        foreach ($parsed as $value) {
            $this->assertIsString($value);
        }
        return $parsed;
    }

    public function testResultHasExactlyTheFourStringFields(): void
    {
        $this->assertSame(['title', 'description', 'site', 'image'], array_keys($this->parse('<p>x</p>')));
    }

    public function testOpenGraphTitleIsTheTitle(): void
    {
        $page = $this->parse('<html><head><title>Plain</title><meta property="og:title" content="Social"></head></html>');

        $this->assertSame('Social', $page['title']);
    }

    public function testTitleElementAloneGivesNoTitle(): void
    {
        $page = $this->parse('<html><head><title>Plain title</title></head></html>');

        $this->assertSame('', $page['title']);
    }

    public function testEmptyOpenGraphTitleFallsBackToTwitterTitle(): void
    {
        $page = $this->parse('<title>Plain</title><meta property="og:title" content="   "><meta name="twitter:title" content="Twitter">');

        $this->assertSame('Twitter', $page['title']);
    }

    public function testTwitterTitleIsUsedWithoutOpenGraphTitle(): void
    {
        $page = $this->parse('<meta name="twitter:title" content="Only twitter">');

        $this->assertSame('Only twitter', $page['title']);
    }

    public function testOpenGraphTitleWinsOverTwitterTitle(): void
    {
        $page = $this->parse('<meta name="twitter:title" content="Twitter"><meta property="og:title" content="Open Graph">');

        $this->assertSame('Open Graph', $page['title']);
    }

    public function testMetaNameAttributeIsAcceptedForOpenGraphKeys(): void
    {
        $page = $this->parse('<meta name="og:title" content="By name">');

        $this->assertSame('By name', $page['title']);
    }

    public function testMetaAttributeOrderAndQuotesDoNotMatter(): void
    {
        $page = $this->parse("<meta content='Single quoted' property='og:title'><meta content=\"Desc\" name=\"description\">");

        $this->assertSame('Single quoted', $page['title']);
        $this->assertSame('Desc', $page['description']);
    }

    public function testOpenGraphDescriptionWinsOverMetaDescription(): void
    {
        $page = $this->parse('<meta name="description" content="Meta"><meta property="og:description" content="Social">');

        $this->assertSame('Social', $page['description']);
    }

    public function testTwitterDescriptionWinsOverMetaDescription(): void
    {
        $page = $this->parse('<meta name="description" content="Meta"><meta name="twitter:description" content="Tweet">');

        $this->assertSame('Tweet', $page['description']);
    }

    public function testOpenGraphDescriptionWinsOverTwitterDescription(): void
    {
        $page = $this->parse('<meta name="twitter:description" content="Tweet"><meta property="og:description" content="Social">');

        $this->assertSame('Social', $page['description']);
    }

    public function testMetaDescriptionIsUsedWithoutOpenGraphDescription(): void
    {
        $page = $this->parse('<meta name="description" content="Meta only">');

        $this->assertSame('Meta only', $page['description']);
    }

    public function testSiteNameComesFromOpenGraph(): void
    {
        $page = $this->parse('<meta property="og:site_name" content="Example News">');

        $this->assertSame('Example News', $page['site']);
    }

    public function testTwitterSiteWithoutAtSignIsUsedWithoutOpenGraphSiteName(): void
    {
        $page = $this->parse('<meta name="twitter:site" content="@example_news">');

        $this->assertSame('example_news', $page['site']);
    }

    public function testOpenGraphSiteNameWinsOverTwitterSite(): void
    {
        $page = $this->parse('<meta name="twitter:site" content="@tw"><meta property="og:site_name" content="Open">');

        $this->assertSame('Open', $page['site']);
    }

    public function testSiteFallsBackToHostWithoutWww(): void
    {
        $page = $this->parse('<p>No site name</p>', 'https://www.example.org/a');

        $this->assertSame('example.org', $page['site']);
    }

    public function testSiteFallbackKeepsSubdomainsOtherThanWww(): void
    {
        $page = $this->parse('<p>x</p>', 'https://blog.example.org/a');

        $this->assertSame('blog.example.org', $page['site']);
    }

    public function testMissingFieldsAreEmptyStrings(): void
    {
        $page = $this->parse('<p>nothing here</p>', 'https://example.com/');

        $this->assertSame('', $page['title']);
        $this->assertSame('', $page['description']);
        $this->assertSame('example.com', $page['site']);
        $this->assertSame('', $page['image']);
    }

    public function testWhitespaceIsCollapsed(): void
    {
        $page = $this->parse("<meta property=\"og:title\" content=\"  Two\n\n  lines\tand   tabs \">");

        $this->assertSame('Two lines and tabs', $page['title']);
    }

    public function testEntitiesAreDecodedToPlainText(): void
    {
        $page = $this->parse('<meta property="og:title" content="Tom &amp; Jerry &lt;3 &quot;quoted&quot;">');

        $this->assertSame('Tom & Jerry <3 "quoted"', $page['title']);
    }

    public function testTagsInMetaContentAreRemovedAfterDecoding(): void
    {
        $page = $this->parse('<meta property="og:title" content="&lt;b&gt;Bold&lt;/b&gt; title">');

        $this->assertSame('Bold title', $page['title']);
    }

    public function testScriptPayloadStaysPlainText(): void
    {
        $page = $this->parse('<meta property="og:description" content="&lt;script&gt;window.x=1&lt;/script&gt;after">');

        $this->assertStringNotContainsString('<', $page['description']);
        $this->assertStringNotContainsString('>', $page['description']);
        $this->assertStringContainsString('after', $page['description']);
    }

    public function testTitleIsCutTo200Characters(): void
    {
        $page = $this->parse('<meta property="og:title" content="' . str_repeat('ä', 300) . '">');

        $this->assertSame(str_repeat('ä', 200), $page['title'], 'cut by characters, not bytes');
    }

    public function testDescriptionIsCutTo400Characters(): void
    {
        $page = $this->parse('<meta name="description" content="' . str_repeat('d', 500) . '">');

        $this->assertSame(str_repeat('d', 400), $page['description']);
    }

    public function testBrokenHtmlDoesNotThrow(): void
    {
        $html = '<html><head><meta property="og:title" content="Broken"><meta property="og:description" content="still here"><body><p>unclosed <<>> &#xZZ; <a href="';

        $page = $this->parse($html);

        $this->assertSame('Broken', $page['title']);
        $this->assertSame('still here', $page['description']);
    }

    public function testBinaryGarbageDoesNotThrow(): void
    {
        $page = $this->parse("\x00\xff\xfe<meta property=\"og:title\" content=\"\xc3\">\x01");

        $this->assertIsString($page['title']);
        $this->assertIsString($page['description']);
        $this->assertIsString($page['site']);
        $this->assertIsString($page['image']);
    }

    public function testEmptyDocumentGivesEmptyFieldsAndHost(): void
    {
        $page = $this->parse('', 'https://example.net/');

        $this->assertSame(['title' => '', 'description' => '', 'site' => 'example.net', 'image' => ''], $page);
    }

    public function testOpenGraphImageIsUsedAsGiven(): void
    {
        $page = $this->parse('<meta property="og:image" content="https://cdn.example.org/a.jpg">');

        $this->assertSame('https://cdn.example.org/a.jpg', $page['image']);
    }

    public function testTwitterImageIsUsedWithoutOpenGraphImage(): void
    {
        $page = $this->parse('<meta name="twitter:image" content="https://cdn.example.org/tw.png">');

        $this->assertSame('https://cdn.example.org/tw.png', $page['image']);
    }

    public function testOpenGraphImageWinsOverTwitterImage(): void
    {
        $page = $this->parse('<meta name="twitter:image" content="https://cdn.example.org/tw.png"><meta property="og:image" content="https://cdn.example.org/og.png">');

        $this->assertSame('https://cdn.example.org/og.png', $page['image']);
    }

    /** @return iterable<string, array{0: string, 1: string}> relative and protocol-relative image URLs, and the expected absolute URL */
    public static function imageUrlsToResolve(): iterable
    {
        yield 'root-relative' => ['/img/a.jpg', 'https://www.example.org/img/a.jpg'];
        yield 'relative to the article folder' => ['a.jpg', 'https://www.example.org/articles/a.jpg'];
        yield 'protocol-relative' => ['//cdn.example.net/a.jpg', 'https://cdn.example.net/a.jpg'];
        yield 'plain http kept' => ['http://plain.example.org/x.png', 'http://plain.example.org/x.png'];
        yield 'entities decoded' => ['https://x.example/y.png?a=1&amp;b=2', 'https://x.example/y.png?a=1&b=2'];
    }

    #[DataProvider('imageUrlsToResolve')]
    public function testImageUrlIsResolvedAgainstThePage(string $src, string $expected): void
    {
        $page = $this->parse('<meta property="og:image" content="' . $src . '">');

        $this->assertSame($expected, $page['image']);
    }

    /** @return iterable<string, array{0: string}> */
    public static function imageUrlsToDrop(): iterable
    {
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'data' => ['data:image/png;base64,iVBORw0KGgo='];
        yield 'ftp' => ['ftp://example.org/a.jpg'];
        yield 'blank' => ['   '];
    }

    #[DataProvider('imageUrlsToDrop')]
    public function testNonHttpImageIsDropped(string $src): void
    {
        $page = $this->parse('<meta property="og:image" content="' . htmlspecialchars($src, ENT_QUOTES) . '">');

        $this->assertSame('', $page['image']);
    }
}
