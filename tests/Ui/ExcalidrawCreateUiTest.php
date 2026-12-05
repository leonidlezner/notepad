<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/** "New drawing" button, creation rules and opening drawings (Step 2 contract, points 1, 2, 12). */
final class ExcalidrawCreateUiTest extends ExcalidrawUiTestCase
{
    public function testNewDrawingButtonSitsBetweenNewNoteAndNewFolder(): void
    {
        $this->openApp();

        $this->assertSame(1, $this->elementCount('#toolbar-create #btn-new-drawing'));
        $this->assertTrue($this->precedes('btn-new-note', 'btn-new-drawing'));
        $this->assertTrue($this->precedes('btn-new-drawing', 'btn-new-folder'));
        $this->assertSame('New drawing', $this->page->locator('#btn-new-drawing')->getAttribute('aria-label'));
        $this->assertSame('New drawing', $this->page->locator('#btn-new-drawing')->getAttribute('title'));
    }

    public function testNewDrawingInSelectedFolderIsUntitledAndOpened(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        $this->openApp();
        $this->row('F')->click();

        $this->page->click('#btn-new-drawing');
        $this->page->waitForFunction('document.getElementById("title").value === "Untitled"');
        $this->page->waitForSelector(self::CANVAS);

        $drawing = Note::get(title: 'Untitled');
        $this->assertSame('excalidraw', $drawing->type);
        $this->assertSame($folder->id, $drawing->folderId);
        $this->assertSame('', $drawing->body);
        $this->assertSame('/notes/' . $drawing->id . '/', $this->path());
        $this->assertSame(1, $this->elementCount('#tree .row svg.icon-drawing'));
        $this->page->waitForFunction('document.activeElement && document.activeElement.id === "title"');
    }

    public function testNewDrawingWithoutSelectionGoesToRoot(): void
    {
        $this->openApp();

        $this->page->click('#btn-new-drawing');
        $this->page->waitForSelector(self::CANVAS);

        $this->assertNull(Note::get(title: 'Untitled')->folderId);
    }

    public function testNewDrawingIsNotDirty(): void
    {
        $this->openApp();
        $this->page->click('#btn-new-drawing');
        $this->page->waitForSelector(self::CANVAS);
        $this->settle();

        $this->assertFalse($this->saveEnabled());
        $this->assertSame(0, $this->elementCount('#tree .dot'));
    }

    public function testNewDrawingFailureShowsCreateDocumentMessage(): void
    {
        $this->openApp();
        $this->page->evaluate(<<<'JS'
        () => {
          const realFetch = window.fetch;
          window.fetch = (url, options) => (options && options.method === 'POST' && String(url).includes('/api/notes/'))
            ? Promise.resolve(new Response('{"error":"boom"}', { status: 500, headers: { 'Content-Type': 'application/json' } }))
            : realFetch(url, options);
        }
        JS);

        $this->page->click('#btn-new-drawing');
        $this->page->waitForFunction('document.getElementById("status").textContent === "Could not create the document"');

        $this->assertSame(0, Note::count(title: 'Untitled'));
    }

    public function testOpeningDrawingShowsCanvasAndHidesMarkdownContainer(): void
    {
        Note::create(owner: $this->user, title: 'Text', body: 'x');
        Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();
        $this->openDrawingAfterNote();

        $this->assertTrue($this->visible('#editor'));
        $this->assertTrue($this->visible(self::DRAWING));
        $this->assertTrue($this->visible(self::ROOT));
        $this->assertSame(1, $this->elementCount(self::CANVAS));
        $this->assertFalse($this->visible('#document-content .type-content[data-type="markdown"]'));
    }

    private function openDrawingAfterNote(): void
    {
        $this->row('Text')->click();
        $this->page->waitForFunction('document.getElementById("title").value === "Text"');
        $this->page->waitForSelector('#editor-host .cm-content');
        $this->openDrawing('Board');
    }

    public function testDrawingHasNoMarkdownButtonsAndNoteBringsThemBack(): void
    {
        Note::create(owner: $this->user, title: 'Text', body: 'x');
        Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();
        $this->openDrawingAfterNote();

        $this->assertSame(0, $this->elementCount('#btn-scroll-sync'));
        $this->assertSame(0, $this->elementCount('#btn-view-editor'));
        $this->assertSame(0, $this->elementCount('#btn-view-preview'));
        $this->assertSame(0, $this->elementCount('#toolbar-type > *'));

        $this->row('Text')->click();
        $this->page->waitForFunction('document.getElementById("title").value === "Text"');
        $this->page->waitForSelector('#btn-view-editor', ['state' => 'attached']);
        $this->assertTrue($this->visible('#btn-view-editor'));
        $this->assertFalse($this->visible(self::DRAWING));
    }

    public function testBackAndForwardSwitchBetweenNoteAndDrawing(): void
    {
        Note::create(owner: $this->user, title: 'Text', body: 'x');
        Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();
        $this->openDrawingAfterNote();

        $this->page->evaluate('() => history.back()');
        $this->page->waitForFunction('document.getElementById("title").value === "Text"');
        $this->assertTrue($this->visible('#btn-view-editor'));
        $this->assertFalse($this->visible(self::DRAWING));

        $this->page->evaluate('() => history.forward()');
        $this->page->waitForFunction('document.getElementById("title").value === "Board"');
        $this->page->waitForSelector(self::CANVAS);
        $this->assertTrue($this->visible(self::DRAWING));
    }

    public function testDeepLinkOpensDrawing(): void
    {
        $board = Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();

        $this->page->goto(self::$baseUrl . '/notes/' . $board->id . '/');
        $this->page->waitForSelector(self::CANVAS);

        $this->assertSame('Board', $this->page->inputValue('#title'));
        $this->assertTrue($this->visible(self::DRAWING));
        $this->assertSame('Board – Notebook', $this->docTitle());
    }

    public function testEmptyDrawingOpensEmptyCanvasWithoutErrors(): void
    {
        Note::create(owner: $this->user, title: 'Empty', body: '', type: 'excalidraw');
        $this->openApp();

        $this->openDrawing('Empty');
        $this->settle();

        $this->assertSame(1, $this->elementCount(self::CANVAS));
        $this->assertFalse($this->saveEnabled());
        $this->assertSame([], $this->page->pageErrors());
    }
}
