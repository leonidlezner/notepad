<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

final class SelectionUiTest extends SelectionUiTestCase
{
    public function testPlainClickSelectsOnlyThatItem(): void
    {
        Folder::create(owner: $this->user, name: 'Projects');
        Folder::create(owner: $this->user, name: 'Archive');
        $this->openApp();
        $this->row('Projects')->locator('.label')->click();
        $this->ctrlClick('Archive');
        $this->row('Projects')->locator('.label')->click();
        $this->assertSame(['Projects'], $this->selectedNames());
    }

    public function testCtrlClickNoteAddsToSelectionAndKeepsOpenNote(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        Note::create(owner: $this->user, title: 'Beta', body: 'b');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->ctrlClick('Beta');
        $this->assertSame(['Alpha', 'Beta'], $this->sortedSelectedNames());
        $this->assertSame('Alpha', $this->page->inputValue('#title'));
        $this->assertSame('a', $this->bodyText());
    }

    public function testCtrlClickTogglesItemOff(): void
    {
        Note::create(owner: $this->user, title: 'Alpha');
        Note::create(owner: $this->user, title: 'Beta');
        $this->openApp();
        $this->ctrlClick('Alpha');
        $this->ctrlClick('Beta');
        $this->ctrlClick('Alpha');
        $this->assertSame(['Beta'], $this->selectedNames());
    }

    public function testCtrlClickFolderDoesNotExpandIt(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Projects');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        $this->ctrlClick('Projects');
        $this->page->settle();
        $this->assertTrue($this->isSelected('Projects'));
        $this->assertSame(0, $this->row('Inside')->count());
    }

    public function testTwoQuickCtrlClicksOnFolderAreTwoTogglesNotDoubleClick(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Projects');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        [$x, $y] = $this->center($this->row('Projects')->locator('.label')->boundingBox());
        $this->page->keyboard()->down(self::mod());
        $this->page->mouse()->dblclick($x, $y);
        $this->page->keyboard()->up(self::mod());
        $this->page->settle();
        $this->assertFalse($this->isSelected('Projects'));
        $this->assertSame(0, $this->row('Inside')->count());
    }

    public function testShiftClickSelectsVisibleRangeAndReplacesSelection(): void
    {
        for ($i = 1; $i < 5; $i++) {
            Note::create(owner: $this->user, title: "N$i");
        }
        $this->openApp();
        $this->row('N2')->click();
        $this->shiftClick('N3');
        $this->page->settle();
        $this->assertSame(['N2', 'N3'], $this->sortedSelectedNames());
        $this->row('N1')->click();
        $this->shiftClick('N3');
        $this->assertSame(['N1', 'N2', 'N3'], $this->sortedSelectedNames());
        $this->assertFalse($this->isSelected('N4'));
    }

    public function testCtrlShiftClickAddsRangeToExistingSelection(): void
    {
        foreach (['A1', 'A2', 'A3', 'B1'] as $title) {
            Note::create(owner: $this->user, title: $title);
        }
        $this->openApp();
        $this->row('B1')->click();
        $this->ctrlClick('A1');
        $this->shiftClick('A3', ctrl: true);
        $this->assertSame(['A1', 'A2', 'A3', 'B1'], $this->sortedSelectedNames());
    }

    public function testEscapeClearsSelection(): void
    {
        Folder::create(owner: $this->user, name: 'Projects');
        Folder::create(owner: $this->user, name: 'Archive');
        $this->openApp();
        $this->row('Projects')->locator('.label')->click();
        $this->ctrlClick('Archive');
        $this->page->keyboard()->press('Escape');
        $this->page->settle();
        $this->assertSame([], $this->selectedNames());
    }

    public function testEscapeInTitleDoesNotClearSelection(): void
    {
        Note::create(owner: $this->user, title: 'Alpha');
        Folder::create(owner: $this->user, name: 'Projects');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->ctrlClick('Projects');
        $this->page->click('#title');
        $this->page->keyboard()->press('Escape');
        $this->page->settle();
        $this->assertSame(['Alpha', 'Projects'], $this->sortedSelectedNames());
    }

    public function testRenameEnabledOnlyForExactlyOneFolder(): void
    {
        Folder::create(owner: $this->user, name: 'Projects');
        Folder::create(owner: $this->user, name: 'Archive');
        Note::create(owner: $this->user, title: 'Alpha');
        $this->openApp();
        $this->row('Projects')->locator('.label')->click();
        $this->assertTrue($this->page->locator('#btn-rename')->isEnabled());
        $this->ctrlClick('Archive');
        $this->assertTrue($this->page->locator('#btn-rename')->isDisabled());
        $this->ctrlClick('Archive');
        $this->assertTrue($this->page->locator('#btn-rename')->isEnabled());
        $this->ctrlClick('Alpha');
        $this->assertTrue($this->page->locator('#btn-rename')->isDisabled());
        $this->assertTrue($this->page->locator('#btn-delete')->isEnabled());
    }

    public function testNewNoteGoesIntoLastClickedFolder(): void
    {
        Folder::create(owner: $this->user, name: 'Projects');
        Folder::create(owner: $this->user, name: 'Archive');
        $this->openApp();
        $this->row('Projects')->locator('.label')->click();
        $this->ctrlClick('Archive');
        $this->page->click('#btn-new-note');
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->assertSame(Folder::get(name: 'Archive')->id, Note::get()->folderId);
    }

    public function testNewNoteGoesIntoFolderOfLastClickedNote(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Projects');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        Note::create(owner: $this->user, title: 'Loose');
        $this->openApp();
        $this->row('Projects')->locator('.icon-chevron')->click();
        $this->row('Inside')->waitFor();
        $this->ctrlClick('Loose');
        $this->ctrlClick('Inside');
        $this->page->click('#btn-new-note');
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->assertSame($folder->id, Note::get(title: 'Untitled')->folderId);
    }

    public function testClickEmptyTreeSpaceClearsSelectionAndKeepsOpenNote(): void
    {
        Folder::create(owner: $this->user, name: 'Projects');
        $note = Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        Note::create(owner: $this->user, title: 'Beta');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->ctrlClick('Projects');
        $this->assertSame(['Alpha', 'Projects'], $this->sortedSelectedNames());
        $title = $this->page->evaluate('() => document.title');
        $this->clickEmptyTreeSpace();
        $this->page->settle();
        $this->assertSame([], $this->selectedNames());
        $this->assertTrue($this->page->locator('#editor')->isVisible());
        $this->assertStringEndsWith('/notes/' . $note->id . '/', $this->page->url());
        $this->assertSame('Alpha', $this->page->inputValue('#title'));
        $this->assertSame($title, $this->page->evaluate('() => document.title'));
    }

    public function testAfterEmptyClickNewNoteGoesToRootAndDownloadIsDisabled(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Projects');
        Note::create(owner: $this->user, title: 'Alpha', folder: $folder);
        Note::create(owner: $this->user, title: 'Beta');
        $this->openApp();
        $this->row('Beta')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->ctrlClick('Projects');
        $this->clickEmptyTreeSpace();
        $this->page->settle();
        $this->assertTrue($this->page->locator('#btn-download')->isDisabled());
        $this->page->click('#btn-new-note');
        $this->page->waitForFunction('document.getElementById("title").value === "Untitled"');
        $rootless = Db::pdo()->query("SELECT COUNT(*) FROM notes WHERE folder_id IS NULL AND title NOT IN ('Alpha','Beta') AND deleted_at IS NULL")->fetchColumn();
        $this->assertSame(1, (int) $rootless);
    }

    public function testClickEmptyTreeSpaceClearsAllOfSeveralSelectedItems(): void
    {
        Folder::create(owner: $this->user, name: 'Projects');
        Folder::create(owner: $this->user, name: 'Archive');
        Note::create(owner: $this->user, title: 'Alpha');
        $this->openApp();
        $this->row('Projects')->locator('.label')->click();
        $this->ctrlClick('Archive');
        $this->ctrlClick('Alpha');
        $this->assertSame(['Alpha', 'Archive', 'Projects'], $this->sortedSelectedNames());
        $this->clickEmptyTreeSpace();
        $this->page->settle();
        $this->assertSame([], $this->selectedNames());
    }

    public function testClickingRowAfterEmptyClickSelectsOnlyThatRow(): void
    {
        Note::create(owner: $this->user, title: 'Alpha');
        Note::create(owner: $this->user, title: 'Beta');
        $this->openApp();
        $this->ctrlClick('Alpha');
        $this->ctrlClick('Beta');
        $this->clickEmptyTreeSpace();
        $this->row('Beta')->click();
        $this->page->settle();
        $this->assertSame(['Beta'], $this->selectedNames());
    }

    public function testClickingEditorAndTitleDoesNotClearSelection(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        Folder::create(owner: $this->user, name: 'Projects');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->ctrlClick('Projects');
        $this->page->click('#editor');
        $this->page->settle();
        $this->assertSame(['Alpha', 'Projects'], $this->sortedSelectedNames());
        $this->page->click('#title');
        $this->page->settle();
        $this->assertSame(['Alpha', 'Projects'], $this->sortedSelectedNames());
    }

    public function testClickingBinAreaDoesNotClearSelection(): void
    {
        Note::create(owner: $this->user, title: 'Alpha');
        Folder::create(owner: $this->user, name: 'Projects');
        $this->openApp();
        $this->ctrlClick('Alpha');
        $this->ctrlClick('Projects');
        $box = $this->page->locator('#bin')->boundingBox();
        $this->page->locator('#bin')->click(['position' => ['x' => 20, 'y' => $box['height'] - 5]]);
        $this->page->settle();
        $this->assertSame(['Alpha', 'Projects'], $this->sortedSelectedNames());
    }

    public function testDragOntoEmptyTreeSpaceKeepsSelectionAndMovesToTopLevel(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Projects');
        $note = Note::create(owner: $this->user, title: 'Alpha', folder: $folder);
        Note::create(owner: $this->user, title: 'Zeta');
        $this->openApp();
        $this->row('Projects')->locator('.icon-chevron')->click();
        $this->row('Alpha')->waitFor();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $tree = $this->page->locator('#tree');
        $box = $tree->boundingBox();
        $this->row('Alpha')->dragTo($tree, ['targetPosition' => ['x' => 10, 'y' => $box['height'] - 5]]);
        $this->page->waitForFunction(
            '[...document.querySelectorAll("#tree .row")].some('
            . 'r => r.textContent.includes("Alpha") && r.style.getPropertyValue("--depth") === "0")'
        );
        $this->page->settle();
        $note->refreshFromDb();
        $this->assertNull($note->folderId);
        $this->assertSame(['Alpha'], $this->selectedNames());
    }

    public function testReloadAfterEmptyClickRestoresOnlyOpenNote(): void
    {
        Folder::create(owner: $this->user, name: 'Projects');
        Note::create(owner: $this->user, title: 'Alpha');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->ctrlClick('Projects');
        $this->clickEmptyTreeSpace();
        $this->page->settle();
        $this->page->reload();
        $this->page->waitForSelector('#tree .row.selected');
        $this->assertSame(['Alpha'], $this->selectedNames());
    }

    public function testClickEmptyTreeSpaceWithEmptySelectionIsHarmless(): void
    {
        Note::create(owner: $this->user, title: 'Alpha');
        Folder::create(owner: $this->user, name: 'Projects');
        $this->openApp();
        $this->clickEmptyTreeSpace();
        $this->page->settle();
        $this->assertSame([], $this->selectedNames());
        $this->assertSame([], $this->page->pageErrors());
    }

    public function testTypingInBodyAfterEmptyClickReselectsOpenNote(): void
    {
        Folder::create(owner: $this->user, name: 'Projects');
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->clickEmptyTreeSpace();
        $this->page->settle();
        $this->page->click('#editor-host .cm-content');
        $this->page->keyboard()->type('X');
        $this->page->settle();
        $this->assertSame(['Alpha'], $this->selectedNames(), 'First edit reselects the open note');
        $this->assertFalse($this->page->locator('#btn-save')->isDisabled(), 'Save should be enabled after typing');
        $this->assertFalse($this->page->locator('#btn-download')->isDisabled(), 'Download with the reselected note');
        $this->assertFalse($this->page->locator('#btn-delete')->isDisabled(), 'Delete with the reselected note');
        $this->assertTrue($this->page->locator('#btn-rename')->isDisabled(), 'Rename disabled for a selected note');
    }

    public function testSecondEditAfterReselectKeepsSingleSelection(): void
    {
        Folder::create(owner: $this->user, name: 'Projects');
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->clickEmptyTreeSpace();
        $this->page->settle();
        $this->page->click('#editor-host .cm-content');
        $this->page->keyboard()->type('X');
        $this->page->settle();
        $this->page->keyboard()->type('Y');
        $this->page->settle();
        $this->assertSame(['Alpha'], $this->selectedNames());
    }

    public function testEditingAfterEmptyClickWithOtherSelectionKeepsSelection(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        Folder::create(owner: $this->user, name: 'Projects');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->clickEmptyTreeSpace();
        $this->page->settle();
        $this->ctrlClick('Projects');
        $this->page->click('#editor-host .cm-content');
        $this->page->keyboard()->type('X');
        $this->page->settle();
        $this->assertSame(['Projects'], $this->selectedNames(), 'Editing must not change an existing selection');
    }

    public function testFocusingEditorOrTitleAfterEmptyClickDoesNotReselect(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->clickEmptyTreeSpace();
        $this->page->settle();
        $this->page->click('#editor-host .cm-content');
        $this->page->settle();
        $this->page->click('#title');
        $this->page->settle();
        $this->assertSame([], $this->selectedNames(), 'Focus alone must not reselect');
        $this->assertTrue($this->page->locator('#btn-download')->isDisabled(), 'Download disabled without selection');
    }

    public function testEditingNoteInFolderExpandedAgainAfterEmptyClickShowsSelectedRow(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Projects');
        Note::create(owner: $this->user, title: 'Inside', body: 'a', folder: $folder);
        $this->openApp();
        $this->row('Projects')->locator('.icon-chevron')->click();
        $this->row('Inside')->waitFor();
        $this->row('Inside')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->row('Projects')->locator('.icon-chevron')->click();
        $this->row('Inside')->waitFor(['state' => 'detached']);
        $this->row('Projects')->locator('.icon-chevron')->click();
        $this->row('Inside')->waitFor();
        $this->clickEmptyTreeSpace();
        $this->page->settle();
        $this->page->click('#editor-host .cm-content');
        $this->page->keyboard()->type('X');
        $this->page->settle();
        $this->assertTrue($this->isSelected('Inside'), 'Visible open note row is highlighted after reselect');
        $this->assertSame(['Inside'], $this->selectedNames());
    }

    public function testOpeningBinnedNoteAfterEmptyClickNeverReselects(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        Note::create(owner: $this->user, title: 'Gone', body: 'Old body', deletedAt: '2026-01-01 00:00:00');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->clickEmptyTreeSpace();
        $this->page->settle();
        $this->page->locator('#bin-list .bin-row')->filter(['hasText' => 'Gone'])->locator('.label')->click();
        $this->page->waitForFunction('document.getElementById("title").value === "Gone"');
        $this->page->settle();
        $this->assertSame([], $this->selectedNames(), 'Opening a binned note must not select anything');
        $this->assertSame('false', $this->page->evaluate('() => document.querySelector("#editor-host .cm-content").getAttribute("contenteditable")'));
    }

    public function testCtrlSAfterEmptyClickSavesBodyEdit(): void
    {
        $note = Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->clickEmptyTreeSpace();
        $this->page->settle();
        $this->page->click('#editor-host .cm-content');
        $this->page->keyboard()->type('X');
        $this->page->keyboard()->press(self::mod() . '+s');
        $this->page->settle();
        $note->refreshFromDb();
        $this->assertStringContainsString('X', $note->body, 'Ctrl/Cmd+S should save after empty click');
    }

    public function testSaveButtonAfterEmptyClickSavesBodyEdit(): void
    {
        $note = Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->clickEmptyTreeSpace();
        $this->page->settle();
        $this->page->click('#editor-host .cm-content');
        $this->page->keyboard()->type('X');
        $this->page->click('#btn-save');
        $this->page->settle();
        $note->refreshFromDb();
        $this->assertStringContainsString('X', $note->body, 'Save button should save after empty click');
    }

    public function testEditingTitleAfterEmptyClickSavesTitle(): void
    {
        $note = Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->clickEmptyTreeSpace();
        $this->page->settle();
        $this->page->fill('#title', 'Renamed');
        $this->page->settle();
        $this->assertSame(['Alpha'], $this->selectedNames(), 'Title edit reselects the open note');
        $this->assertFalse($this->page->locator('#btn-download')->isDisabled(), 'Download with the reselected note');
        $this->assertFalse($this->page->locator('#btn-save')->isDisabled(), 'Save should be enabled after title edit');
        $this->page->click('#btn-save');
        $this->page->settle();
        $note->refreshFromDb();
        $this->assertSame('Renamed', $note->title, 'Save button should save title after empty click');
    }

    private function clickEmptyTreeSpace(): void
    {
        $box = $this->page->locator('#tree')->boundingBox();
        $this->page->locator('#tree')->click(['position' => ['x' => 20, 'y' => $box['height'] - 10]]);
    }
}
