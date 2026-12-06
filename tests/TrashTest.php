<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\FolderGraph;
use Notebook\Trash;
use PHPUnit\Framework\TestCase;

/** Pure bin rules: where restored items go and which ids a binned subtree holds. No database. */
final class TrashTest extends TestCase
{
    /** A chain c1 -> c2 -> ... -> cN (c1 is top-level). @return array<string, ?string> */
    private function chain(int $length, string $prefix = 'c'): array
    {
        $parents = [];
        for ($i = 1; $i <= $length; $i++) {
            $parents["$prefix$i"] = $i === 1 ? null : $prefix . ($i - 1);
        }
        return $parents;
    }

    /** A binned subtree whose root points at a parent that is not in the graph. */
    private function subtreeOfHeight(int $height, string $root = 'r'): FolderGraph
    {
        $parents = [$root => 'gone'];
        for ($i = 1; $i < $height; $i++) {
            $parents["$root$i"] = $i === 1 ? $root : $root . ($i - 1);
        }
        return FolderGraph::fromParents($parents);
    }

    public function testRestoreParentOfNullIsNull(): void
    {
        $live = FolderGraph::fromParents(['a' => null]);

        $this->assertNull(Trash::restoreParent(null, $live, $this->subtreeOfHeight(1), 'r'));
    }

    public function testRestoreParentKeepsLiveParentWithRoom(): void
    {
        $live = FolderGraph::fromParents(['a' => null, 'b' => 'a']);

        $this->assertSame('b', Trash::restoreParent('b', $live, $this->subtreeOfHeight(3), 'r'));
    }

    public function testRestoreParentKeepsTopLevelLiveParent(): void
    {
        $live = FolderGraph::fromParents(['a' => null]);

        $this->assertSame('a', Trash::restoreParent('a', $live, $this->subtreeOfHeight(1), 'r'));
    }

    public function testRestoreParentNotLiveGoesToTopLevel(): void
    {
        $live = FolderGraph::fromParents(['a' => null]);

        $this->assertNull(Trash::restoreParent('binned', $live, $this->subtreeOfHeight(1), 'r'));
    }

    public function testRestoreParentMissingFromLiveGraphGoesToTopLevel(): void
    {
        $live = FolderGraph::fromParents(['a' => null, 'b' => 'a']);

        $this->assertNull(Trash::restoreParent('zzz', $live, $this->subtreeOfHeight(1), 'r'));
    }

    public function testRestoreParentAtBoundaryFitsExactly(): void
    {
        // Live chain c1..c63: parent c63 has depth 63. Subtree height 1 gives 63 + 1 = 64.
        $live = FolderGraph::fromParents($this->chain(63));

        $this->assertSame('c63', Trash::restoreParent('c63', $live, $this->subtreeOfHeight(1), 'r'));
    }

    public function testRestoreParentOneLevelTooDeepGoesToTopLevel(): void
    {
        // Parent c63 has depth 63. Subtree height 2 gives 63 + 2 = 65 > 64.
        $live = FolderGraph::fromParents($this->chain(63));

        $this->assertNull(Trash::restoreParent('c63', $live, $this->subtreeOfHeight(2), 'r'));
    }

    public function testRestoreParentDeepChainSubtreeFitsOnlyWithShallowParent(): void
    {
        $live = FolderGraph::fromParents($this->chain(10));

        $this->assertSame('c10', Trash::restoreParent('c10', $live, $this->subtreeOfHeight(54), 'r'));
        $this->assertNull(Trash::restoreParent('c10', $live, $this->subtreeOfHeight(55), 'r'));
    }

    public function testRestoreParentCountsOnlyTheSubtreeFromTheRoot(): void
    {
        // The root's own parent points outside the graph; the subtree height starts at the root.
        $live = FolderGraph::fromParents(['a' => null]);
        $subtree = FolderGraph::fromParents(['r' => 'a', 'x' => 'r', 'y' => 'x']);

        $this->assertSame('a', Trash::restoreParent('a', $live, $subtree, 'r'));
    }

    public function testRestoreFolderOfNoteNullIsNull(): void
    {
        $live = FolderGraph::fromParents(['a' => null]);

        $this->assertNull(Trash::restoreFolderOfNote(null, $live));
    }

    public function testRestoreFolderOfNoteLiveFolderIsKept(): void
    {
        $live = FolderGraph::fromParents(['a' => null, 'b' => 'a']);

        $this->assertSame('b', Trash::restoreFolderOfNote('b', $live));
        $this->assertSame('a', Trash::restoreFolderOfNote('a', $live));
    }

    public function testRestoreFolderOfNoteNotLiveGoesToTopLevel(): void
    {
        $live = FolderGraph::fromParents(['a' => null]);

        $this->assertNull(Trash::restoreFolderOfNote('binned', $live));
    }

    public function testSubtreeIdsOfLeafIsRootOnly(): void
    {
        $subtree = FolderGraph::fromParents(['r' => 'gone']);

        $this->assertSame(['r'], Trash::subtreeIds($subtree, 'r'));
    }

    public function testSubtreeIdsRootFirstThenBreadthFirst(): void
    {
        // r -> a, b; a -> a1, a2; a1 -> a11
        $subtree = FolderGraph::fromParents([
            'r' => 'gone',
            'a' => 'r',
            'b' => 'r',
            'a1' => 'a',
            'a2' => 'a',
            'a11' => 'a1',
        ]);

        $this->assertSame(['r', 'a', 'b', 'a1', 'a2', 'a11'], Trash::subtreeIds($subtree, 'r'));
    }

    public function testSubtreeIdsOfInnerFolderStartsAtThatFolder(): void
    {
        $subtree = FolderGraph::fromParents([
            'r' => 'gone',
            'a' => 'r',
            'a1' => 'a',
            'a11' => 'a1',
        ]);

        $this->assertSame(['a', 'a1', 'a11'], Trash::subtreeIds($subtree, 'a'));
    }

    public function testIsTopLevelFindsRowWithId(): void
    {
        $rows = [['id' => 'f1'], ['id' => 'f2']];

        $this->assertTrue(Trash::isTopLevel($rows, 'f2'));
    }

    public function testIsTopLevelFalseForMissingIdOrEmptyList(): void
    {
        $this->assertFalse(Trash::isTopLevel([['id' => 'f1']], 'f9'));
        $this->assertFalse(Trash::isTopLevel([], 'f1'));
    }

    public function testIsTopLevelComparesIdsAsStringsExactly(): void
    {
        $rows = [['id' => 'AbC'], ['id' => '12']];

        $this->assertTrue(Trash::isTopLevel($rows, '12'));
        $this->assertFalse(Trash::isTopLevel($rows, 'abc'));
        $this->assertFalse(Trash::isTopLevel($rows, 'ABC'));
    }
}
