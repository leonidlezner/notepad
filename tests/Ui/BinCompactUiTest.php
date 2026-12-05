<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * Bin in the compact layout (< 768px, docs/issues/trash-bin.md UI level criterion 9): the bin lives
 * inside the sidebar overlay, restoring keeps the overlay open, opening a binned note closes it.
 */
final class BinCompactUiTest extends BinUiTestCase
{
    private function openAppAt(int $width): void
    {
        $this->page->page->setViewportSize($width, 800);
        $this->openApp();
    }

    private function toggleOverlay(): void
    {
        $this->page->click('#btn-sidebar');
        $this->page->waitForFunction('document.getElementById("sidebar").getClientRects().length > 0');
    }

    public function testBinIsInsideTheOverlayAtCompactWidth(): void
    {
        Note::create(owner: $this->user, title: 'Gone', deletedAt: self::T_NEW);
        $this->openAppAt(600);
        $this->assertFalse($this->visible('#bin-list'), 'the bin is hidden while the overlay is closed');

        $this->toggleOverlay();

        $this->assertTrue($this->visible('#bin-list'), 'the bin is visible with the overlay open');
        $this->assertTrue($this->visible('#bin-list .bin-row'));
    }

    public function testRestoreInsideOverlayKeepsOverlayOpen(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', deletedAt: self::T_NEW);
        $this->openAppAt(600);
        $this->toggleOverlay();

        $this->binRow('Alpha')->locator('.btn-restore')->click();
        $this->row('Alpha')->waitFor();

        $this->assertFalse((bool) $this->page->evaluate('() => document.getElementById("sidebar").hasAttribute("inert")'), 'restore must not close the overlay');
        $this->assertTrue($this->visible('#tree'));
        $this->assertTrue($this->row('Alpha')->isVisible());
        $this->assertSame('0', $this->binCount());
    }

    public function testOpeningBinnedNoteClosesOverlay(): void
    {
        Note::create(owner: $this->user, title: 'Gone', body: 'Old body', deletedAt: self::T_NEW);
        $this->openAppAt(600);
        $this->toggleOverlay();

        $this->binRow('Gone')->locator('.label')->click();

        $this->page->waitForFunction('document.getElementById("sidebar").hasAttribute("inert")', null, 2000);
        $this->page->waitForFunction('document.getElementById("title").value === "Gone"');
        $this->page->waitForFunction(self::BANNER_SHOWN);
        $this->assertTrue($this->titleReadOnly());
    }

    public function testRestoreButtonIsTouchSized(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', deletedAt: self::T_NEW);
        $this->openAppAt(600);
        $this->toggleOverlay();

        $size = $this->page->evaluate(
            '() => { const r = document.querySelector("#bin-list .btn-restore").getBoundingClientRect(); return [r.width, r.height]; }'
        );
        $this->assertGreaterThanOrEqual(40, $size[0], 'restore button must be at least 40px wide');
        $this->assertGreaterThanOrEqual(40, $size[1], 'restore button must be at least 40px high');
    }
}
