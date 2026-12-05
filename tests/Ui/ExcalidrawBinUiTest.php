<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/** Drawings in the bin: confirm wording, icon, read-only view, restore, mixed folder delete (point 8, 9). */
final class ExcalidrawBinUiTest extends ExcalidrawUiTestCase
{
    private function openBinnedDrawing(string $title): void
    {
        $this->binRow($title)->locator('.label')->click();
        $this->page->waitForFunction('document.getElementById("title").value === ' . json_encode($title));
        $this->page->waitForSelector(self::CANVAS);
    }

    private function assertReadOnly(): void
    {
        $this->assertTrue((bool) $this->page->evaluate(self::BANNER_SHOWN), 'banner shown');
        $this->assertStringContainsString('Deleted', $this->page->locator('#bin-banner')->innerText());
        $this->assertTrue($this->titleReadOnly());
        $this->assertFalse($this->visible(self::RECT_TOOL), 'the drawing toolbar is not available in view mode');
        $this->assertTrue($this->page->locator('#btn-save')->isDisabled());
        $this->assertTrue($this->page->locator('#btn-delete')->isDisabled() || !$this->visible('#btn-delete'));
    }

    public function testDeleteDrawingAsksForDrawingWording(): void
    {
        Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('Board');

        $this->page->click('#btn-delete');
        $this->binRow('Board')->waitFor();

        $this->assertSame('Move the drawing "Board" to the bin?', $this->lastDialogMessage());
    }

    public function testBinnedDrawingShowsDrawingIcon(): void
    {
        Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw', deletedAt: self::T_NEW);
        $this->openApp();

        $this->assertSame(1, $this->binRow('Board')->locator('svg.icon-drawing')->count());
    }

    public function testBinnedDrawingOpensReadOnly(): void
    {
        Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw', deletedAt: self::T_NEW);
        $this->openApp();

        $this->openBinnedDrawing('Board');

        $this->assertReadOnly();
    }

    public function testBinnedDrawingDeepLinkOpensReadOnly(): void
    {
        $board = Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw', deletedAt: self::T_NEW);
        $this->openApp();

        $this->page->goto(self::$baseUrl . '/notes/' . $board->id . '/');
        $this->page->waitForSelector(self::CANVAS);

        $this->assertReadOnly();
        $this->assertSame('/notes/' . $board->id . '/', $this->path());
    }

    public function testRestoreMakesDrawingEditableAgain(): void
    {
        $board = Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw', deletedAt: self::T_NEW);
        $this->openApp();
        $this->binRow('Board')->locator('.btn-restore')->click();
        $this->row('Board')->waitFor();

        $this->openDrawing('Board');

        $this->assertFalse($this->titleReadOnly());
        $this->assertTrue($this->visible(self::RECT_TOOL));
        $this->assertSame(1, $this->elementCount('#tree .row svg.icon-drawing'));
        $board->refreshFromDb();
        $this->assertSame('excalidraw', $board->type);
        $this->assertSame(self::RECT_SCENE, $board->body);
    }

    public function testFolderDeleteCountsDrawingsAsItems(): void
    {
        $folder = \Notebook\Tests\Ui\Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'A', folder: $folder);
        Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, folder: $folder, type: 'excalidraw');
        $this->openApp();
        $this->row('F')->click();

        $this->page->click('#btn-delete');
        $this->binRow('F')->waitFor();

        $this->assertSame(
            "Move the folder \"F\" and everything in it to the bin?\n\n2 item(s) and 0 subfolder(s) will be moved.",
            $this->lastDialogMessage(),
        );
        $types = Note::column('type', binned: true);
        sort($types);
        $this->assertSame(['excalidraw', 'markdown'], $types);
    }
}
