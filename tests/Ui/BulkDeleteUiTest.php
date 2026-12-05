<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

final class BulkDeleteUiTest extends SelectionUiTestCase
{
    private function makeBulkFixture(): void
    {
        foreach (['N1', 'N2', 'N3'] as $title) {
            Note::create(owner: $this->user, title: $title);
        }
        $projects = Folder::create(owner: $this->user, name: 'Projects');
        Folder::create(owner: $this->user, name: 'Sub', parent: $projects);
        Note::create(owner: $this->user, title: 'Keep');
    }

    public function testBulkDeleteHasOneConfirmWithTotalCounts(): void
    {
        $this->makeBulkFixture();
        $this->openApp();
        $this->row('N1')->click();
        $this->ctrlClick('N2');
        $this->ctrlClick('N3');
        $this->ctrlClick('Projects');
        $this->page->click('#btn-delete');
        $this->page->waitForFunction('document.querySelectorAll("#tree .row").length === 1');
        $confirms = [];
        foreach ($this->dialogs as [$type, $message]) {
            if ($type === 'confirm') {
                $confirms[] = $message;
            }
        }
        $this->assertCount(1, $confirms);
        $this->assertStringContainsString('3 item', $confirms[0]);
        $this->assertStringContainsString('2 folder', $confirms[0]);
        $titles = Note::column('title', deleted_at: null);
        sort($titles);
        $this->assertSame(['Keep'], $titles);
        $this->assertSame(0, Folder::count(deleted_at: null));
        $this->assertSame(3, Note::count(binned: true));
        $this->assertSame(2, Folder::count(binned: true));
    }

    public function testDismissedBulkDeleteDeletesNothing(): void
    {
        $this->makeBulkFixture();
        $this->openApp();
        $this->row('N1')->click();
        $this->ctrlClick('N2');
        $this->dialogAccept = false;
        $this->page->click('#btn-delete');
        $this->page->waitForTimeout(300);
        $this->assertSame(4, Note::count());
        $this->assertSame(2, Folder::count());
        $this->assertSame(1, $this->row('N1')->count());
    }

    public function testBulkDeleteClosesOpenDirtyNoteAndRemovesItsDraft(): void
    {
        Note::create(owner: $this->user, title: 'N1', body: 'a');
        Note::create(owner: $this->user, title: 'N2');
        $this->openApp();
        $this->row('N1')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->fill('#body', 'unsaved');
        $this->waitForDraft();
        $this->ctrlClick('N2');
        $this->page->click('#btn-delete');
        $this->page->waitForSelector('#editor[hidden]', ['state' => 'attached']);
        $this->assertSame(0, Note::count(deleted_at: null));
        $this->assertSame([], $this->draftKeys());
    }

    public function testBulkDeleteClosesOpenNoteInsideDeletedFolder(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Projects');
        Note::create(owner: $this->user, title: 'Inside', body: 'x', folder: $folder);
        Note::create(owner: $this->user, title: 'Loose');
        $this->openApp();
        $this->row('Projects')->locator('.icon-chevron')->click();
        $this->row('Inside')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->fill('#body', 'unsaved');
        $this->waitForDraft();
        $this->ctrlClick('Loose');
        $this->ctrlClick('Projects');
        $this->page->click('#btn-delete');
        $this->page->waitForSelector('#editor[hidden]', ['state' => 'attached']);
        $this->assertSame(0, Note::count(deleted_at: null));
        $this->assertSame([], $this->draftKeys());
    }
}
