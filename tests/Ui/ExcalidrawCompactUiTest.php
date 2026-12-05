<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/** Drawings at the compact layout (600px, docs/adr/0008): overlay closes, editable, no view buttons (point 10). */
final class ExcalidrawCompactUiTest extends ExcalidrawUiTestCase
{
    /** At 600px the sidebar is an overlay: open it so the tree rows are clickable. */
    private function openAppAt(int $width): void
    {
        $this->page->page->setViewportSize($width, 800);
        $this->openApp();
        $this->page->click('#btn-sidebar');
        $this->page->waitForFunction('document.getElementById("sidebar").getClientRects().length > 0');
    }

    public function testDrawingOpensOverlayClosedAndIsEditable(): void
    {
        Note::create(owner: $this->user, title: 'Board', body: '', type: 'excalidraw');
        $this->openAppAt(600);

        $this->openDrawing('Board');
        $this->page->waitForFunction('document.getElementById("sidebar").getClientRects().length === 0');

        $this->drawRectangle();
        $this->page->click('#btn-save');
        $this->page->waitForFunction('document.getElementById("status").textContent === "Saved"');
        $this->assertCount(1, $this->elementIds(Note::get(title: 'Board')));
    }

    public function testNoViewModeButtonsForDrawingAtCompactWidth(): void
    {
        Note::create(owner: $this->user, title: 'Board', body: '', type: 'excalidraw');
        $this->openAppAt(600);
        $this->openDrawing('Board');

        $this->assertSame(0, $this->elementCount('#btn-view-split'));
        $this->assertFalse($this->visible('#btn-view-split'));
        $this->assertFalse($this->visible('#btn-scroll-sync'));
        $this->assertSame(0, $this->elementCount('#toolbar-type > *'));
    }

    public function testCtrlSaveAndEscapeInsideCanvasAtCompactWidth(): void
    {
        $board = Note::create(owner: $this->user, title: 'Board', body: '', type: 'excalidraw');
        $this->openAppAt(600);
        $this->openDrawing('Board');
        $this->drawRectangle();

        $this->page->keyboard()->press(self::mod() . '+s');
        $this->page->waitForFunction('document.getElementById("status").textContent === "Saved"');
        $this->assertCount(1, $this->elementIds($board));

        $this->page->keyboard()->press('Escape');
        $this->assertTrue($this->isSelected('Board'));
    }
}
