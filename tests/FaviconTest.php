<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * The favicon reuses the login logo (book-open icon, gold #dcb67a) as public/static/notes/favicon.svg.
 * The two path data strings are read from templates/login.php so the favicon cannot drift from the logo.
 */
final class FaviconTest extends ApiTestCase
{
    private const PUBLIC_DIR = __DIR__ . '/../public';
    private const FAVICON = '/static/notes/favicon.svg';
    private const COLOUR = '#dcb67a';

    /** @return list<string> path data of the login logo svg */
    private function loginLogoPaths(): array
    {
        $template = (string) file_get_contents(__DIR__ . '/../templates/login.php');
        $this->assertMatchesRegularExpression('/<svg class="login-logo"[^>]*>(.*?)<\/svg>/s', $template);
        preg_match('/<svg class="login-logo"[^>]*>(.*?)<\/svg>/s', $template, $svg);
        preg_match_all('/<path d="([^"]+)"/', $svg[1], $paths);
        return $paths[1];
    }

    private function favicon(): \DOMDocument
    {
        $file = self::PUBLIC_DIR . self::FAVICON;
        $this->assertFileExists($file);
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $doc->load($file, LIBXML_NONET);
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $this->assertTrue($loaded, 'favicon.svg must be well-formed XML: ' . ($errors[0]->message ?? ''));
        return $doc;
    }

    private function faviconLinkIn(string $html): ?string
    {
        preg_match_all('/<link\b[^>]*\brel="icon"[^>]*>/', $html, $links);
        return $links[0][0] ?? null;
    }

    /** @return array{type: ?string, href: ?string} */
    private function linkAttributes(string $html): array
    {
        $link = $this->faviconLinkIn($html);
        $this->assertNotNull($link, 'page must contain <link rel="icon">');
        preg_match('/\btype="([^"]*)"/', $link, $type);
        preg_match('/\bhref="([^"]*)"/', $link, $href);
        return ['type' => $type[1] ?? null, 'href' => $href[1] ?? null];
    }

    private function assertFaviconLink(string $html, string $page): void
    {
        $expected = self::FAVICON . '?v=' . filemtime(self::PUBLIC_DIR . self::FAVICON);
        $attrs = $this->linkAttributes($html);
        $this->assertSame('image/svg+xml', $attrs['type'], "$page favicon link type");
        $this->assertSame($expected, $attrs['href'], "$page favicon link href");
    }

    public function testFaviconIsSvgWithLoginLogoViewBox(): void
    {
        $svg = $this->favicon()->documentElement;

        $this->assertSame('svg', $svg->localName);
        $this->assertSame('0 0 24 24', $svg->getAttribute('viewBox'));
    }

    public function testFaviconDrawsTheSameTwoPathsAsTheLoginLogo(): void
    {
        $paths = $this->favicon()->getElementsByTagName('path');
        $data = [];
        foreach ($paths as $path) {
            $data[] = $path->getAttribute('d');
        }

        $this->assertSame($this->loginLogoPaths(), $data);
        $this->assertCount(2, $data);
    }

    public function testFaviconUsesExplicitGoldStrokeNotCurrentColor(): void
    {
        // The xmlns declaration is required for a standalone SVG and is a name, not a reference.
        $svgText = (string) preg_replace('/\sxmlns="http:\/\/www\.w3\.org\/2000\/svg"/', '', (string) file_get_contents(self::PUBLIC_DIR . self::FAVICON));

        $this->assertStringNotContainsStringIgnoringCase('currentColor', $svgText);
        foreach ($this->favicon()->getElementsByTagName('path') as $path) {
            $stroke = strtolower($path->getAttribute('stroke') ?: $path->parentNode->getAttribute('stroke'));
            $this->assertSame(self::COLOUR, $stroke, 'every path must have an explicit stroke ' . self::COLOUR);
        }
    }

    public function testFaviconHasNoScriptOrExternalReferences(): void
    {
        $doc = $this->favicon();

        $this->assertSame(0, $doc->getElementsByTagName('script')->length);
        $this->assertSame(0, $doc->getElementsByTagName('foreignObject')->length);
        // The xmlns declaration is required for a standalone SVG and is a name, not a reference.
        $svgText = str_replace(' xmlns="http://www.w3.org/2000/svg"', '', (string) file_get_contents(self::PUBLIC_DIR . self::FAVICON));
        $this->assertDoesNotMatchRegularExpression('/<!ENTITY|<!DOCTYPE|https?:\/\/|xlink:href|\bhref=|on[a-z]+\s*=/i', $svgText);
    }

    public function testLoginPageLinksFavicon(): void
    {
        $response = $this->app->handle($this->buildRequest('GET', '/accounts/login/'));

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertFaviconLink($response->body(), 'GET /accounts/login/');
    }

    public function testRootPageLinksFavicon(): void
    {
        $response = $this->app->handle($this->buildRequest('GET', '/', [], '', ['session' => $this->cookieOf('alice')]));

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertFaviconLink($response->body(), 'GET /');
    }

    public function testNoteUrlPageLinksFavicon(): void
    {
        $note = $this->insertNote('Mine', null, $this->aliceId, 'body');

        $response = $this->app->handle($this->buildRequest('GET', "/notes/$note/", [], '', ['session' => $this->cookieOf('alice')]));

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertFaviconLink($response->body(), 'GET /notes/{uuid}/');
    }
}
