<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * Deleting a folder must only bin that folder and its content. Notes and folders on the same
 * level (root or the same parent) must stay alive, on both DELETE /api/folders/<id>/ and POST /api/delete/.
 */
final class SiblingsSurviveDeleteApiTest extends BulkApiTestCase
{
    private function deleteFolderEndpoint(string $folderId): \Notebook\Response
    {
        return $this->api('DELETE', "/api/folders/$folderId/");
    }

    public function testRootNoteSurvivesDeleteFolderEndpoint(): void
    {
        $folder = $this->insertFolder('F');
        $this->insertNote('Inside', $folder);
        $rootNote = $this->insertNote('Root');

        $response = $this->deleteFolderEndpoint($folder);

        $this->assertSame(204, $response->status(), $response->body());
        $this->assertNoteAlive($rootNote, 'root note must survive');
        $this->assertFolderBinned($folder);
        $this->assertSame(1, $this->liveNoteCount());
    }

    public function testRootNoteSurvivesDeleteBulkEndpoint(): void
    {
        $folder = $this->insertFolder('F');
        $this->insertNote('Inside', $folder);
        $rootNote = $this->insertNote('Root');

        $response = $this->delete([$this->item('folder', $folder)]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['deleted' => ['folders' => 1, 'notes' => 0]], $response->decoded());
        $this->assertNoteAlive($rootNote, 'root note must survive');
        $this->assertSame(1, $this->liveNoteCount());
    }

    public function testRootSiblingFolderSurvivesDeleteFolderEndpoint(): void
    {
        $target = $this->insertFolder('Target');
        $this->insertNote('TargetNote', $target);
        $sibling = $this->insertFolder('Sibling');
        $siblingNote = $this->insertNote('SiblingNote', $sibling);

        $response = $this->deleteFolderEndpoint($target);

        $this->assertSame(204, $response->status(), $response->body());
        $this->assertFolderAlive($sibling, 'sibling folder must survive');
        $this->assertNoteAlive($siblingNote, 'note in sibling folder must survive');
        $this->assertSame(1, $this->liveFolderCount());
        $this->assertSame(1, $this->liveNoteCount());
    }

    public function testRootSiblingFolderSurvivesDeleteBulkEndpoint(): void
    {
        $target = $this->insertFolder('Target');
        $sibling = $this->insertFolder('Sibling');
        $siblingNote = $this->insertNote('SiblingNote', $sibling);

        $response = $this->delete([$this->item('folder', $target)]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertFolderAlive($sibling, 'sibling folder must survive');
        $this->assertNoteAlive($siblingNote, 'note in sibling folder must survive');
        $this->assertSame(1, $this->liveFolderCount());
    }

    public function testSeveralFoldersDeletedTogetherLeaveOtherRootItems(): void
    {
        $a = $this->insertFolder('A');
        $b = $this->insertFolder('B');
        $c = $this->insertFolder('C');
        $this->insertNote('InA', $a);
        $this->insertNote('InB', $b);
        $cNote = $this->insertNote('InC', $c);
        $rootNote = $this->insertNote('Root');

        $response = $this->delete([$this->item('folder', $a), $this->item('folder', $b)]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['deleted' => ['folders' => 2, 'notes' => 0]], $response->decoded());
        $this->assertFolderBinned($a);
        $this->assertFolderBinned($b);
        $this->assertFolderAlive($c, 'unselected sibling folder must survive');
        $this->assertNoteAlive($cNote);
        $this->assertNoteAlive($rootNote, 'root note must survive');
        $this->assertSame(2, $this->liveNoteCount());
    }

    public function testFolderPlusNoteDeletedTogetherLeaveOtherRootNotes(): void
    {
        $folder = $this->insertFolder('F');
        $inside = $this->insertNote('Inside', $folder);
        $selectedNote = $this->insertNote('Selected');
        $keep = $this->insertNote('Keep');

        $response = $this->delete([$this->item('folder', $folder), $this->item('note', $selectedNote)]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['deleted' => ['folders' => 1, 'notes' => 1]], $response->decoded());
        $this->assertNoteBinned($inside);
        $this->assertNoteBinned($selectedNote);
        $this->assertNoteAlive($keep, 'unselected root note must survive');
        $this->assertSame(1, $this->liveNoteCount());
    }

    public function testNestedSubfolderDeleteKeepsParentNotesAndFolders(): void
    {
        $parent = $this->insertFolder('Parent');
        $parentNote = $this->insertNote('ParentNote', $parent);
        $target = $this->insertFolder('Target', $parent);
        $this->insertNote('TargetNote', $target);
        $sibling = $this->insertFolder('Sibling', $parent);
        $siblingNote = $this->insertNote('SiblingNote', $sibling);

        $response = $this->deleteFolderEndpoint($target);

        $this->assertSame(204, $response->status(), $response->body());
        $this->assertFolderAlive($parent);
        $this->assertNoteAlive($parentNote, 'note in parent folder must survive');
        $this->assertFolderAlive($sibling, 'sibling subfolder must survive');
        $this->assertNoteAlive($siblingNote);
        $this->assertFolderBinned($target);
        $this->assertSame($parent, $this->folderRow($sibling)['parent_id']);
        $this->assertSame(2, $this->liveNoteCount());
    }

    public function testNestedSubfolderBulkDeleteKeepsParentNotesAndFolders(): void
    {
        $parent = $this->insertFolder('Parent');
        $parentNote = $this->insertNote('ParentNote', $parent);
        $target = $this->insertFolder('Target', $parent);
        $sibling = $this->insertFolder('Sibling', $parent);
        $siblingNote = $this->insertNote('SiblingNote', $sibling);

        $response = $this->delete([$this->item('folder', $target)]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertNoteAlive($parentNote, 'note in parent folder must survive');
        $this->assertFolderAlive($sibling, 'sibling subfolder must survive');
        $this->assertNoteAlive($siblingNote);
        $this->assertSame(2, $this->liveFolderCount());
    }

    public function testSameNamedRootFoldersAreDistinct(): void
    {
        $first = $this->insertFolder('Same');
        $second = $this->insertFolder('Same');
        $firstNote = $this->insertNote('InFirst', $first);
        $secondNote = $this->insertNote('InSecond', $second);

        $response = $this->deleteFolderEndpoint($first);

        $this->assertSame(204, $response->status(), $response->body());
        $this->assertFolderBinned($first);
        $this->assertNoteBinned($firstNote);
        $this->assertFolderAlive($second, 'same-named sibling folder must survive');
        $this->assertNoteAlive($secondNote);
    }

    public function testSameNamedNestedFoldersAreDistinct(): void
    {
        $parent = $this->insertFolder('Parent');
        $a = $this->insertFolder('Same', $parent);
        $b = $this->insertFolder('Same', $parent);
        $bNote = $this->insertNote('InB', $b);
        $parentNote = $this->insertNote('ParentNote', $parent);

        $response = $this->delete([$this->item('folder', $a)]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertFolderBinned($a);
        $this->assertFolderAlive($b, 'same-named sibling subfolder must survive');
        $this->assertNoteAlive($bNote);
        $this->assertNoteAlive($parentNote);
    }

    public function testSameTitleNoteAndFolderAreNotConfused(): void
    {
        $folder = $this->insertFolder('Dup');
        $this->insertNote('Inside', $folder);
        $sameTitleNote = $this->insertNote('Dup');

        $response = $this->deleteFolderEndpoint($folder);

        $this->assertSame(204, $response->status(), $response->body());
        $this->assertNoteAlive($sameTitleNote, 'note with the folder name must survive');
    }
}
