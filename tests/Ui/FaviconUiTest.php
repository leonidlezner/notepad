<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/** The favicon link resolves in the browser on the login page and the app page, without CSP violations. */
final class FaviconUiTest extends UiTestCase
{
    /** @return array{href: ?string, status: int, type: ?string} the browser's icon link and a fetch() of it */
    private function faviconFetch(): array
    {
        return $this->page->evaluate(
            "async () => {
                const link = document.querySelector('link[rel=icon]');
                if (!link) return { href: null, status: 0, type: null };
                const r = await fetch(link.href);
                return { href: link.getAttribute('href'), status: r.status, type: r.headers.get('content-type') };
            }"
        );
    }

    /** @return list<string> */
    private function cspErrors(): array
    {
        $csp = array_filter(
            $this->page->page->consoleMessages(['filter' => 'all']),
            static fn ($m) => $m->type() === 'error' && str_contains($m->text(), 'Content Security Policy'),
        );
        return array_values(array_map(static fn ($m) => $m->text(), $csp));
    }

    private function assertFaviconServed(string $page): void
    {
        $icon = $this->faviconFetch();

        $this->assertNotNull($icon['href'], "$page must have a link[rel=icon]");
        $this->assertStringStartsWith('/static/notes/favicon.svg?v=', (string) $icon['href'], $page);
        $this->assertSame(200, $icon['status'], "$page favicon must be served");
        $this->assertStringContainsString('image/svg+xml', (string) $icon['type'], "$page favicon content-type");
    }

    public function testLoginPageFaviconIsServedAsSvg(): void
    {
        $this->page->goto(self::$baseUrl . '/accounts/login/');

        $this->assertFaviconServed('login page');
    }

    public function testLoginPageHasNoCspViolations(): void
    {
        $this->page->goto(self::$baseUrl . '/accounts/login/');
        $this->faviconFetch();

        $this->assertSame([], $this->cspErrors());
    }

    public function testAppPageFaviconIsServedAsSvg(): void
    {
        $this->openApp();

        $this->assertFaviconServed('app page');
    }

    public function testAppPageHasNoCspViolations(): void
    {
        $this->openApp();
        $this->faviconFetch();

        $this->assertSame([], $this->cspErrors());
    }
}
