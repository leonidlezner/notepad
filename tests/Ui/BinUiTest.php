<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * Trash bin behavior in the UI: deleting moves items to the bin, bin rows, restore, and the
 * read-only view of a binned note (docs/issues/trash-bin.md, UI level criteria 1 to 8).
 */
final class BinUiTest extends BinUiTestCase
{
    private function ctrlClick(string $text): void
    {
        $this->row($text)->click(['modifiers' => [self::mod()]]);
    }

    public function testDeletingNoteMovesItToBinWithoutReload(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        Note::create(owner: $this->user, title: 'Beta', body: 'b');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->evaluate('() => { window.__noReload = 42; }');

        $this->page->click('#btn-delete');
        $this->row('Alpha')->waitFor(['state' => 'detached']);
        $this->binRow('Alpha')->waitFor();

        $this->assertSame('1', $this->binCount());
        $this->assertSame(42, $this->page->evaluate('() => window.__noReload'), 'delete must not reload the page');
        $this->assertSame(1, $this->row('Beta')->count());
    }

    public function testNoteDeleteConfirmSaysMoveToBin(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->click('#btn-delete');
        $this->binRow('Alpha')->waitFor();

        $this->assertSame('Move the note "Alpha" to the bin?', $this->lastDialogMessage());
    }

    public function testFolderDeleteConfirmCountsOnlyAliveItems(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'A', folder: $folder);
        Folder::create(owner: $this->user, name: 'S', parent: $folder);
        Note::create(owner: $this->user, title: 'Earlier', folder: $folder, deletedAt: self::T_OLD);
        $this->openApp();
        $this->row('F')->click();
        $this->page->click('#btn-delete');
        $this->binRow('F')->waitFor();

        $this->assertSame(
            "Move the folder \"F\" and everything in it to the bin?\n\n1 item(s) and 1 subfolder(s) will be moved.",
            $this->lastDialogMessage(),
        );
    }

    public function testFolderDeleteLeavesEarlierBinnedNoteAsItsOwnEntry(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Earlier', folder: $folder, deletedAt: self::T_OLD);
        $this->openApp();
        $this->row('F')->click();
        $this->page->click('#btn-delete');
        $this->binRow('F')->waitFor();

        $this->assertSame(['F', 'Earlier'], $this->binLabels());
        $this->assertSame('2', $this->binCount());
    }

    public function testMultiDeleteConfirmSaysMoveToBin(): void
    {
        Note::create(owner: $this->user, title: 'N1');
        Note::create(owner: $this->user, title: 'N2');
        $projects = Folder::create(owner: $this->user, name: 'P');
        Note::create(owner: $this->user, title: 'PNote', folder: $projects);
        $this->openApp();
        $this->row('N1')->click();
        $this->ctrlClick('N2');
        $this->ctrlClick('P');
        $this->page->click('#btn-delete');
        $this->binRow('P')->waitFor();

        $this->assertSame(
            'Move 3 item(s) and 1 folder(s) to the bin? This includes everything inside the selected folders.',
            $this->lastDialogMessage(),
        );
    }

    public function testMultiDeleteWarnsAboutDraftsBeforeMovingToBin(): void
    {
        Note::create(owner: $this->user, title: 'N1', body: 'a');
        Note::create(owner: $this->user, title: 'N2');
        $this->openApp();
        $this->row('N1')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->fill('#body', 'unsaved');
        $this->waitForDraft();
        $this->ctrlClick('N2');
        $this->dialogAccept = false;
        $this->page->click('#btn-delete');
        $this->waitForDialog();

        $this->assertSame(
            "Move 2 item(s) and 0 folder(s) to the bin? This includes everything inside the selected folders.\n\nSome of these notes have unsaved changes, which will be lost.",
            $this->lastDialogMessage(),
        );
        $this->assertSame(2, Note::count(deleted_at: null), 'dismissed multi delete moves nothing');
    }

    public function testCancelledDeleteAddsNothingToBinAndBinShowsEmptyHint(): void
    {
        Note::create(owner: $this->user, title: 'Safe');
        $this->openApp();
        $this->row('Safe')->click();
        $this->dialogAccept = false;
        $this->page->click('#btn-delete');
        $this->waitForDialog();

        $this->assertSame(1, $this->row('Safe')->count());
        $this->assertSame('0', $this->binCount());
        $this->assertSame('Bin is empty', trim($this->page->locator('#bin-list .empty-bin')->innerText()));
    }

    public function testBinListsTopLevelEntriesMostRecentlyDeletedFirst(): void
    {
        $old = Folder::create(owner: $this->user, name: 'Old', deletedAt: self::T_OLD);
        Note::create(owner: $this->user, title: 'Inner', folder: $old, deletedAt: self::T_OLD);
        Note::create(owner: $this->user, title: 'Loose', deletedAt: self::T_NEW);
        $this->openApp();

        $this->assertSame(['Loose', 'Old'], $this->binLabels());
        $this->assertSame('2', $this->binCount());
        $this->assertSame(0, $this->binRow('Inner')->count(), 'inner items of a binned folder are not listed');
    }

    public function testBinRowsExposeTypeIdAndRestoreLabel(): void
    {
        $note = Note::create(owner: $this->user, title: 'Loose', deletedAt: self::T_NEW);
        $folder = Folder::create(owner: $this->user, name: 'Old', deletedAt: self::T_OLD);
        $this->openApp();

        $noteRow = $this->binRow('Loose');
        $this->assertSame('note', (string) $noteRow->getAttribute('data-type'));
        $this->assertSame($note->id, (string) $noteRow->getAttribute('data-id'));
        $this->assertSame('Restore Loose', (string) $noteRow->locator('.btn-restore')->getAttribute('aria-label'));

        $folderRow = $this->binRow('Old');
        $this->assertSame('folder', (string) $folderRow->getAttribute('data-type'));
        $this->assertSame($folder->id, (string) $folderRow->getAttribute('data-id'));
        $this->assertSame('Restore Old', (string) $folderRow->locator('.btn-restore')->getAttribute('aria-label'));
    }

    public function testRestoreNoteBringsItBackIntoItsFolderAndExpandsIt(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        $note = Note::create(owner: $this->user, title: 'Gone', folder: $folder, deletedAt: self::T_NEW);
        $this->openApp();

        $this->binRow('Gone')->locator('.btn-restore')->click();
        $this->row('Gone')->waitFor();
        $this->binRow('Gone')->waitFor(['state' => 'detached']);

        $this->assertTrue($this->row('Gone')->isVisible(), 'restored note must be visible (folder expanded)');
        $this->assertSame('0', $this->binCount());
        $note->refreshFromDb();
        $this->assertNull($note->deletedAt);
        $this->assertSame($folder->id, $note->folderId);
    }

    public function testRestoreFolderBringsBackItsContents(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F', deletedAt: self::T_NEW);
        Note::create(owner: $this->user, title: 'A', folder: $folder, deletedAt: self::T_NEW);
        $sub = Folder::create(owner: $this->user, name: 'S', parent: $folder, deletedAt: self::T_NEW);
        Note::create(owner: $this->user, title: 'B', folder: $sub, deletedAt: self::T_NEW);
        $this->openApp();
        $this->assertSame(['F'], $this->binLabels(), 'a deleted folder is one bin entry');

        $this->binRow('F')->locator('.btn-restore')->click();
        $this->row('F')->waitFor();
        $this->binRow('F')->waitFor(['state' => 'detached']);

        $this->assertSame(1, Folder::count(name: 'F', deleted_at: null));
        $this->assertSame(1, Folder::count(name: 'S', deleted_at: null));
        $this->assertSame(1, Note::count(title: 'A', deleted_at: null));
        $this->assertSame(1, Note::count(title: 'B', deleted_at: null));
        $this->reloadApp();
        $this->assertSame(1, $this->row('F')->count());
        $this->assertSame('0', $this->binCount());
    }

    public function testRestoreUnderBinnedParentGoesToTopLevel(): void
    {
        $parent = Folder::create(owner: $this->user, name: 'P', deletedAt: self::T_NEW);
        $note = Note::create(owner: $this->user, title: 'N', folder: $parent, deletedAt: self::T_OLD);
        $this->openApp();
        $this->assertSame(['P', 'N'], $this->binLabels());

        $this->binRow('N')->locator('.btn-restore')->click();
        $this->row('N')->waitFor();

        $this->assertSame(0, $this->row('P')->count(), 'the binned parent stays in the bin');
        $note->refreshFromDb();
        $this->assertNull($note->deletedAt);
        $this->assertNull($note->folderId, 'restore under a binned parent goes to the top level');
    }

    public function testDeleteThenReloadShowsItemOnlyInBin(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->click('#btn-delete');
        $this->binRow('Alpha')->waitFor();

        $this->reloadApp();

        $this->assertSame(0, $this->row('Alpha')->count());
        $this->assertSame(1, $this->binRow('Alpha')->count());
        $this->assertSame('1', $this->binCount());
    }

    public function testRestoreThenReloadShowsItemOnlyInTree(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a', deletedAt: self::T_NEW);
        $this->openApp();
        $this->binRow('Alpha')->locator('.btn-restore')->click();
        $this->row('Alpha')->waitFor();

        $this->reloadApp();

        $this->assertSame(1, $this->row('Alpha')->count());
        $this->assertSame(0, $this->binRow('Alpha')->count());
        $this->assertSame('0', $this->binCount());
    }

    public function testOpeningBinnedNoteShowsReadOnlyEditorAndBanner(): void
    {
        Note::create(owner: $this->user, title: 'Gone', body: 'Old body', deletedAt: self::T_NEW);
        $this->openApp();
        $this->openBinNote('Gone');

        $this->assertTrue($this->titleReadOnly(), '#title must be read-only');
        $this->assertSame('false', $this->editorContentEditable(), 'the editor must be read-only');
        $this->assertTrue((bool) $this->page->evaluate('() => document.getElementById("btn-save").disabled'), 'Save disabled');
        $this->assertTrue((bool) $this->page->evaluate('() => document.getElementById("btn-download").disabled'), 'Download disabled');
        $this->assertSame('Old body', $this->bodyText());
    }

    public function testBinnedNoteViewShowsBannerUrlTitleAndNoDirtyDot(): void
    {
        $note = Note::create(owner: $this->user, title: 'Gone', body: 'Old body', deletedAt: self::T_NEW);
        $this->openApp();
        $this->openBinNote('Gone');

        $this->page->waitForFunction(self::BANNER_SHOWN);
        $this->assertStringContainsString('Deleted', $this->page->locator('#bin-banner')->innerText());
        $this->assertSame('Restore', trim($this->page->locator('#btn-restore-open')->innerText()));
        $this->assertSame('/notes/' . $note->id . '/', $this->path());
        $this->assertSame('Gone – Notebook', $this->docTitle());
        $this->assertSame(0, $this->page->locator('#tree .dot')->count());
        $this->assertSame(0, $this->page->locator('#bin-list .dot')->count());
    }

    public function testTypingInBinnedNoteChangesNothing(): void
    {
        Note::create(owner: $this->user, title: 'Gone', body: 'Old body', deletedAt: self::T_NEW);
        $this->openApp();
        $this->openBinNote('Gone');

        $this->page->locator('#editor-host .cm-content')->click();
        $this->page->keyboard()->type('zzz');
        $this->page->locator('#title')->click();
        $this->page->keyboard()->type('zzz');
        $this->page->settle();

        $this->assertSame('Old body', $this->bodyText());
        $this->assertSame('Gone', $this->page->inputValue('#title'));
        $this->assertSame([], $this->draftKeys());
    }

    public function testBinnedNoteCannotBeDeletedFromItsView(): void
    {
        Note::create(owner: $this->user, title: 'Gone', body: 'Old body', deletedAt: self::T_NEW);
        $this->openApp();
        $this->openBinNote('Gone');

        $this->assertTrue($this->page->locator('#btn-delete')->isDisabled());
    }

    public function testClickingBinnedFolderDoesNothing(): void
    {
        Folder::create(owner: $this->user, name: 'F', deletedAt: self::T_NEW);
        $this->openApp();
        $this->binRow('F')->locator('.label')->click();
        $this->page->settle();

        $this->assertTrue($this->page->locator('#editor')->isHidden());
        $this->assertSame('/', $this->path());
        $this->assertSame(0, $this->page->locator('#tree .row.selected')->count());
        $this->assertTrue($this->page->locator('#btn-delete')->isDisabled());
    }

    public function testBinnedItemCannotBeDraggedIntoTheTree(): void
    {
        Folder::create(owner: $this->user, name: 'F');
        $note = Note::create(owner: $this->user, title: 'Gone', deletedAt: self::T_NEW);
        $this->openApp();
        $this->binRow('Gone')->dragTo($this->row('F'));
        $this->page->waitForTimeout(self::DEBOUNCE_MS);

        $note->refreshFromDb();
        $this->assertNotNull($note->deletedAt, 'binned note stays in the bin');
        $this->assertNull($note->folderId);
        $this->assertSame(0, $this->page->locator('#tree .row')->filter(['hasText' => 'Gone'])->count());
    }

    public function testOpenBinnedNoteBecomesEditableAfterRestoreInAnotherTab(): void
    {
        $note = Note::create(owner: $this->user, title: 'Gone', body: 'Old body', deletedAt: self::T_NEW);
        $this->openApp();
        $this->openBinNote('Gone');
        $this->assertTrue($this->titleReadOnly());

        // Another tab restores the note; this tab only learns about it when its tree reloads (the app's own tree:reload event).
        Db::pdo()->prepare('UPDATE notes SET deleted_at = NULL WHERE id = ?')->execute([$note->id]);
        $this->page->evaluate('async () => { const m = await import("/static/notes/js/events.js"); await m.emitAsync("tree:reload"); }');
        $this->row('Gone')->waitFor();

        $this->row('Gone')->click();
        $this->page->waitForFunction(self::BANNER_HIDDEN);
        $this->assertFalse($this->titleReadOnly(), 'restored note must be editable');
        $this->assertSame('true', $this->editorContentEditable());

        $this->page->click('#editor-host .cm-content');
        $this->page->keyboard()->type('zzz');
        $this->page->settle();
        $this->assertStringContainsString('zzz', $this->bodyText());
    }

    public function testRestoreFromOpenBinnedNoteMakesItEditable(): void
    {
        $note = Note::create(owner: $this->user, title: 'Gone', body: 'Old body', deletedAt: self::T_NEW);
        $this->openApp();
        $this->openBinNote('Gone');
        $this->page->click('#btn-restore-open');

        $this->page->waitForFunction(self::BANNER_HIDDEN);
        $this->row('Gone')->waitFor();
        $this->assertFalse($this->titleReadOnly());
        $this->assertSame('true', $this->editorContentEditable());
        $this->assertSame('/notes/' . $note->id . '/', $this->path());
        $this->assertSame(0, $this->binRow('Gone')->count());
        $note->refreshFromDb();
        $this->assertNull($note->deletedAt);
    }

    public function testDeepLinkToBinnedNoteOpensReadOnlyView(): void
    {
        $note = Note::create(owner: $this->user, title: 'Gone', body: 'Old body', deletedAt: self::T_NEW);
        $this->login();
        $this->page->waitForSelector('#tree .row, #tree .empty-tree', ['state' => 'attached']);

        $this->page->goto(self::$baseUrl . '/notes/' . $note->id . '/');

        $this->page->waitForFunction('document.getElementById("title").value === "Gone"');
        $this->page->waitForFunction(self::BANNER_SHOWN);
        $this->assertTrue($this->titleReadOnly());
        $this->assertSame('/notes/' . $note->id . '/', $this->path());
        $this->assertFalse(str_contains($this->page->evaluate('() => document.getElementById("status").textContent'), 'Note not found'));
    }

    public function testDeepLinkToForeignBinnedNoteShowsNotFound(): void
    {
        $bob = User::create('bob', 'pw');
        $foreign = Note::create(owner: $bob, title: 'Bobs', body: 'secret', deletedAt: self::T_NEW);
        $this->login();
        $this->page->waitForSelector('#tree .row, #tree .empty-tree', ['state' => 'attached']);

        $this->page->goto(self::$baseUrl . '/notes/' . $foreign->id . '/');

        $this->page->waitForFunction('document.getElementById("status").textContent.includes("Note not found")');
        $this->assertSame('/', $this->path());
        $this->assertTrue($this->page->locator('#editor')->isHidden());
        $this->assertStringNotContainsString('secret', (string) $this->page->evaluate('() => document.body.innerText'));
    }

    public function testReloadWhileViewingBinnedNoteKeepsReadOnlyView(): void
    {
        Note::create(owner: $this->user, title: 'Gone', body: 'Old body', deletedAt: self::T_NEW);
        $this->openApp();
        $this->openBinNote('Gone');

        $this->reloadApp();

        $this->page->waitForFunction('document.getElementById("title").value === "Gone"');
        $this->page->waitForFunction(self::BANNER_SHOWN);
        $this->assertTrue($this->titleReadOnly());
    }

    public function testBackAndForwardBetweenLiveAndBinnedNote(): void
    {
        $live = Note::create(owner: $this->user, title: 'Alive', body: 'live body');
        $gone = Note::create(owner: $this->user, title: 'Gone', body: 'old', deletedAt: self::T_NEW);
        $this->openApp();
        $this->row('Alive')->click();
        $this->page->waitForFunction('document.getElementById("title").value === "Alive"');
        $this->openBinNote('Gone');
        $this->assertSame('/notes/' . $gone->id . '/', $this->path());

        $this->page->page->goBack();
        $this->page->waitForFunction('location.pathname === ' . json_encode('/notes/' . $live->id . '/'));
        $this->page->waitForFunction('document.getElementById("title").value === "Alive"');
        $this->page->waitForFunction(self::BANNER_HIDDEN);
        $this->assertFalse($this->titleReadOnly());

        $this->page->page->goForward();
        $this->page->waitForFunction('location.pathname === ' . json_encode('/notes/' . $gone->id . '/'));
        $this->page->waitForFunction('document.getElementById("title").value === "Gone"');
        $this->page->waitForFunction(self::BANNER_SHOWN);
        $this->assertTrue($this->titleReadOnly());
    }

    public function testOpeningLiveNoteClosesBinnedView(): void
    {
        Note::create(owner: $this->user, title: 'Alive', body: 'live body');
        Note::create(owner: $this->user, title: 'Gone', body: 'old', deletedAt: self::T_NEW);
        $this->openApp();
        $this->openBinNote('Gone');

        $this->row('Alive')->click();
        $this->page->waitForFunction('document.getElementById("title").value === "Alive"');

        $this->page->waitForFunction(self::BANNER_HIDDEN);
        $this->assertFalse($this->titleReadOnly());
    }

    public function testDeletingOpenNoteRemovesDraftAndKeepsItInBin(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->fill('#body', 'unsaved');
        $this->waitForDraft();

        $this->page->click('#btn-delete');
        $this->page->waitForSelector('#editor[hidden]', ['state' => 'attached']);
        $this->page->waitForFunction('location.pathname === "/"');

        $this->assertSame([], $this->draftKeys());
        $this->binRow('Alpha')->waitFor();
        $this->assertSame(1, Note::count(title: 'Alpha', binned: true));
    }
}
