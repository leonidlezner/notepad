<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * Soft delete (migration 004): DELETE /api/notes/<id>/, DELETE /api/folders/<id>/ and POST /api/delete/
 * keep the rows and set deleted_at. A binned item behaves like a missing one on every existing route.
 */
final class SoftDeleteApiTest extends BulkApiTestCase
{
    private const DB_TIMESTAMP = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/';

    /** Positive control: a live folder must be readable, so a 404 from a broken route cannot pass a negative test. */
    private function assertFolderReadLive(string $folder): void
    {
        $this->assertSame(200, $this->api('GET', "/api/folders/$folder/")->status(), 'positive control');
    }

    // ---------- Single note ----------

    public function testDeleteNoteKeepsRowAndSetsDeletedAt(): void
    {
        $note = $this->insertNote('Keep me', null, null, 'body', null, '2020-01-01 00:00:00.000000');
        $before = $this->noteRow($note);

        $response = $this->api('DELETE', "/api/notes/$note/");

        $this->assertSame(204, $response->status(), $response->body());
        $this->assertSame('', $response->body());
        $row = $this->noteRow($note);
        $this->assertNotNull($row, 'soft delete must keep the row');
        $this->assertMatchesRegularExpression(self::DB_TIMESTAMP, (string) $row['deleted_at']);
        $this->assertSame($before['updated_at'], $row['updated_at'], 'soft delete must not change updated_at');
        $this->assertSame(['Keep me', 'body'], [$row['title'], $row['body']]);
        $this->assertSame(1, $this->noteCount());
        $this->assertSame(0, $this->liveNoteCount());
    }

    public function testDeletedNoteIsNotFoundOnGetPutAndDelete(): void
    {
        $control = $this->insertNote('Control');
        $this->assertSame(200, $this->api('GET', "/api/notes/$control/")->status(), 'positive control');
        $note = $this->insertNote('Gone', null, null, 'text');
        $updatedAt = $this->isoOf($this->noteRow($note)['updated_at']);
        $this->assertSame(204, $this->api('DELETE', "/api/notes/$note/")->status());
        $row = $this->noteRow($note);
        $this->assertNotNull($row, 'soft delete must keep the row');
        $this->assertNotNull($row['deleted_at']);

        $this->assertJsonError($this->api('GET', "/api/notes/$note/"), 404, 'not found');
        $this->assertJsonError(
            $this->api('PUT', "/api/notes/$note/", ['title' => 'x', 'body' => 'x', 'updated_at' => $updatedAt]),
            404,
            'not found',
        );
        $this->assertJsonError($this->api('DELETE', "/api/notes/$note/"), 404, 'not found');

        $after = $this->noteRow($note);
        $this->assertSame(['Gone', 'text', $row['updated_at'], $row['deleted_at']], [$after['title'], $after['body'], $after['updated_at'], $after['deleted_at']]);
    }

    public function testDeletedNoteDisappearsFromTree(): void
    {
        $note = $this->insertNote('Gone');
        $kept = $this->insertNote('Kept');
        $this->assertSame(200, $this->api('GET', '/api/tree/')->status(), 'positive control');

        $this->assertSame(204, $this->api('DELETE', "/api/notes/$note/")->status());

        $data = $this->api('GET', '/api/tree/')->decoded();
        $this->assertSame([$kept], array_column($data['notes'], 'id'));
    }

    // ---------- Folder subtree ----------

    public function testDeleteFolderMarksWholeSubtreeWithOneTimestamp(): void
    {
        $root = $this->insertFolder('Root');
        $child = $this->insertFolder('Child', $root);
        $grand = $this->insertFolder('Grand', $child);
        $rootNote = $this->insertNote('R', $root);
        $deepNote = $this->insertNote('D', $grand);

        $response = $this->api('DELETE', "/api/folders/$root/");

        $this->assertSame(204, $response->status(), $response->body());
        $stamps = [];
        foreach ([$root, $child, $grand] as $folder) {
            $stamps[] = $this->deletedAt('folders', $folder);
        }
        foreach ([$rootNote, $deepNote] as $note) {
            $stamps[] = $this->deletedAt('notes', $note);
        }
        foreach ($stamps as $stamp) {
            $this->assertNotNull($stamp, 'every item of the subtree must be binned');
            $this->assertMatchesRegularExpression(self::DB_TIMESTAMP, $stamp);
        }
        $this->assertCount(1, array_unique($stamps), 'the whole subtree must share one deleted_at');
        $this->assertSame(3, $this->folderCount(), 'folder rows are kept');
        $this->assertSame(2, $this->noteCount(), 'note rows are kept');
    }

    public function testDeleteFolderLeavesSiblingsAlive(): void
    {
        $parent = $this->insertFolder('Parent');
        $target = $this->insertFolder('Target', $parent);
        $this->insertNote('InTarget', $target);
        $sibling = $this->insertFolder('Sibling', $parent);
        $siblingNote = $this->insertNote('InSibling', $sibling);
        $parentNote = $this->insertNote('InParent', $parent);

        $this->assertSame(204, $this->api('DELETE', "/api/folders/$target/")->status());

        $this->assertFolderAlive($parent);
        $this->assertFolderAlive($sibling);
        $this->assertNoteAlive($siblingNote);
        $this->assertNoteAlive($parentNote);
        $this->assertSame($parent, $this->folderRow($sibling)['parent_id']);
    }

    public function testDeletedFolderDisappearsFromTree(): void
    {
        $gone = $this->insertFolder('Gone');
        $this->insertNote('Inside', $gone);
        $kept = $this->insertFolder('Kept');

        $this->assertSame(204, $this->api('DELETE', "/api/folders/$gone/")->status());

        $data = $this->api('GET', '/api/tree/')->decoded();
        $this->assertSame([$kept], array_column($data['folders'], 'id'));
        $this->assertSame([], $data['notes']);
    }

    public function testBinnedFolderAndItsInnerItemsAreNotFoundOnEveryRoute(): void
    {
        $outer = $this->insertFolder('Outer');
        $this->assertFolderReadLive($outer);
        $inner = $this->insertFolder('Inner', $outer);
        $innerNote = $this->insertNote('InnerNote', $inner, null, 'inner body');
        $outerNote = $this->insertNote('OuterNote', $outer, null, 'outer body');
        $innerUpdated = $this->isoOf($this->noteRow($innerNote)['updated_at']);
        $outerUpdated = $this->isoOf($this->noteRow($outerNote)['updated_at']);
        $this->assertSame(204, $this->api('DELETE', "/api/folders/$outer/")->status());

        foreach ([$outer, $inner] as $folder) {
            $this->assertJsonError($this->api('GET', "/api/folders/$folder/"), 404, 'not found');
            $this->assertJsonError($this->api('PATCH', "/api/folders/$folder/", ['name' => 'Renamed']), 404, 'not found');
            $this->assertJsonError($this->api('DELETE', "/api/folders/$folder/"), 404, 'not found');
        }
        foreach ([$innerNote => $innerUpdated, $outerNote => $outerUpdated] as $note => $updatedAt) {
            $this->assertJsonError($this->api('GET', "/api/notes/$note/"), 404, 'not found');
            $this->assertJsonError(
                $this->api('PUT', "/api/notes/$note/", ['title' => 'x', 'body' => 'x', 'updated_at' => $updatedAt]),
                404,
                'not found',
            );
            $this->assertJsonError($this->api('DELETE', "/api/notes/$note/"), 404, 'not found');
        }

        $this->assertNoteBinned($innerNote);
        $this->assertFolderBinned($inner);
        $this->assertSame('inner body', $this->noteRow($innerNote)['body']);
        $this->assertSame('outer body', $this->noteRow($outerNote)['body']);
    }

    public function testDeletedFolderCountsIgnoreBinnedInnerItems(): void
    {
        $root = $this->insertFolder('Root');
        $alive = $this->insertFolder('Alive', $root);
        $this->insertNote('AliveNote', $alive);
        $binnedFolder = $this->insertFolder('BinnedFolder', $root);
        $this->insertNote('InBinned', $binnedFolder);
        $binnedNote = $this->insertNote('BinnedNote', $root);
        $this->assertSame(200, $this->api('GET', "/api/folders/$root/")->status(), 'positive control');

        $this->assertSame(204, $this->api('DELETE', "/api/folders/$binnedFolder/")->status());
        $this->assertSame(204, $this->api('DELETE', "/api/notes/$binnedNote/")->status());

        $data = $this->api('GET', "/api/folders/$root/")->decoded();
        $this->assertSame(1, $data['folder_count']);
        $this->assertSame(1, $data['note_count']);
    }

    // ---------- Bulk delete ----------

    public function testBulkDeleteMarksEverySelectedSubtreeWithOneTimestamp(): void
    {
        $folder = $this->insertFolder('F');
        $sub = $this->insertFolder('Sub', $folder);
        $inFolder = $this->insertNote('InF', $folder);
        $inSub = $this->insertNote('InSub', $sub);
        $note = $this->insertNote('Selected');
        $keep = $this->insertNote('Keep');

        $response = $this->delete([$this->item('folder', $folder), $this->item('note', $note)]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['deleted' => ['folders' => 1, 'notes' => 1]], $response->decoded());
        $stamps = [
            $this->deletedAt('folders', $folder),
            $this->deletedAt('folders', $sub),
            $this->deletedAt('notes', $inFolder),
            $this->deletedAt('notes', $inSub),
            $this->deletedAt('notes', $note),
        ];
        foreach ($stamps as $stamp) {
            $this->assertNotNull($stamp);
        }
        $this->assertCount(1, array_unique($stamps), 'one timestamp for the whole request');
        $this->assertNoteAlive($keep);
    }

    public function testBulkDeleteWithBinnedNoteIsNotFoundAndChangesNothing(): void
    {
        $this->assertDeleteEndpointLive();
        $binned = $this->insertNote('Binned');
        $this->assertSame(204, $this->api('DELETE', "/api/notes/$binned/")->status());
        $alive = $this->insertNote('Alive');

        $response = $this->delete([$this->item('note', $alive), $this->item('note', $binned)]);

        $this->assertJsonError($response, 404, 'not found');
        $this->assertNoteAlive($alive, 'all or nothing');
        $this->assertNoteBinned($binned);
    }

    public function testBulkDeleteWithBinnedFolderIsNotFoundAndChangesNothing(): void
    {
        $this->assertDeleteEndpointLive();
        $binnedFolder = $this->insertFolder('Binned');
        $this->insertNote('InBinned', $binnedFolder);
        $this->assertSame(204, $this->api('DELETE', "/api/folders/$binnedFolder/")->status());
        $alive = $this->insertFolder('Alive');
        $aliveNote = $this->insertNote('AliveNote', $alive);

        $response = $this->delete([$this->item('folder', $alive), $this->item('folder', $binnedFolder)]);

        $this->assertJsonError($response, 404, 'not found');
        $this->assertFolderAlive($alive, 'all or nothing');
        $this->assertNoteAlive($aliveNote);
    }

    public function testBulkDeleteOfInnerBinnedItemIsNotFound(): void
    {
        $this->assertDeleteEndpointLive();
        $folder = $this->insertFolder('F');
        $inner = $this->insertNote('Inner', $folder);
        $this->assertSame(204, $this->api('DELETE', "/api/folders/$folder/")->status());

        $response = $this->delete([$this->item('note', $inner)]);

        $this->assertJsonError($response, 404, 'not found');
        $this->assertNoteBinned($inner);
    }

    // ---------- Creating and moving around the bin ----------

    public function testCreatingInsideBinnedFolderIsNotFound(): void
    {
        $folder = $this->insertFolder('F');
        $this->assertSame(204, $this->api('DELETE', "/api/folders/$folder/")->status());
        $folders = $this->folderCount();
        $notes = $this->noteCount();

        $this->assertJsonError($this->api('POST', '/api/folders/', ['name' => 'Sub', 'parent' => $folder]), 404, 'not found');
        $this->assertJsonError($this->api('POST', '/api/notes/', ['folder' => $folder]), 404, 'not found');

        $this->assertSame($folders, $this->folderCount());
        $this->assertSame($notes, $this->noteCount());
        $this->assertSame(201, $this->api('POST', '/api/folders/', ['name' => 'Live'])->status(), 'positive control');
    }

    public function testMoveIgnoresBinnedSourcesAndTargets(): void
    {
        $this->assertMoveEndpointLive();
        $target = $this->insertFolder('Target');
        $note = $this->insertNote('Alive');
        $folder = $this->insertFolder('AliveFolder');
        $binnedNote = $this->insertNote('BinnedNote');
        $binnedFolder = $this->insertFolder('BinnedFolder');
        $this->assertSame(204, $this->api('DELETE', "/api/notes/$binnedNote/")->status());
        $this->assertSame(204, $this->api('DELETE', "/api/folders/$binnedFolder/")->status());

        $this->assertJsonError($this->move([$this->item('note', $binnedNote)], $target), 404, 'not found');
        $this->assertJsonError($this->move([$this->item('folder', $binnedFolder)], $target), 404, 'not found');
        $this->assertJsonError($this->move([$this->item('note', $note)], $binnedFolder), 404, 'not found');
        $this->assertJsonError($this->move([$this->item('folder', $folder)], $binnedFolder), 404, 'not found');

        $this->assertNull($this->noteRow($note)['folder_id']);
        $this->assertNull($this->folderRow($folder)['parent_id']);
        $this->assertNull($this->noteRow($binnedNote)['folder_id']);
        $this->assertNull($this->folderRow($binnedFolder)['parent_id']);
        $this->assertNotNull($this->noteRow($binnedNote)['deleted_at']);
    }

    public function testMoveInsideBinnedFolderTreeIsNotFound(): void
    {
        $this->assertMoveEndpointLive();
        $binned = $this->insertFolder('Binned');
        $inner = $this->insertFolder('Inner', $binned);
        $note = $this->insertNote('Alive');
        $this->assertSame(204, $this->api('DELETE', "/api/folders/$binned/")->status());

        $this->assertJsonError($this->move([$this->item('note', $note)], $inner), 404, 'not found');
        $this->assertNull($this->noteRow($note)['folder_id']);
    }
}
