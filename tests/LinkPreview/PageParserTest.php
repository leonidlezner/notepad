<?php

declare(strict_types=1);

namespace Notebook\Tests\LinkPreview;

use Notebook\LinkPreview\PageParser;
use PHPUnit\Framework\TestCase;

/**
 * PageParser::parse(html, pageUrl) returns ['title' => ..., 'description' => ..., 'site' => ...] as plain text:
 * og:title else <title>, og:description else meta description, og:site_name else the host without "www.".
 */
final class PageParserTest extends TestCase
{
    private const URL = 'https://www.example.org/articles/1';

    /** @return array{title: string, description: string, site: string} */
    private function parse(string $html, string $url = self::URL): array
    {
        $parsed = PageParser::parse($html, $url);
        $this->assertSame(['title', 'description', 'site'], array_keys($parsed));
        return $parsed;
    }

    public function testOpenGraphTitleWinsOverTitleElement(): void
    {
        $page = $this->parse('<html><head><title>Plain</title><meta property="og:title" content="Social"></head></html>');

        $this->assertSame('Social', $page['title']);
    }

    public function testTitleElementIsUsedWithoutOpenGraphTitle(): void
    {
        $page = $this->parse('<html><head><title>Plain title</title></head></html>');

        $this->assertSame('Plain title', $page['title']);
    }

    public function testEmptyOpenGraphTitleFallsBackToTitleElement(): void
    {
        $page = $this->parse('<title>Plain</title><meta property="og:title" content="   ">');

        $this->assertSame('Plain', $page['title']);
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

    public function testSiteFallsBackToHostWithoutWww(): void
    {
        $page = $this->parse('<title>No site name</title>', 'https://www.example.org/a');

        $this->assertSame('example.org', $page['site']);
    }

    public function testSiteFallbackKeepsSubdomainsOtherThanWww(): void
    {
        $page = $this->parse('<title>x</title>', 'https://blog.example.org/a');

        $this->assertSame('blog.example.org', $page['site']);
    }

    public function testMissingFieldsAreEmptyStrings(): void
    {
        $page = $this->parse('<p>nothing here</p>', 'https://example.com/');

        $this->assertSame('', $page['title']);
        $this->assertSame('', $page['description']);
        $this->assertSame('example.com', $page['site']);
    }

    public function testWhitespaceIsCollapsed(): void
    {
        $page = $this->parse("<title>  Two\n\n  lines\tand   tabs </title>");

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
        $page = $this->parse('<title>' . str_repeat('ä', 300) . '</title>');

        $this->assertSame(str_repeat('ä', 200), $page['title'], 'cut by characters, not bytes');
    }

    public function testDescriptionIsCutTo400Characters(): void
    {
        $page = $this->parse('<meta name="description" content="' . str_repeat('d', 500) . '">');

        $this->assertSame(str_repeat('d', 400), $page['description']);
    }

    public function testBrokenHtmlDoesNotThrow(): void
    {
        $html = '<html><head><title>Broken<meta property="og:description" content="still here"><body><p>unclosed <<>> &#xZZ; <a href="';

        $page = $this->parse($html);

        $this->assertStringStartsWith('Broken', $page['title']);
        $this->assertSame('still here', $page['description']);
    }

    public function testBinaryGarbageDoesNotThrow(): void
    {
        $page = $this->parse("\x00\xff\xfe<title>\xc3</title>\x01");

        $this->assertIsString($page['title']);
        $this->assertIsString($page['description']);
        $this->assertIsString($page['site']);
    }

    public function testEmptyDocumentGivesEmptyFieldsAndHost(): void
    {
        $page = $this->parse('', 'https://example.net/');

        $this->assertSame(['title' => '', 'description' => '', 'site' => 'example.net'], $page);
    }
}
