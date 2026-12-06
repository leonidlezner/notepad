<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * php -S through public/router.php must send Cache-Control: no-cache on /static/ files, so nested ES
 * module imports (which cannot carry a ?v= version) are revalidated on every load.
 */
final class StaticCacheControlUiTest extends UiTestCase
{
    private const FILES = [
        '/static/notes/js/main.js',
        '/static/notes/js/documents.js',
        '/static/notes/style.css',
    ];

    /** @return array<string, string|null> cache-control header by path, read from the browser's fetch() */
    private function cacheControlHeaders(): array
    {
        $paths = json_encode(self::FILES);
        return $this->page->evaluate(
            "async () => {
                const out = {};
                for (const p of $paths) {
                    const r = await fetch(p, { cache: 'no-store' });
                    out[p] = r.headers.get('cache-control');
                }
                return out;
            }"
        );
    }

    public function testStaticFilesAreSentNoCache(): void
    {
        $this->page->goto(self::$baseUrl . '/accounts/login/');

        $headers = $this->cacheControlHeaders();

        foreach (self::FILES as $path) {
            $this->assertSame('no-cache', $headers[$path] ?? null, "$path must send Cache-Control: no-cache");
        }
    }

    public function testAppStillOpensNoteAfterStaticHeaderCheck(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'alpha body');
        $this->page->goto(self::$baseUrl . '/accounts/login/');
        $this->cacheControlHeaders();

        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');

        $this->assertSame('Alpha', $this->page->inputValue('#title'));
        $this->assertSame('alpha body', $this->bodyText());
    }
}
