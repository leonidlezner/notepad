<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * Deleting folders must only remove the selected folders and their content. Root notes and sibling
 * folders must stay in the tree and in the database, whatever the selection path was.
 */
final class SiblingsSurviveDeleteUiTest extends SelectionUiTestCase
{
    /** Clicks Delete and waits until the app has cleared the selection (it disables the button after a successful delete). */
    private function clickDelete(): void
    {
        $this->page->click('#btn-delete');
        $this->page->waitForFunction('document.querySelector("#btn-delete").disabled === true');
        $this->page->waitForTimeout(200);
    }

    /** @return list<string> */
    private function confirmMessages(): array
    {
        return array_values(array_map(
            static fn (array $d): string => $d[1],
            array_filter($this->dialogs, static fn (array $d): bool => $d[0] === 'confirm'),
        ));
    }

    private function assertFolderExists(string $name, bool $inTree = true): void
    {
        $this->assertSame(1, Folder::count(name: $name, deleted_at: null), "folder '$name' must survive in the database");
        if ($inTree) {
            $this->assertSame(1, $this->row($name)->count(), "folder '$name' must stay in the tree");
        }
    }

    private function assertNoteExists(string $title, bool $inTree = true): void
    {
        $this->assertSame(1, Note::count(title: $title, deleted_at: null), "note '$title' must survive in the database");
        if ($inTree) {
            $this->assertSame(1, $this->row($title)->count(), "note '$title' must stay in the tree");
        }
    }

    private function assertFolderGone(string $name): void
    {
        $this->assertSame(1, Folder::count(name: $name, binned: true), "folder '$name' must be moved to the bin");
        $this->assertSame(0, Folder::count(name: $name, deleted_at: null), "folder '$name' must not be alive");
        $this->assertSame(0, $this->row($name)->count(), "folder '$name' must leave the tree");
    }

    private function assertNoteGone(string $title): void
    {
        $this->assertSame(1, Note::count(title: $title, binned: true), "note '$title' must be moved to the bin");
        $this->assertSame(0, Note::count(title: $title, deleted_at: null), "note '$title' must not be alive");
        $this->assertSame(0, $this->row($title)->count(), "note '$title' must leave the tree");
    }

    private function fixtureRootNoteAndTwoFolders(): void
    {
        Note::create(owner: $this->user, title: 'Root');
        $target = Folder::create(owner: $this->user, name: 'Target');
        Note::create(owner: $this->user, title: 'TargetNote', folder: $target);
        $sibling = Folder::create(owner: $this->user, name: 'Sibling');
        Note::create(owner: $this->user, title: 'SiblingNote', folder: $sibling);
    }

    public function testClickFolderThenDeleteRemovesOnlyThatFolder(): void
    {
        $this->fixtureRootNoteAndTwoFolders();
        $this->openApp();
        $this->row('Target')->click();
        $this->clickDelete();

        $this->assertFolderGone('Target');
        $this->assertNoteGone('TargetNote');
        $this->assertFolderExists('Sibling');
        $this->assertNoteExists('SiblingNote', false);
        $this->assertNoteExists('Root');
        $this->assertSame(1, Folder::count(deleted_at: null));
        $this->assertSame(2, Note::count(deleted_at: null));
    }

    public function testCtrlClickTwoFoldersDeletesOnlyThoseTwo(): void
    {
        $a = Folder::create(owner: $this->user, name: 'Alpha');
        Note::create(owner: $this->user, title: 'AlphaNote', folder: $a);
        $b = Folder::create(owner: $this->user, name: 'Beta');
        Note::create(owner: $this->user, title: 'BetaNote', folder: $b);
        $c = Folder::create(owner: $this->user, name: 'Gamma');
        Note::create(owner: $this->user, title: 'GammaNote', folder: $c);
        Note::create(owner: $this->user, title: 'Root');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->ctrlClick('Beta');
        $this->clickDelete();

        $this->assertFolderGone('Alpha');
        $this->assertFolderGone('Beta');
        $this->assertNoteGone('AlphaNote');
        $this->assertNoteGone('BetaNote');
        $this->assertFolderExists('Gamma');
        $this->assertNoteExists('GammaNote', false);
        $this->assertNoteExists('Root');
    }

    public function testShiftRangeOfFoldersDeletesOnlyFoldersInRange(): void
    {
        foreach (['Alpha', 'Beta', 'Gamma'] as $name) {
            $folder = Folder::create(owner: $this->user, name: $name);
            Note::create(owner: $this->user, title: "{$name}Note", folder: $folder);
        }
        Note::create(owner: $this->user, title: 'Root');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->shiftClick('Beta');
        $this->clickDelete();

        $this->assertFolderGone('Alpha');
        $this->assertFolderGone('Beta');
        $this->assertFolderExists('Gamma');
        $this->assertNoteExists('GammaNote', false);
        $this->assertNoteExists('Root');
    }

    public function testDeleteFolderAfterOpeningNoteInsideAnotherFolder(): void
    {
        $other = Folder::create(owner: $this->user, name: 'Other');
        Note::create(owner: $this->user, title: 'OpenMe', body: 'x', folder: $other);
        Note::create(owner: $this->user, title: 'Root');
        $target = Folder::create(owner: $this->user, name: 'Target');
        Note::create(owner: $this->user, title: 'TargetNote', folder: $target);
        $this->openApp();
        $this->row('Other')->locator('.icon-chevron')->click();
        $this->row('OpenMe')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->row('Target')->click();
        $this->clickDelete();

        $this->assertFolderGone('Target');
        $this->assertNoteGone('TargetNote');
        $this->assertFolderExists('Other');
        $this->assertNoteExists('OpenMe', false);
        $this->assertNoteExists('Root');
    }

    public function testDeleteFolderAfterReloadKeepsRootNotes(): void
    {
        $this->fixtureRootNoteAndTwoFolders();
        $this->openApp();
        $this->row('Target')->click();
        $this->page->reload();
        $this->page->waitForSelector('#tree .row', ['state' => 'attached']);
        $this->page->waitForFunction('document.querySelector("#tree .row.selected") !== null', null, 3000);
        $this->clickDelete();

        $this->assertFolderGone('Target');
        $this->assertNoteGone('TargetNote');
        $this->assertFolderExists('Sibling');
        $this->assertNoteExists('Root');
    }

    public function testDeleteFolderWithRootNoteOpenAndDirtyDraftKeepsRootNote(): void
    {
        Note::create(owner: $this->user, title: 'Root', body: 'saved');
        $target = Folder::create(owner: $this->user, name: 'Target');
        Note::create(owner: $this->user, title: 'TargetNote', folder: $target);
        $this->openApp();
        $this->row('Root')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->fill('#body', 'unsaved');
        $this->waitForDraft();
        $this->row('Target')->click();
        $this->clickDelete();

        $this->assertFolderGone('Target');
        $this->assertNoteGone('TargetNote');
        $this->assertNoteExists('Root');
        $this->assertSame('saved', Note::get(title: 'Root')->body);
    }

    public function testDeselectedRootNoteIsNotDeletedWithFolder(): void
    {
        $this->fixtureRootNoteAndTwoFolders();
        $this->openApp();
        $this->row('Root')->click();
        $this->ctrlClick('Target');
        $this->ctrlClick('Root');
        $this->assertFalse($this->isSelected('Root'));
        $this->clickDelete();

        $this->assertFolderGone('Target');
        $this->assertNoteGone('TargetNote');
        $this->assertNoteExists('Root');
        $this->assertFolderExists('Sibling');
    }

    public function testNoteClickedThenFolderClickedThenDeleteRemovesOnlyFolder(): void
    {
        $this->fixtureRootNoteAndTwoFolders();
        $this->openApp();
        $this->row('Root')->click();
        $this->row('Target')->click();
        $this->assertFalse($this->isSelected('Root'));
        $this->clickDelete();

        $this->assertFolderGone('Target');
        $this->assertNoteExists('Root');
        $this->assertFolderExists('Sibling');
        $this->assertNoteExists('SiblingNote', false);
    }

    public function testConfirmCountsMatchWhatIsDeleted(): void
    {
        $p = Folder::create(owner: $this->user, name: 'P');
        Note::create(owner: $this->user, title: 'P1', folder: $p);
        Note::create(owner: $this->user, title: 'P2', folder: $p);
        $sub = Folder::create(owner: $this->user, name: 'Sub', parent: $p);
        Note::create(owner: $this->user, title: 'SubNote', folder: $sub);
        $q = Folder::create(owner: $this->user, name: 'Q');
        Note::create(owner: $this->user, title: 'QNote', folder: $q);
        Note::create(owner: $this->user, title: 'Root');
        $this->openApp();
        $this->row('P')->click();
        $this->ctrlClick('Q');
        $this->clickDelete();

        $confirms = $this->confirmMessages();
        $this->assertCount(1, $confirms);
        $this->assertStringContainsString('4 note(s)', $confirms[0]);
        $this->assertStringContainsString('3 folder(s)', $confirms[0]);
        $this->assertSame(4, Note::count(binned: true));
        $this->assertSame(3, Folder::count(binned: true));
        $this->assertNoteExists('Root');
    }

    public function testShiftRangeFromHiddenAnchorDeletesOnlyTheClickedFolder(): void
    {
        $box = Folder::create(owner: $this->user, name: 'Box');
        Note::create(owner: $this->user, title: 'Hidden', folder: $box);
        $this->fixtureRootNoteAndTwoFolders();
        $this->openApp();
        $this->row('Box')->locator('.icon-chevron')->click();
        $this->row('Hidden')->click();
        $this->row('Box')->locator('.icon-chevron')->click();
        $this->assertSame(0, $this->row('Hidden')->count());
        $this->shiftClick('Target');
        $this->clickDelete();

        $this->assertFolderGone('Target');
        $this->assertNoteGone('TargetNote');
        $this->assertNoteExists('Hidden', false);
        $this->assertFolderExists('Box');
        $this->assertNoteExists('Root');
        $this->assertFolderExists('Sibling');
        $this->assertNoteExists('SiblingNote', false);
    }
}
