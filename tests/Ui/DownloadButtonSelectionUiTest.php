<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * Download is enabled only when the selection is exactly the open note.
 * See docs/issues/download-disabled-for-folder-selection.md.
 */
final class DownloadButtonSelectionUiTest extends SelectionUiTestCase
{
    private function openNote(string $title): Note
    {
        $note = Note::create(owner: $this->user, title: $title, body: "body of $title");
        $this->openApp();
        $this->row($title)->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        return $note;
    }

    private function downloadEnabled(): bool
    {
        return $this->page->locator('#btn-download')->isEnabled();
    }

    /** @return array<string, bool> disabled state of the buttons that must not change */
    private function otherControlStates(): array
    {
        return $this->page->evaluate(
            "() => ['btn-save', 'btn-scroll-sync', 'btn-view-editor', 'btn-view-split', 'btn-view-preview']"
            . '.reduce((acc, id) => { acc[id] = document.getElementById(id).disabled; return acc; }, {})'
        );
    }

    public function testOpenNoteEnablesDownload(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->assertTrue($this->downloadEnabled());
    }

    public function testClickingFolderDisablesDownloadAndKeepsNoteOpen(): void
    {
        Folder::create(owner: $this->user, name: 'Projects');
        $this->openNote('Alpha');
        $this->row('Projects')->locator('.label')->click();
        $this->page->waitForTimeout(100);
        $this->assertFalse($this->downloadEnabled(), 'Download must be disabled with a folder selected');
        $this->assertSame('Alpha', $this->page->inputValue('#title'));
    }

    public function testClickingOpenNoteAgainReEnablesDownload(): void
    {
        Folder::create(owner: $this->user, name: 'Projects');
        $this->openNote('Alpha');
        $this->row('Projects')->locator('.label')->click();
        $this->row('Alpha')->click();
        $this->page->waitForTimeout(100);
        $this->assertTrue($this->downloadEnabled());
    }

    public function testCtrlClickingSecondNoteDisablesDownload(): void
    {
        Note::create(owner: $this->user, title: 'Beta', body: 'b');
        $this->openNote('Alpha');
        $this->ctrlClick('Beta');
        $this->page->waitForTimeout(100);
        $this->assertSame(['Alpha', 'Beta'], $this->sortedSelectedNames());
        $this->assertFalse($this->downloadEnabled(), 'Download must be disabled with two notes selected');
    }

    public function testCtrlClickingFolderAddingToNoteDisablesDownload(): void
    {
        Folder::create(owner: $this->user, name: 'Projects');
        $this->openNote('Alpha');
        $this->ctrlClick('Projects');
        $this->page->waitForTimeout(100);
        $this->assertFalse($this->downloadEnabled(), 'Download must be disabled in a mixed selection');
    }

    public function testEscapeClearsSelectionDisablesDownload(): void
    {
        $this->openNote('Alpha');
        $this->page->keyboard()->press('Escape');
        $this->page->waitForTimeout(100);
        $this->assertSame([], $this->selectedNames());
        $this->assertFalse($this->downloadEnabled(), 'Download must be disabled with an empty selection');
    }

    public function testCtrlClickingOpenNoteToDeselectDisablesDownload(): void
    {
        $this->openNote('Alpha');
        $this->ctrlClick('Alpha');
        $this->page->waitForTimeout(100);
        $this->assertSame([], $this->selectedNames());
        $this->assertFalse($this->downloadEnabled(), 'Download must be disabled after deselecting the open note');
    }

    public function testReloadWithFolderSelectedAndNoNoteOpenDisablesDownload(): void
    {
        Folder::create(owner: $this->user, name: 'Projects');
        $this->openApp();
        $this->row('Projects')->locator('.label')->click();
        $this->page->waitForTimeout(100);
        $this->page->reload();
        $this->page->waitForSelector('#tree .row');
        $this->page->waitForFunction("() => document.querySelectorAll('#tree .row.selected').length === 1");
        $this->assertFalse($this->downloadEnabled(), 'Download must be disabled after reload with a folder selected');
    }

    public function testReloadWithOnlyOpenNoteSelectedEnablesDownload(): void
    {
        $this->openNote('Alpha');
        $this->page->reload();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->waitForFunction("() => document.querySelectorAll('#tree .row.selected').length === 1");
        $this->assertTrue($this->downloadEnabled());
    }

    public function testOtherControlStatesUnchangedByFolderSelection(): void
    {
        Folder::create(owner: $this->user, name: 'Projects');
        $this->openNote('Alpha');
        $before = $this->otherControlStates();
        $this->row('Projects')->locator('.label')->click();
        $this->page->waitForTimeout(100);
        $this->assertSame($before, $this->otherControlStates());
        $this->assertFalse($this->page->locator('#btn-view-editor')->isDisabled());
    }
}
