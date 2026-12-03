<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\FolderGraph;
use Notebook\ValidationFailed;
use PHPUnit\Framework\TestCase;

/** Pure in-memory folder tree rules: depth, ancestry, cycles, nesting limit. No database. */
final class FolderGraphTest extends TestCase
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

    public function testMaxDepthIs64(): void
    {
        $this->assertSame(64, FolderGraph::MAX_DEPTH);
    }

    public function testHasAndParentOf(): void
    {
        $graph = FolderGraph::fromParents(['a' => null, 'b' => 'a']);

        $this->assertTrue($graph->has('a'));
        $this->assertTrue($graph->has('b'));
        $this->assertFalse($graph->has('x'));
        $this->assertNull($graph->parentOf('a'));
        $this->assertSame('a', $graph->parentOf('b'));
    }

    public function testDepthOfNullIsZeroAndOfUnknownIsZero(): void
    {
        $graph = FolderGraph::fromParents(['a' => null]);

        $this->assertSame(0, $graph->depth(null));
        $this->assertSame(0, $graph->depth('missing'));
    }

    public function testTopLevelFolderHasDepthOne(): void
    {
        $graph = FolderGraph::fromParents(['a' => null, 'b' => 'a']);

        $this->assertSame(1, $graph->depth('a'));
        $this->assertSame(2, $graph->depth('b'));
    }

    public function testDepth64ChainDeepestFolderIs64(): void
    {
        $graph = FolderGraph::fromParents($this->chain(64));

        $this->assertSame(64, $graph->depth('c64'));
    }

    public function testDepthOfCycleTerminates(): void
    {
        $graph = FolderGraph::fromParents(['a' => 'b', 'b' => 'a']);

        $this->assertLessThanOrEqual(2, $graph->depth('a'));
        $this->assertGreaterThanOrEqual(1, $graph->depth('a'));
    }

    public function testAncestorsAreNearestFirstAndExcludeSelf(): void
    {
        $graph = FolderGraph::fromParents(['a' => null, 'b' => 'a', 'c' => 'b']);

        $this->assertSame(['b', 'a'], $graph->ancestors('c'));
        $this->assertSame([], $graph->ancestors('a'));
    }

    public function testAncestorsOfCycleTerminatesAndExcludeSelf(): void
    {
        $graph = FolderGraph::fromParents(['a' => 'b', 'b' => 'a']);

        $this->assertSame(['b'], $graph->ancestors('a'));
    }

    public function testDescendantsAreBreadthFirstAndExcludeSelf(): void
    {
        $graph = FolderGraph::fromParents([
            'r' => null,
            'a' => 'r',
            'b' => 'r',
            'a1' => 'a',
            'a2' => 'a',
            'a11' => 'a1',
        ]);

        $this->assertSame(['a', 'b', 'a1', 'a2', 'a11'], $graph->descendants('r'));
        $this->assertSame([], $graph->descendants('b'));
    }

    public function testDescendantsOfCycleTerminate(): void
    {
        $graph = FolderGraph::fromParents(['a' => 'b', 'b' => 'a']);

        $this->assertSame(['b'], $graph->descendants('a'));
    }

    public function testSubtreeHeightOfLeafIsOne(): void
    {
        $graph = FolderGraph::fromParents(['a' => null, 'b' => 'a']);

        $this->assertSame(1, $graph->subtreeHeight('b'));
    }

    public function testSubtreeHeightCountsItselfAndFollowsBranches(): void
    {
        $graph = FolderGraph::fromParents([
            'r' => null,
            'a' => 'r',
            'b' => 'r',
            'a1' => 'a',
            'a11' => 'a1',
        ]);

        $this->assertSame(4, $graph->subtreeHeight('r'));
        $this->assertSame(3, $graph->subtreeHeight('a'));
        $this->assertSame(1, $graph->subtreeHeight('b'));
    }

    public function testSubtreeHeightOf64ChainTopIs64(): void
    {
        $graph = FolderGraph::fromParents($this->chain(64));

        $this->assertSame(64, $graph->subtreeHeight('c1'));
    }

    public function testSubtreeHeightOfCycleTerminates(): void
    {
        $graph = FolderGraph::fromParents(['a' => 'b', 'b' => 'a']);

        $this->assertSame(2, $graph->subtreeHeight('a'));
    }

    public function testIsInsideAnyTrueForFolderItselfOrAncestor(): void
    {
        $graph = FolderGraph::fromParents(['a' => null, 'b' => 'a', 'c' => 'b', 'x' => null]);

        $this->assertTrue($graph->isInsideAny('a', ['a']));
        $this->assertTrue($graph->isInsideAny('c', ['a']));
        $this->assertTrue($graph->isInsideAny('c', ['b']));
        $this->assertFalse($graph->isInsideAny('a', ['b']));
        $this->assertFalse($graph->isInsideAny('x', ['a']));
    }

    public function testIsInsideAnyFalseForNullAndEmptySelection(): void
    {
        $graph = FolderGraph::fromParents(['a' => null]);

        $this->assertFalse($graph->isInsideAny(null, ['a']));
        $this->assertFalse($graph->isInsideAny('a', []));
    }

    public function testIsInsideAnyOnCycleTerminates(): void
    {
        $graph = FolderGraph::fromParents(['a' => 'b', 'b' => 'a', 'x' => null]);

        $this->assertFalse($graph->isInsideAny('a', ['x']));
        $this->assertTrue($graph->isInsideAny('a', ['b']));
    }

    public function testTopLevelDropsNestedAndKeepsOrder(): void
    {
        $graph = FolderGraph::fromParents(['a' => null, 'b' => 'a', 'c' => null, 'd' => 'b']);

        $this->assertSame(['c', 'a'], $graph->topLevel(['c', 'b', 'a', 'd']));
        $this->assertSame(['a'], $graph->topLevel(['a', 'b']));
        $this->assertSame([], $graph->topLevel([]));
    }

    public function testTopLevelKeepsSiblingsUnderSameParent(): void
    {
        $graph = FolderGraph::fromParents(['a' => null, 'b' => 'a', 'c' => 'a']);

        $this->assertSame(['b', 'c'], $graph->topLevel(['b', 'c']));
    }

    public function testCheckMoveToTopLevelOfSmallFolderIsAllowed(): void
    {
        $graph = FolderGraph::fromParents(['a' => null, 'b' => 'a', 'x' => null]);

        $graph->checkMove(['x'], ['x'], null);
        $this->addToAssertionCount(1);
    }

    public function testCheckMoveIntoItselfIsRefused(): void
    {
        $graph = FolderGraph::fromParents(['a' => null]);

        $this->expectException(ValidationFailed::class);
        $graph->checkMove(['a'], ['a'], 'a');
    }

    public function testCheckMoveIntoOwnSubfolderIsRefused(): void
    {
        $graph = FolderGraph::fromParents(['a' => null, 'b' => 'a', 'c' => 'b']);

        $this->expectException(ValidationFailed::class);
        $graph->checkMove(['a'], ['a'], 'c');
    }

    public function testCheckMoveIntoSubfolderOfSelectedCycleIsRefused(): void
    {
        $graph = FolderGraph::fromParents(['a' => 'b', 'b' => 'a', 'x' => null]);

        $this->expectException(ValidationFailed::class);
        $graph->checkMove(['a'], ['a'], 'b');
    }

    public function testCheckMoveOnCyclicDataTerminates(): void
    {
        $graph = FolderGraph::fromParents(['a' => 'b', 'b' => 'a', 'x' => null]);

        $graph->checkMove(['x'], ['x'], 'a');
        $this->addToAssertionCount(1);
    }

    public function testCheckMoveTargetDepth63WithLeafIsAllowed(): void
    {
        $graph = FolderGraph::fromParents($this->chain(63) + ['x' => null]);

        $graph->checkMove(['x'], ['x'], 'c63');
        $this->addToAssertionCount(1);
    }

    public function testCheckMoveResultingInDepth64IsAllowed(): void
    {
        $graph = FolderGraph::fromParents($this->chain(63) + ['x' => null]);

        $graph->checkMove(['x'], ['x'], 'c63'); // 63 + 1 = 64
        $this->addToAssertionCount(1);
    }

    public function testCheckMoveResultingInDepth65IsRefused(): void
    {
        $graph = FolderGraph::fromParents($this->chain(64) + ['x' => null]);

        $this->expectException(ValidationFailed::class);
        $graph->checkMove(['x'], ['x'], 'c64');
    }

    public function testCheckMoveChainOf64ToRootIsAllowed(): void
    {
        $graph = FolderGraph::fromParents($this->chain(64));

        $graph->checkMove(['c33'], ['c33'], null);
        $this->addToAssertionCount(1);
    }

    public function testCheckMoveChainOf65ToRootIsRefused(): void
    {
        $graph = FolderGraph::fromParents($this->chain(65));

        $this->expectException(ValidationFailed::class);
        $graph->checkMove(['c1'], ['c1'], null);
    }

    public function testCheckMoveBranchingSubtreeUsesTallestBranch(): void
    {
        // r has a branch of height 3 (r, a, a1) and a branch of height 1 (b).
        $graph = FolderGraph::fromParents(array_merge($this->chain(61, 't'), [
            'r' => null,
            'a' => 'r',
            'a1' => 'a',
            'b' => 'r',
        ]));
        // Target t61 has depth 61. 61 + 3 = 64 is allowed.
        $graph->checkMove(['r'], ['r'], 't61');
        $this->addToAssertionCount(1);

        // Target t62 would give 62 + 3 = 65 which is refused.
        $graph62 = FolderGraph::fromParents(array_merge($this->chain(62, 't'), [
            'r' => null,
            'a' => 'r',
            'a1' => 'a',
            'b' => 'r',
        ]));
        $this->expectException(ValidationFailed::class);
        $graph62->checkMove(['r'], ['r'], 't62');
    }

    public function testCheckMoveChecksEveryTopFolderHeight(): void
    {
        // Short folder x fits under t62 (62 + 1), tall folder y (height 3) does not (62 + 3).
        $graph = FolderGraph::fromParents(array_merge($this->chain(62, 't'), [
            'x' => null,
            'y' => null,
            'y1' => 'y',
            'y2' => 'y1',
        ]));

        $this->expectException(ValidationFailed::class);
        $graph->checkMove(['x', 'y'], ['x', 'y'], 't62');
    }
}
