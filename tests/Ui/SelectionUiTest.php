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
        $this->page->waitForTimeout(200);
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
        $this->page->waitForTimeout(300);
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
        $this->page->waitForTimeout(100);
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
        $this->page->waitForTimeout(100);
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
        $this->page->waitForTimeout(100);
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
}
