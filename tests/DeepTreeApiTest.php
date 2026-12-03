<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\FolderGraph;

/** Depth cap (64 levels, top-level folder = 1), cycle rules on deep chains, through POST /api/move/. */
final class DeepTreeApiTest extends BulkApiTestCase
{
    /** @return array<string, ?string> */
    private function snapshotFolders(): array
    {
        return $this->folderParents();
    }

    public function testMaxDepthConstantIs64(): void
    {
        $this->assertSame(64, FolderGraph::MAX_DEPTH);
    }

    public function testMoveToTargetResultingInDepth64IsOk(): void
    {
        $chain = $this->buildChain(63); // deepest folder has depth 63
        $folder = $this->insertFolder('Top');

        $response = $this->move([$this->item('folder', $folder)], $chain[62]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['moved' => ['folders' => 1, 'notes' => 0]], $response->decoded());
        $this->assertSame($chain[62], $this->folderRow($folder)['parent_id']);
    }

    public function testMoveToTargetResultingInDepth65IsRejected(): void
    {
        $chain = $this->buildChain(64); // deepest folder has depth 64
        $folder = $this->insertFolder('Top');
        $before = $this->snapshotFolders();

        $response = $this->move([$this->item('folder', $folder)], $chain[63]);

        $this->assertSame(400, $response->status(), $response->body());
        $this->assertSame($before, $this->snapshotFolders());
    }

    public function testMovingSubtreeThatExceedsDepthIsRejectedWholeBatch(): void
    {
        $chain = $this->buildChain(60); // deepest depth 60
        $subtree = $this->buildChain(5); // subtree height 5 -> under depth 60 the bottom lands at 65
        $note = $this->insertNote('N');
        $before = $this->snapshotFolders();
        $beforeNotes = $this->noteFolders();

        $response = $this->move([$this->item('folder', $subtree[0]), $this->item('note', $note)], $chain[59]);

        $this->assertSame(400, $response->status(), $response->body());
        $this->assertSame($before, $this->snapshotFolders());
        $this->assertSame($beforeNotes, $this->noteFolders());
    }

    public function testMovingSubtreeLandingExactlyAt64IsOk(): void
    {
        $chain = $this->buildChain(59); // deepest depth 59 -> subtree bottom lands at 64
        $subtree = $this->buildChain(5);

        $response = $this->move([$this->item('folder', $subtree[0])], $chain[58]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame($chain[58], $this->folderRow($subtree[0])['parent_id']);
    }

    public function testMovingTopOfDeepChainIntoDeepestDescendantIsRejected(): void
    {
        $chain = $this->buildChain(60);
        $before = $this->snapshotFolders();

        $response = $this->move([$this->item('folder', $chain[0])], $chain[59]);

        $this->assertSame(400, $response->status(), $response->body());
        $this->assertSame($before, $this->snapshotFolders());
    }
}
