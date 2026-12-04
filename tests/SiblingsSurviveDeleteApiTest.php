<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * Deleting a folder must only remove that folder and its content. Notes and folders on the same
 * level (root or the same parent) must survive, on both DELETE /api/folders/<id>/ and POST /api/delete/.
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
        $this->assertNotNull($this->noteRow($rootNote), 'root note must survive');
        $this->assertNull($this->folderRow($folder));
        $this->assertSame(1, $this->noteCount());
    }

    public function testRootNoteSurvivesDeleteBulkEndpoint(): void
    {
        $folder = $this->insertFolder('F');
        $this->insertNote('Inside', $folder);
        $rootNote = $this->insertNote('Root');

        $response = $this->delete([$this->item('folder', $folder)]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['deleted' => ['folders' => 1, 'notes' => 0]], $response->decoded());
        $this->assertNotNull($this->noteRow($rootNote), 'root note must survive');
        $this->assertSame(1, $this->noteCount());
    }

    public function testRootSiblingFolderSurvivesDeleteFolderEndpoint(): void
    {
        $target = $this->insertFolder('Target');
        $this->insertNote('TargetNote', $target);
        $sibling = $this->insertFolder('Sibling');
        $siblingNote = $this->insertNote('SiblingNote', $sibling);

        $response = $this->deleteFolderEndpoint($target);

        $this->assertSame(204, $response->status(), $response->body());
        $this->assertNotNull($this->folderRow($sibling), 'sibling folder must survive');
        $this->assertNotNull($this->noteRow($siblingNote), 'note in sibling folder must survive');
        $this->assertSame(1, $this->folderCount());
        $this->assertSame(1, $this->noteCount());
    }

    public function testRootSiblingFolderSurvivesDeleteBulkEndpoint(): void
    {
        $target = $this->insertFolder('Target');
        $sibling = $this->insertFolder('Sibling');
        $siblingNote = $this->insertNote('SiblingNote', $sibling);

        $response = $this->delete([$this->item('folder', $target)]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertNotNull($this->folderRow($sibling), 'sibling folder must survive');
        $this->assertNotNull($this->noteRow($siblingNote), 'note in sibling folder must survive');
        $this->assertSame(1, $this->folderCount());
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
        $this->assertNull($this->folderRow($a));
        $this->assertNull($this->folderRow($b));
        $this->assertNotNull($this->folderRow($c), 'unselected sibling folder must survive');
        $this->assertNotNull($this->noteRow($cNote));
        $this->assertNotNull($this->noteRow($rootNote), 'root note must survive');
        $this->assertSame(2, $this->noteCount());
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
        $this->assertNull($this->noteRow($inside));
        $this->assertNull($this->noteRow($selectedNote));
        $this->assertNotNull($this->noteRow($keep), 'unselected root note must survive');
        $this->assertSame(1, $this->noteCount());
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
        $this->assertNotNull($this->folderRow($parent));
        $this->assertNotNull($this->noteRow($parentNote), 'note in parent folder must survive');
        $this->assertNotNull($this->folderRow($sibling), 'sibling subfolder must survive');
        $this->assertNotNull($this->noteRow($siblingNote));
        $this->assertNull($this->folderRow($target));
        $this->assertSame($parent, $this->folderRow($sibling)['parent_id']);
        $this->assertSame(2, $this->noteCount());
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
        $this->assertNotNull($this->noteRow($parentNote), 'note in parent folder must survive');
        $this->assertNotNull($this->folderRow($sibling), 'sibling subfolder must survive');
        $this->assertNotNull($this->noteRow($siblingNote));
        $this->assertSame(2, $this->folderCount());
    }

    public function testSameNamedRootFoldersAreDistinct(): void
    {
        $first = $this->insertFolder('Same');
        $second = $this->insertFolder('Same');
        $firstNote = $this->insertNote('InFirst', $first);
        $secondNote = $this->insertNote('InSecond', $second);

        $response = $this->deleteFolderEndpoint($first);

        $this->assertSame(204, $response->status(), $response->body());
        $this->assertNull($this->folderRow($first));
        $this->assertNull($this->noteRow($firstNote));
        $this->assertNotNull($this->folderRow($second), 'same-named sibling folder must survive');
        $this->assertNotNull($this->noteRow($secondNote));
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
        $this->assertNull($this->folderRow($a));
        $this->assertNotNull($this->folderRow($b), 'same-named sibling subfolder must survive');
        $this->assertNotNull($this->noteRow($bNote));
        $this->assertNotNull($this->noteRow($parentNote));
    }

    public function testSameTitleNoteAndFolderAreNotConfused(): void
    {
        $folder = $this->insertFolder('Dup');
        $this->insertNote('Inside', $folder);
        $sameTitleNote = $this->insertNote('Dup');

        $response = $this->deleteFolderEndpoint($folder);

        $this->assertSame(204, $response->status(), $response->body());
        $this->assertNotNull($this->noteRow($sameTitleNote), 'note with the folder name must survive');
    }
}
