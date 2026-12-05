<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/** Excalidraw assets are loaded on the first drawing only, with the ?v= version, and nothing leaves the origin (point 3). */
final class ExcalidrawLazyLoadUiTest extends ExcalidrawUiTestCase
{
    public function testMarkdownNoteRequestsNoExcalidrawFiles(): void
    {
        Note::create(owner: $this->user, title: 'Text', body: 'x');
        $this->openApp();

        $this->row('Text')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->settle();

        $this->assertSame(0, $this->excalidrawRequests('excalidraw.bundle.js'));
        $this->assertSame(0, $this->excalidrawRequests('excalidraw.bundle.css'));
    }

    public function testBundleAndStylesheetLoadOnceOnFirstDrawing(): void
    {
        Note::create(owner: $this->user, title: 'A', body: '', type: 'excalidraw');
        Note::create(owner: $this->user, title: 'B', body: '', type: 'excalidraw');
        $this->openApp();

        $this->openDrawing('A');
        $this->assertSame(1, $this->excalidrawRequests('excalidraw.bundle.js'));
        $this->assertSame(1, $this->excalidrawRequests('excalidraw.bundle.css'));
        $this->assertSame(1, (int) $this->page->evaluate(
            '() => performance.getEntriesByType("resource").filter((e) => /excalidraw\.bundle\.js\?v=\d+$/.test(e.name)).length'
        ));

        $this->openDrawing('B');
        $this->assertSame(1, $this->excalidrawRequests('excalidraw.bundle.js'), 'a second drawing requests nothing new');
        $this->assertSame(1, $this->excalidrawRequests('excalidraw.bundle.css'));
    }

    public function testDrawingLoadsOnlyFromOwnOrigin(): void
    {
        Note::create(owner: $this->user, title: 'A', body: '', type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('A');
        $this->settle();

        $foreign = $this->page->evaluate(
            '(base) => performance.getEntriesByType("resource").map((e) => e.name).filter((n) => !n.startsWith(base))',
            self::$baseUrl,
        );
        $this->assertSame([], $foreign, 'no request may leave the app origin (no CDN, no fonts from the web)');
    }
}
