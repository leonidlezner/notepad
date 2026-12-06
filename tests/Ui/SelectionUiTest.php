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

    private function clickEmptyTreeSpace(): void
    {
        $box = $this->page->locator('#tree')->boundingBox();
        $this->page->locator('#tree')->click(['position' => ['x' => 20, 'y' => $box['height'] - 10]]);
    }
}
