<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

// A restored note replaces the stored selection and becomes the anchor (docs/issues/select-open-note-on-reload.md).
final class RestoreSelectionOnReloadUiTest extends SelectionUiTestCase
{
    private function reloadTree(): void
    {
        $this->page->reload();
        $this->page->waitForSelector('#tree .row');
    }

    private function waitForEditor(): void
    {
        $this->page->waitForSelector('#editor:not([hidden])');
    }

    private function openTitle(): string
    {
        return $this->page->inputValue('#title');
    }

    public function test01OpenNoteBecomesSelectionAfterReloadWhenFolderWasSelected(): void
    {
        $x = Folder::create(owner: $this->user, name: 'X');
        Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'A', body: 'a text', folder: $x);
        $this->openApp();
        $this->row('X')->locator('.icon-chevron')->click();
        $this->row('A')->click();
        $this->waitForEditor();
        $this->row('F')->click();
        $this->page->waitForTimeout(100);
        $this->assertTrue($this->isSelected('F'));

        $this->reloadTree();
        $this->row('A')->waitFor();
        $this->page->waitForFunction('document.querySelectorAll("#tree .row.selected").length === 1');
        $this->assertSame(['A'], $this->selectedNames());
        $this->assertFalse($this->isSelected('F'));
        $this->waitForEditor();
        $this->assertSame('A', $this->openTitle());
        $this->assertSame('a text', $this->bodyText());
    }

    public function test02MultiSelectionWithOpenNoteIsReducedToNoteAfterReload(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'A', body: 'a');
        Note::create(owner: $this->user, title: 'B', body: 'b');
        $this->openApp();
        $this->row('A')->click();
        $this->waitForEditor();
        $this->ctrlClick('F');
        $this->ctrlClick('B');
        $this->page->waitForTimeout(100);
        $this->assertCount(3, $this->selectedNames());
        $open = $this->openTitle();

        $this->reloadTree();
        $this->row('A')->waitFor();
        $this->page->waitForFunction('document.querySelectorAll("#tree .row.selected").length === 1');
        $this->assertSame([$open], $this->selectedNames());
        $this->assertFalse($this->isSelected('F'));
        $this->waitForEditor();
        $this->assertSame($open, $this->openTitle());
    }

    public function test03UrlNoteReplacesStoredSelectionAfterReload(): void
    {
        Note::create(owner: $this->user, title: 'A', body: 'a');
        $b = Note::create(owner: $this->user, title: 'B', body: 'b');
        Folder::create(owner: $this->user, name: 'F');
        $this->openApp();
        $this->row('A')->click();
        $this->waitForEditor();
        $this->row('F')->click();
        $this->page->waitForTimeout(100);

        $this->page->goto(self::$baseUrl . '/notes/' . $b->id . '/');
        $this->waitForEditor();
        $this->page->waitForFunction('document.querySelectorAll("#tree .row.selected").length === 1');
        $this->assertSame(['B'], $this->selectedNames());
        $this->assertSame('B', $this->openTitle());
        $this->assertFalse($this->isSelected('A'));
        $this->assertFalse($this->isSelected('F'));
    }

    public function test04FolderSelectionStaysWhenNoNoteIsOpen(): void
    {
        Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'A', body: 'a');
        $this->openApp();
        $this->row('F')->click();
        $this->page->waitForTimeout(100);

        $this->reloadTree();
        $this->row('F')->waitFor();
        $this->page->waitForTimeout(200);
        $this->assertSame(['F'], $this->selectedNames());
        $this->assertTrue($this->page->locator('#editor')->isHidden());
    }

    public function test05DeletedStoredNoteLeavesStoredFolderSelectedWithoutErrors(): void
    {
        $a = Note::create(owner: $this->user, title: 'A', body: 'a');
        Folder::create(owner: $this->user, name: 'F');
        $this->openApp();
        $this->row('A')->click();
        $this->waitForEditor();
        $this->ctrlClick('F');
        $this->page->waitForTimeout(100);

        $a->delete();
        $this->page->page->clearPageErrors();
        $this->reloadTree();
        $this->row('F')->waitFor();
        $this->page->waitForTimeout(300);
        $this->assertSame([], $this->page->pageErrors());
        $this->assertSame(['F'], $this->selectedNames());
        $this->assertTrue($this->page->locator('#editor')->isHidden());
    }

    public function test06AncestorsOfRestoredNoteAreExpanded(): void
    {
        $outer = Folder::create(owner: $this->user, name: 'Outer');
        $inner = Folder::create(owner: $this->user, name: 'Inner', parent: $outer);
        Note::create(owner: $this->user, title: 'Deep', body: 'deep', folder: $inner);
        $this->openApp();
        $this->row('Outer')->locator('.icon-chevron')->click();
        $this->row('Inner')->waitFor();
        $this->row('Inner')->locator('.icon-chevron')->click();
        $this->row('Deep')->click();
        $this->waitForEditor();
        $this->page->waitForTimeout(100);

        $this->page->evaluate(
            'key => localStorage.setItem(key, "[]")',
            "notebook:{$this->user->id}:expanded",
        );
        $this->reloadTree();
        $this->row('Deep')->waitFor();
        $this->assertTrue($this->isSelected('Deep'));
        $this->assertSame(1, $this->row('Inner')->count());
    }

    public function test07ToolbarMatchesSingleSelectedNoteAfterReload(): void
    {
        Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'A', body: 'a');
        $this->openApp();
        $this->row('A')->click();
        $this->waitForEditor();
        $this->row('F')->click();
        $this->page->waitForTimeout(100);

        $this->reloadTree();
        $this->row('A')->waitFor();
        $this->waitForEditor();
        $this->page->waitForFunction('document.querySelectorAll("#tree .row.selected").length === 1');
        $this->assertTrue($this->page->locator('#btn-download')->isEnabled());
        $this->assertTrue($this->page->locator('#btn-rename')->isDisabled());
    }
}
