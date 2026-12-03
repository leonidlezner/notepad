<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

final class DragDropUiTest extends SelectionUiTestCase
{
    private const EXPANDED = 'document.querySelector(".icon-chevron.expanded") !== null';

    public function testDragNoteOntoFolderMovesItAndKeepsItSelected(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Projects');
        $note = Note::create(owner: $this->user, title: 'Alpha');
        $this->openApp();
        $this->row('Alpha')->dragTo($this->row('Projects'));
        $this->page->waitForFunction(self::EXPANDED);
        $note->refreshFromDb();
        $this->assertSame($folder->id, $note->folderId);
        $this->row('Alpha')->waitFor();
        $this->assertTrue($this->isSelected('Alpha'));
    }

    public function testDragNoteOntoEmptyTreeSpaceMovesToTopLevel(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Projects');
        $note = Note::create(owner: $this->user, title: 'Alpha', folder: $folder);
        $this->openApp();
        $this->row('Projects')->locator('.icon-chevron')->click();
        $this->row('Alpha')->waitFor();
        $tree = $this->page->locator('#tree');
        $box = $tree->boundingBox();
        $this->row('Alpha')->dragTo($tree, ['targetPosition' => ['x' => 10, 'y' => $box['height'] - 5]]);
        $this->page->waitForFunction(
            '[...document.querySelectorAll("#tree .row")].some('
            . 'r => r.textContent.includes("Alpha") && r.style.getPropertyValue("--depth") === "0")'
        );
        $note->refreshFromDb();
        $this->assertNull($note->folderId);
    }

    public function testDraggingSelectedItemMovesWholeSelection(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Projects');
        $a = Note::create(owner: $this->user, title: 'A1');
        $b = Note::create(owner: $this->user, title: 'B1');
        $this->openApp();
        $this->row('A1')->click();
        $this->ctrlClick('B1');
        $this->row('A1')->dragTo($this->row('Projects'));
        $this->page->waitForFunction(self::EXPANDED);
        $a->refreshFromDb();
        $b->refreshFromDb();
        $this->assertSame([$folder->id, $folder->id], [$a->folderId, $b->folderId]);
        $this->assertSame(['A1', 'B1'], $this->sortedSelectedNames());
    }

    public function testDraggingUnselectedItemMovesOnlyIt(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Projects');
        $a = Note::create(owner: $this->user, title: 'A1');
        $b = Note::create(owner: $this->user, title: 'B1');
        $c = Note::create(owner: $this->user, title: 'C1');
        $this->openApp();
        $this->row('A1')->click();
        $this->ctrlClick('B1');
        $this->row('C1')->dragTo($this->row('Projects'));
        $this->page->waitForFunction(self::EXPANDED);
        $a->refreshFromDb();
        $b->refreshFromDb();
        $c->refreshFromDb();
        $this->assertNull($a->folderId);
        $this->assertNull($b->folderId);
        $this->assertSame($folder->id, $c->folderId);
        $this->assertSame(['C1'], $this->selectedNames());
    }

    public function testDropFolderIntoItselfDoesNothing(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Projects');
        $this->openApp();
        $this->row('Projects')->dragTo($this->row('Projects'));
        $this->page->waitForTimeout(200);
        $folder->refreshFromDb();
        $this->assertNull($folder->parentId);
    }

    public function testDropFolderIntoOwnSubfolderDoesNothing(): void
    {
        $outer = Folder::create(owner: $this->user, name: 'Outer');
        $inner = Folder::create(owner: $this->user, name: 'Inner', parent: $outer);
        $this->openApp();
        $this->row('Outer')->locator('.icon-chevron')->click();
        $this->row('Inner')->waitFor();
        $this->row('Outer')->dragTo($this->row('Inner'));
        $this->page->waitForTimeout(200);
        $outer->refreshFromDb();
        $inner->refreshFromDb();
        $this->assertNull($outer->parentId);
        $this->assertSame($outer->id, $inner->parentId);
    }

    public function testDropOntoCurrentParentDoesNothing(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Projects');
        $note = Note::create(owner: $this->user, title: 'Alpha', folder: $folder);
        $this->openApp();
        $this->row('Projects')->locator('.icon-chevron')->click();
        $this->row('Alpha')->waitFor();
        $this->row('Alpha')->dragTo($this->row('Projects'));
        $this->page->waitForTimeout(200);
        $note->refreshFromDb();
        $this->assertSame($folder->id, $note->folderId);
    }

    public function testHoveringValidFolderShowsDropTargetClass(): void
    {
        Folder::create(owner: $this->user, name: 'Projects');
        Note::create(owner: $this->user, title: 'Alpha');
        $this->openApp();
        [$x, $y] = $this->center($this->row('Alpha')->boundingBox());
        $this->page->mouse()->move($x, $y);
        $this->page->mouse()->down();
        [$tx, $ty] = $this->center($this->row('Projects')->boundingBox());
        $this->page->mouse()->move($tx, $ty, ['steps' => 10]);
        try {
            $this->page->waitForSelector('#tree .row.drop-target', ['timeout' => 2000]);
            $this->assertTrue($this->hasClass($this->row('Projects'), 'drop-target'));
        } finally {
            $this->page->mouse()->up();
        }
    }

    public function testHoveringInvalidFolderShowsNoDropTargetClass(): void
    {
        $outer = Folder::create(owner: $this->user, name: 'Outer');
        Folder::create(owner: $this->user, name: 'Inner', parent: $outer);
        $this->openApp();
        $this->row('Outer')->locator('.icon-chevron')->click();
        $this->row('Inner')->waitFor();
        [$x, $y] = $this->center($this->row('Outer')->boundingBox());
        $this->page->mouse()->move($x, $y);
        $this->page->mouse()->down();
        [$tx, $ty] = $this->center($this->row('Inner')->boundingBox());
        $this->page->mouse()->move($tx, $ty, ['steps' => 10]);
        $this->page->waitForTimeout(200);
        try {
            $this->assertSame(0, $this->page->locator('#tree .row.drop-target')->count());
        } finally {
            $this->page->mouse()->up();
        }
    }

    public function testOpenDirtyNoteStaysOpenWithDraftAfterMove(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Projects');
        $note = Note::create(owner: $this->user, title: 'Alpha', body: 'saved');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->fill('#body', 'unsaved');
        $this->waitForDraft();
        $updatedBefore = Note::get(pk: $note->id)->updatedAt;
        $this->row('Alpha')->dragTo($this->row('Projects'));
        $this->page->waitForFunction(self::EXPANDED);
        $this->row('Alpha')->waitFor();
        $this->assertTrue($this->page->locator('#editor:not([hidden])')->isVisible());
        $this->assertSame('Alpha', $this->page->inputValue('#title'));
        $this->assertSame('unsaved', $this->bodyText());
        $this->assertSame(1, $this->row('Alpha')->locator('.dot')->count());
        $this->assertCount(1, $this->draftKeys());
        $note->refreshFromDb();
        $this->assertSame($folder->id, $note->folderId);
        $this->assertSame($updatedBefore, $note->updatedAt);
    }

    public function testSaveAfterMoveDoesNotConflict(): void
    {
        Folder::create(owner: $this->user, name: 'Projects');
        $note = Note::create(owner: $this->user, title: 'Alpha', body: 'saved');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->fill('#body', 'unsaved');
        $this->row('Alpha')->dragTo($this->row('Projects'));
        $this->page->waitForFunction(self::EXPANDED);
        $this->row('Alpha')->waitFor();
        $this->page->click('#btn-save');
        $this->page->waitForFunction("document.getElementById('btn-save').disabled");
        $this->assertSame([], $this->dialogs);
        $note->refreshFromDb();
        $this->assertSame('unsaved', $note->body);
    }
}
