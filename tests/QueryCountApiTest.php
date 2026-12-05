<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * Bulk move/delete must not issue per-item or per-level SQL. Counts come from the session
 * 'Questions' status (SQL statements sent on this connection); the trailing SHOW is subtracted.
 */
final class QueryCountApiTest extends BulkApiTestCase
{
    private const MAX_STATEMENTS = 15;

    /** Runs $request and returns how many SQL statements it sent, not counting the counter read itself. */
    private function countStatements(callable $request): array
    {
        $before = $this->statementCount();
        $response = $request();
        $after = $this->statementCount();

        return [$response, $after - $before - 1];
    }

    public function testMoveQueryCountIsIndependentOfItemsAndDepth(): void
    {
        $chain = $this->buildChain(40);
        $target = $chain[39];
        $folderIds = [];
        $rows = [];
        for ($i = 0; $i < 50; $i++) {
            $id = $this->uuid4();
            $folderIds[] = $id;
            $rows[] = ['id' => $id, 'parent' => null, 'name' => "F$i"];
        }
        $this->bulkInsertFolders($rows);
        $noteIds = $this->bulkInsertNotes(50);
        $items = [
            ...array_map(fn (string $f): array => $this->item('folder', $f), $folderIds),
            ...array_map(fn (string $n): array => $this->item('note', $n), $noteIds),
        ];

        [$response, $statements] = $this->countStatements(fn () => $this->move($items, $target));

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['moved' => ['folders' => 50, 'notes' => 50]], $response->decoded());
        $this->assertLessThanOrEqual(
            self::MAX_STATEMENTS,
            $statements,
            "move sent $statements statements for 100 items at depth 40"
        );
        $this->assertSame(50, (int) $this->pdo->query("SELECT COUNT(*) FROM folders WHERE parent_id = '$target'")->fetchColumn());
        $this->assertSame(50, (int) $this->pdo->query("SELECT COUNT(*) FROM notes WHERE folder_id = '$target'")->fetchColumn());
    }

    public function testDeleteQueryCountIsIndependentOfItemCount(): void
    {
        $folderIds = [];
        $rows = [];
        for ($i = 0; $i < 50; $i++) {
            $id = $this->uuid4();
            $folderIds[] = $id;
            $rows[] = ['id' => $id, 'parent' => null, 'name' => "F$i"];
        }
        $this->bulkInsertFolders($rows);
        $noteIds = $this->bulkInsertNotes(50);
        $items = [
            ...array_map(fn (string $f): array => $this->item('folder', $f), $folderIds),
            ...array_map(fn (string $n): array => $this->item('note', $n), $noteIds),
        ];

        [$response, $statements] = $this->countStatements(fn () => $this->delete($items));

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['deleted' => ['folders' => 50, 'notes' => 50]], $response->decoded());
        $this->assertLessThanOrEqual(
            self::MAX_STATEMENTS,
            $statements,
            "delete sent $statements statements for 100 items"
        );
        $this->assertSame(0, $this->liveFolderCount());
        $this->assertSame(0, $this->liveNoteCount());
    }
}
