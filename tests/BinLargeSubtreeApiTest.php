<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * Soft delete and restore of big subtrees: a 64-level folder chain and a folder with more than 1000 items.
 * Each must be binned and restored in one call without error (bulk UPDATEs, chunked IN lists).
 */
final class BinLargeSubtreeApiTest extends BulkApiTestCase
{
    private function countWhere(string $table, string $condition): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM $table WHERE $condition")->fetchColumn();
    }

    public function testSixtyFourLevelChainIsBinnedAndRestoredInOneCallEach(): void
    {
        $chain = $this->buildChain(64);
        $this->insertNote('Top', $chain[0]);
        $middle = $this->insertNote('Middle', $chain[32]);
        $deepest = $this->insertNote('Deepest', $chain[63]);

        $delete = $this->api('DELETE', "/api/folders/$chain[0]/");

        $this->assertSame(204, $delete->status(), $delete->body());
        $this->assertSame(64, $this->countWhere('folders', 'deleted_at IS NOT NULL'));
        $this->assertSame(3, $this->countWhere('notes', 'deleted_at IS NOT NULL'));
        $this->assertSame(1, (int) $this->pdo->query(
            'SELECT COUNT(DISTINCT deleted_at) FROM (SELECT deleted_at FROM folders UNION ALL SELECT deleted_at FROM notes) AS s'
        )->fetchColumn(), 'the whole chain shares one deleted_at');

        $bin = $this->api('GET', '/api/bin/')->decoded();
        $this->assertSame([$chain[0]], array_column($bin['folders'], 'id'));
        $this->assertSame([], $bin['notes']);

        $restore = $this->api('POST', '/api/bin/restore/', ['type' => 'folder', 'id' => $chain[0]]);

        $this->assertSame(200, $restore->status(), $restore->body());
        $this->assertSame(['restored' => ['folders' => 64, 'notes' => 3]], $restore->decoded());
        $this->assertSame(0, $this->countWhere('folders', 'deleted_at IS NOT NULL'));
        $this->assertSame(0, $this->countWhere('notes', 'deleted_at IS NOT NULL'));
        $this->assertNull($this->folderRow($chain[0])['parent_id']);
        $this->assertSame($chain[62], $this->folderRow($chain[63])['parent_id']);
        $this->assertSame($chain[32], $this->noteRow($middle)['folder_id']);
        $this->assertSame($chain[63], $this->noteRow($deepest)['folder_id']);
    }

    public function testMoreThanOneThousandItemsAreBinnedAndRestoredInOneCallEach(): void
    {
        $folder = $this->insertFolder('Big');
        $sub = $this->insertFolder('Sub', $folder);
        $this->bulkInsertNotes(1200, $folder);
        $this->bulkInsertNotes(5, $sub);
        $this->assertSame(1205, $this->noteCount(), 'control: fixture has 1205 notes');

        $delete = $this->api('DELETE', "/api/folders/$folder/");

        $this->assertSame(204, $delete->status(), $delete->body());
        $this->assertSame(1205, $this->countWhere('notes', 'deleted_at IS NOT NULL'));
        $this->assertSame(0, $this->countWhere('notes', 'deleted_at IS NULL'));
        $this->assertSame(2, $this->countWhere('folders', 'deleted_at IS NOT NULL'));
        $this->assertSame([$folder], array_column($this->api('GET', '/api/bin/')->decoded()['folders'], 'id'));

        $restore = $this->api('POST', '/api/bin/restore/', ['type' => 'folder', 'id' => $folder]);

        $this->assertSame(200, $restore->status(), $restore->body());
        $this->assertSame(['restored' => ['folders' => 2, 'notes' => 1205]], $restore->decoded());
        $this->assertSame(1205, $this->countWhere('notes', 'deleted_at IS NULL'));
        $this->assertSame(0, $this->countWhere('folders', 'deleted_at IS NOT NULL'));
    }

    public function testBulkDeleteBinsAThousandItemSubtreeInOneCall(): void
    {
        $folder = $this->insertFolder('Big');
        $this->bulkInsertNotes(1100, $folder);

        $response = $this->delete([$this->item('folder', $folder)]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['deleted' => ['folders' => 1, 'notes' => 0]], $response->decoded());
        $this->assertSame(1100, $this->countWhere('notes', 'deleted_at IS NOT NULL'));
    }
}
