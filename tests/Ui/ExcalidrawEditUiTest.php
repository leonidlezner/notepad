<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/** Editing, saving, dirty detection, drafts, conflicts and keyboard for drawings (Step 2 contract, points 4-6). */
final class ExcalidrawEditUiTest extends ExcalidrawUiTestCase
{
    public function testOpeningRectangleDrawingIsNotDirty(): void
    {
        $board = Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();

        $this->openDrawing('Board');
        $this->settle();

        $this->assertFalse($this->saveEnabled());
        $this->assertSame(0, $this->elementCount('#tree .dot'));
        $this->assertSame(self::RECT_SCENE, $this->storedBody($board), 'opening must not write');
    }

    public function testDrawingRectangleMakesDrawingDirtyWithinHalfASecond(): void
    {
        Note::create(owner: $this->user, title: 'Board', body: '', type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('Board');

        $this->drawRectangle();

        $this->page->waitForFunction("!document.getElementById('btn-save').disabled", null, 1000);
        $this->page->waitForSelector('#tree .dot', ['timeout' => 1000]);
        $this->assertTrue($this->saveEnabled());
    }

    public function testSaveStoresCanonicalSceneJson(): void
    {
        $board = Note::create(owner: $this->user, title: 'Board', body: '', type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('Board');
        $this->drawRectangle();
        $this->page->click('#btn-save');
        $this->page->waitForFunction('document.getElementById("status").textContent === "Saved"');

        $scene = $this->storedScene($board);
        $this->assertSame('excalidraw', $scene['type']);
        $this->assertSame(2, $scene['version']);
        $this->assertIsArray($scene['elements']);
        $this->assertGreaterThanOrEqual(1, count($scene['elements']));
        $keys = array_keys($scene['appState']);
        sort($keys);
        $this->assertSame(['gridSize', 'viewBackgroundColor'], $keys);
        $this->assertSame('#f8f9fa', $scene['appState']['viewBackgroundColor'], 'a new drawing starts with the default background');
        $this->assertSame([], $scene['files']);
    }

    public function testReopenedSavedDrawingIsNotDirtyAndBodyUnchanged(): void
    {
        $board = Note::create(owner: $this->user, title: 'Board', body: '', type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('Board');
        $this->drawRectangle();
        $this->page->click('#btn-save');
        $this->page->waitForFunction('document.getElementById("status").textContent === "Saved"');
        $saved = $this->storedBody($board);

        $this->reloadApp();
        $this->openDrawing('Board');
        $this->settle();

        $this->assertFalse($this->saveEnabled());
        $this->assertSame(0, $this->elementCount('#tree .dot'));
        $this->assertSame($saved, $this->storedBody($board));
    }

    public function testPanZoomAndSelectionDoNotMakeDrawingDirty(): void
    {
        Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('Board');
        $box = $this->page->locator(self::CANVAS)->boundingBox();
        $mouse = $this->page->mouse();

        $mouse->move($box['x'] + 60, $box['y'] + 35);
        $mouse->down();
        $mouse->up();
        $this->page->keyboard()->down('Space');
        $mouse->move($box['x'] + 200, $box['y'] + 200);
        $mouse->down();
        $mouse->move($box['x'] + 260, $box['y'] + 240, ['steps' => 5]);
        $mouse->up();
        $this->page->keyboard()->up('Space');
        $mouse->move($box['x'] + 200, $box['y'] + 200);
        $mouse->wheel(0, 200);
        $this->page->keyboard()->down(self::mod());
        $mouse->wheel(0, -200);
        $this->page->keyboard()->up(self::mod());
        $this->settle();

        $this->assertFalse($this->saveEnabled());
        $this->assertSame(0, $this->elementCount('#tree .dot'));
    }

    public function testSavedElementsSurviveAndNewOneIsAdded(): void
    {
        $board = Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('Board');
        $this->drawRectangle();
        $this->page->click('#btn-save');
        $this->page->waitForFunction('document.getElementById("status").textContent === "Saved"');

        $ids = $this->elementIds($board);
        $this->assertCount(2, $ids);
        $this->assertContains('fixture-rect', $ids);
    }

    public function testEditIsDraftedAndOfferedAfterReload(): void
    {
        $board = Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('Board');
        $this->drawRectangle();
        $this->waitForDraft();

        $this->reloadApp();
        $this->page->waitForSelector(self::CANVAS);

        $this->assertSame('confirm', $this->dialogs[array_key_last($this->dialogs)][0]);
        $this->assertStringContainsString('newer unsaved version', $this->lastDialogMessage());
        $this->assertTrue($this->saveEnabled());
        $this->page->click('#btn-save');
        $this->page->waitForFunction('document.getElementById("status").textContent === "Saved"');
        $this->assertCount(2, $this->elementIds($board));
    }

    public function testUndoToSavedSceneClearsDirtyAndDraft(): void
    {
        Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('Board');
        $this->drawRectangle();
        $this->waitForDraft();

        $this->page->keyboard()->press(self::mod() . '+z');

        $this->page->waitForFunction("document.getElementById('btn-save').disabled", null, 2000);
        $this->page->waitForFunction('Object.keys(localStorage).filter(k => k.includes(":draft:")).length === 0', null, 2000);
        $this->assertSame(0, $this->elementCount('#tree .dot'));
    }

    public function testSwitchingFromDirtyDrawingAsksForDiscardAndKeepsIt(): void
    {
        Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        Note::create(owner: $this->user, title: 'Other', body: 'other');
        $this->openApp();
        $this->openDrawing('Board');
        $this->drawRectangle();
        $this->waitForDraft();
        $this->dialogAccept = false;

        $this->row('Other')->click();
        $this->settle();

        $this->assertSame('confirm', $this->dialogs[array_key_last($this->dialogs)][0]);
        $this->assertSame('Board', $this->page->inputValue('#title'));
        $this->assertTrue($this->visible(self::CANVAS));
    }

    public function testConflictOnSaveShowsDialog(): void
    {
        $board = Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('Board');
        $board->refreshFromDb();
        $board->title = 'Changed elsewhere';
        $board->save();
        $this->drawRectangle();

        $this->page->click('#btn-save');
        $this->page->waitForFunction("document.getElementById('btn-save').disabled");

        $this->assertStringContainsString('changed on the server', $this->lastDialogMessage());
        $this->assertCount(2, $this->elementIds($board));
    }

    public function testCtrlSaveWorksWithFocusInsideCanvas(): void
    {
        $board = Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('Board');
        $this->drawRectangle();

        $this->page->keyboard()->press(self::mod() . '+s');

        $this->page->waitForFunction('document.getElementById("status").textContent === "Saved"');
        $this->assertCount(2, $this->elementIds($board));
    }

    public function testEscapeInsideCanvasKeepsTreeSelection(): void
    {
        Note::create(owner: $this->user, title: 'Board', body: self::RECT_SCENE, type: 'excalidraw');
        $this->openApp();
        $this->openDrawing('Board');
        $box = $this->page->locator(self::CANVAS)->boundingBox();
        $this->page->mouse()->click($box['x'] + 500, $box['y'] + 400);

        $this->page->keyboard()->press('Escape');

        $this->assertTrue($this->isSelected('Board'));
    }
}
