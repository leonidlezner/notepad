<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

final class TreeUiTest extends UiTestCase
{
    public function testNewFolderAndNoteInsideSelectedFolder(): void
    {
        $this->openApp();
        $this->promptAnswer = 'Projects';
        $this->page->click('#btn-new-folder');
        $this->row('Projects')->waitFor();
        $folder = Folder::get(name: 'Projects');
        $this->assertNull($folder->parentId);

        $this->page->click('#btn-new-note');
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->assertSame($folder->id, Note::get()->folderId);
    }

    public function testNewNoteWithNoteSelectedGoesToItsFolder(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Existing', folder: $folder);
        $this->openApp();
        $this->row('F')->locator('.icon-chevron')->click();
        $this->row('Existing')->click();
        $this->page->click('#btn-new-note');
        $this->page->waitForFunction('document.querySelectorAll("#tree .row").length === 3');
        $this->assertSame(2, Note::count(folder: $folder));
    }

    public function testNewNoteWithoutSelectionGoesToRoot(): void
    {
        $this->openApp();
        $this->page->click('#btn-new-note');
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->assertNull(Note::get()->folderId);
    }

    public function testNestedFoldersViaUi(): void
    {
        $this->openApp();
        $this->promptAnswer = 'Outer';
        $this->page->click('#btn-new-folder');
        $this->row('Outer')->waitFor();
        $this->promptAnswer = 'Inner';
        $this->page->click('#btn-new-folder');
        $this->row('Inner')->waitFor();
        $this->assertSame('Outer', Folder::get(name: 'Inner')->parent()->name);
    }

    public function testFolderExpandAndCollapse(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        $this->assertSame(0, $this->row('Inside')->count());
        $this->row('F')->locator('.icon-chevron')->click();
        $this->assertSame(1, $this->row('Inside')->count());
        $this->row('F')->locator('.icon-chevron')->click();
        $this->assertSame(0, $this->row('Inside')->count());
    }

    public function testClickNameOnCollapsedFolderSelectsAndKeepsCollapsed(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        $this->row('F')->locator('.label')->click();
        $this->page->waitForFunction('document.querySelector("#tree .row.selected") !== null');
        $this->assertTrue($this->isSelected('F'));
        $this->assertSame(0, $this->row('Inside')->count());
    }

    public function testClickNameOnExpandedFolderSelectsAndKeepsExpanded(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        $this->row('F')->locator('.icon-chevron')->click();
        $this->assertSame(1, $this->row('Inside')->count());
        $this->row('Inside')->waitFor();
        $this->row('F')->locator('.label')->click();
        $this->page->waitForFunction('document.querySelector("#tree .row.selected") !== null');
        $this->assertTrue($this->isSelected('F'));
        $this->assertSame(1, $this->row('Inside')->count());
    }

    public function testClickChevronTogglesWithoutNeedingSelection(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        $this->row('F')->locator('.icon-chevron')->click();
        $this->row('Inside')->waitFor();
        $this->assertSame(1, $this->row('Inside')->count());
        $this->row('F')->locator('.icon-chevron')->click();
        $this->page->waitForFunction('document.querySelectorAll("#tree .row").length === 1');
        $this->assertSame(0, $this->row('Inside')->count());
    }

    public function testDoubleClickFolderRowTogglesExactlyOnce(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        $this->row('F')->dblclick();
        $this->row('Inside')->waitFor();
        $this->assertSame(1, $this->row('Inside')->count());
        $this->assertTrue($this->isSelected('F'));
        $this->row('F')->dblclick();
        $this->page->waitForFunction('document.querySelectorAll("#tree .row").length === 1');
        $this->assertSame(0, $this->row('Inside')->count());
    }

    public function testCreatingNoteInCollapsedSelectedFolderExpandsIt(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        $this->row('F')->locator('.label')->click();
        $this->assertSame(0, $this->row('Inside')->count());
        $this->page->click('#btn-new-note');
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->assertSame(1, $this->row('Inside')->count());
        $this->assertSame(2, Note::count(folder: $folder));
    }

    public function testRenameFolder(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Old');
        $this->openApp();
        $this->row('Old')->click();
        $this->promptAnswer = 'Renamed';
        $this->page->click('#btn-rename');
        $this->row('Renamed')->waitFor();
        $folder->refreshFromDb();
        $this->assertSame('Renamed', $folder->name);
    }

    public function testRenameDisabledForNoteSelectionAndNothingSelected(): void
    {
        Note::create(owner: $this->user, title: 'N');
        $this->openApp();
        $this->assertTrue($this->page->locator('#btn-rename')->isDisabled());
        $this->assertTrue($this->page->locator('#btn-delete')->isDisabled());
        $this->row('N')->click();
        $this->assertTrue($this->page->locator('#btn-rename')->isDisabled());
        $this->assertTrue($this->page->locator('#btn-delete')->isEnabled());
    }

    public function testDeleteNoteWithConfirmation(): void
    {
        Note::create(owner: $this->user, title: 'Doomed');
        $this->openApp();
        $this->row('Doomed')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->click('#btn-delete');
        $this->page->waitForSelector('#editor[hidden]', ['state' => 'attached']);
        $this->row('Doomed')->waitFor(['state' => 'detached']);
        $this->assertSame(0, Note::count(deleted_at: null));
        $this->assertSame(1, Note::count(binned: true));
        $this->assertSame(0, $this->row('Doomed')->count());
        $this->assertStringContainsString('Doomed', $this->lastDialogMessage());
    }

    public function testCancelledDeleteKeepsNote(): void
    {
        Note::create(owner: $this->user, title: 'Safe');
        $this->openApp();
        $this->row('Safe')->click();
        $this->dialogAccept = false;
        $this->page->click('#btn-delete');
        $this->waitForDialog();
        $this->assertSame(1, Note::count());
        $this->assertSame(1, $this->row('Safe')->count());
    }

    public function testDeleteFolderCascadesAndConfirmationShowsCounts(): void
    {
        $outer = Folder::create(owner: $this->user, name: 'Outer');
        $inner = Folder::create(owner: $this->user, name: 'Inner', parent: $outer);
        Note::create(owner: $this->user, title: 'A', folder: $outer);
        Note::create(owner: $this->user, title: 'B', folder: $inner);
        Note::create(owner: $this->user, title: 'Keep');
        $this->openApp();
        $this->row('Outer')->click();
        $this->page->click('#btn-delete');
        $this->page->waitForFunction('document.querySelectorAll("#tree .row").length === 1');
        $message = $this->lastDialogMessage();
        $this->assertStringContainsString('2 item(s)', $message);
        $this->assertStringContainsString('1 subfolder(s)', $message);
        $this->assertSame(0, Folder::count(deleted_at: null));
        $this->assertSame(['Keep'], Note::column('title', deleted_at: null));
    }

    public function testDeletingFolderClosesOpenNoteInside(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        $this->row('F')->locator('.icon-chevron')->click();
        $this->row('Inside')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->row('F')->locator('.label')->click();
        $this->page->click('#btn-delete');
        $this->page->waitForSelector('#editor[hidden]', ['state' => 'attached']);
        $this->assertSame(0, Note::count(deleted_at: null));
    }
}
