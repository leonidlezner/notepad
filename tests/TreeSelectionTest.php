<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Contract of the pure tree-selection module public/static/notes/js/tree-selection.js. The ES module is
 * run with node (skipped when node is missing). Each test passes a scenario to a small driver: the folders
 * and notes (the data read() returns, in render order), and a list of steps. A step is one of
 * {call, args} (method call), {get} (property such as size), or {mutate} (changes the data read() returns).
 * The driver answers {results (one entry per step), snapshot, changes (every onChange payload)}.
 *
 * Fixture tree (read order is render order):
 *   A (root) > B > n3          n2 in A      n1 at root      n4 in C      n5 at root      C (root)
 * Rows with nothing expanded: A, C, n1, n5.  With A and B expanded: A, B, n3, n2, C, n1, n5.
 */
final class TreeSelectionTest extends TestCase
{
    use RunsNode;

    /** @return array{folders: list<array<string, mixed>>, notes: list<array<string, mixed>>} */
    private static function tree(): array
    {
        return [
            'folders' => [
                ['id' => 'A', 'parent' => null, 'name' => 'Alpha'],
                ['id' => 'B', 'parent' => 'A', 'name' => 'Beta'],
                ['id' => 'C', 'parent' => null, 'name' => 'Gamma'],
            ],
            'notes' => [
                ['id' => 'n1', 'folder' => null, 'title' => 'Root one'],
                ['id' => 'n2', 'folder' => 'A', 'title' => 'In A'],
                ['id' => 'n3', 'folder' => 'B', 'title' => 'In B'],
                ['id' => 'n4', 'folder' => 'C', 'title' => 'In C'],
                ['id' => 'n5', 'folder' => null, 'title' => 'Root two'],
            ],
        ];
    }

    private static function call(string $name, mixed ...$args): array
    {
        return ['call' => $name, 'args' => $args];
    }

    private static function get(string $name): array
    {
        return ['get' => $name];
    }

    private static function mutate(array $change): array
    {
        return ['mutate' => $change];
    }

    /** Runs the steps on a fresh instance over the fixture tree (or the given data). */
    private function scenario(array $steps, ?array $data = null): array
    {
        return $this->node('tree-selection.mjs', ($data ?? self::tree()) + ['steps' => $steps]);
    }

    /** "folder:A" or "note:n1" for an item, null for null. */
    private static function key(?array $item): ?string
    {
        return $item === null ? null : $item['type'] . ':' . $item['id'];
    }

    /** @return list<string> */
    private static function keys(array $items): array
    {
        return array_map(self::key(...), $items);
    }

    /** @return list<array{0: string, 1: int, 2: bool}> key, depth, open */
    private static function rows(array $rows): array
    {
        return array_map(
            static fn (array $r): array => [$r['type'] . ':' . $r['id'], $r['depth'], $r['open']],
            $rows,
        );
    }

    /** @return array{0: list<string>, 1: ?string, 2: list<string>} selection, anchor, expanded (sorted) */
    private static function state(array $snapshot): array
    {
        $expanded = $snapshot['expanded'];
        sort($expanded);
        return [self::keys($snapshot['selection']), self::key($snapshot['anchor']), $expanded];
    }

    private static function sorted(array $ids): array
    {
        sort($ids);
        return $ids;
    }

    // Select

    public function testSelectOnlyReplacesSelectionAndSetsAnchor(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('selectOnly', 'folder', 'C'),
            self::get('size'),
            self::call('items'),
            self::call('anchor'),
            self::call('has', 'note', 'n1'),
            self::call('has', 'folder', 'C'),
            self::call('only'),
        ]);
        self::assertSame(true, $out['results'][0]);
        self::assertSame(true, $out['results'][1]);
        self::assertSame(1, $out['results'][2]);
        self::assertSame(['folder:C'], self::keys($out['results'][3]));
        self::assertSame('folder:C', self::key($out['results'][4]));
        self::assertFalse($out['results'][5]);
        self::assertTrue($out['results'][6]);
        self::assertSame('folder:C', self::key($out['results'][7]));
    }

    public function testSelectOnlyOfSameSoleItemReturnsFalse(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('selectOnly', 'note', 'n1'),
        ]);
        self::assertSame(true, $out['results'][0]);
        self::assertFalse($out['results'][1]);
        self::assertCount(1, $out['changes']);
    }

    public function testOnlyIsNullWhenSeveralItemsSelected(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('toggle', 'note', 'n5'),
            self::call('only'),
        ]);
        self::assertNull($out['results'][2]);
    }

    // Toggle

    public function testToggleAddsItemAndMovesAnchorToIt(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('toggle', 'note', 'n5'),
            self::call('items'),
            self::call('anchor'),
        ]);
        self::assertTrue($out['results'][1]);
        self::assertSame(['note:n1', 'note:n5'], self::keys($out['results'][2]));
        self::assertSame('note:n5', self::key($out['results'][3]));
    }

    public function testToggleOffRemovesItemAndAnchorFallsToLastRemaining(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('toggle', 'note', 'n5'),
            self::call('toggle', 'note', 'n2'),
            self::call('toggle', 'note', 'n2'),
            self::call('items'),
            self::call('anchor'),
        ]);
        self::assertTrue($out['results'][3]);
        self::assertSame(['note:n1', 'note:n5'], self::keys($out['results'][4]));
        self::assertSame('note:n5', self::key($out['results'][5]));
    }

    public function testToggleOffMiddleItemKeepsAnchorWhenStillSelected(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('toggle', 'note', 'n5'),
            self::call('toggle', 'note', 'n2'),
            self::call('toggle', 'note', 'n1'),
            self::call('anchor'),
        ]);
        self::assertSame('note:n2', self::key($out['results'][4]));
    }

    public function testToggleOffLastItemClearsAnchor(): void
    {
        $out = $this->scenario([
            self::call('toggle', 'note', 'n1'),
            self::call('toggle', 'note', 'n1'),
            self::get('size'),
            self::call('anchor'),
        ]);
        self::assertSame(0, $out['results'][2]);
        self::assertNull($out['results'][3]);
    }

    // Shift range

    public function testRangeDownSelectsRowsBetweenAnchorAndTarget(): void
    {
        $out = $this->scenario([
            self::call('toggleExpanded', 'A'),
            self::call('toggleExpanded', 'B'),
            self::call('selectOnly', 'folder', 'A'),
            self::call('range', 'note', 'n1', false),
            self::call('items'),
            self::call('anchor'),
        ]);
        self::assertTrue($out['results'][3]);
        self::assertSame(
            ['folder:A', 'folder:B', 'note:n3', 'note:n2', 'folder:C', 'note:n1'],
            self::keys($out['results'][4]),
        );
        self::assertSame('folder:A', self::key($out['results'][5]), 'the anchor is kept during a range');
    }

    public function testRangeUpSelectsRowsBetweenTargetAndAnchor(): void
    {
        $out = $this->scenario([
            self::call('toggleExpanded', 'A'),
            self::call('toggleExpanded', 'B'),
            self::call('selectOnly', 'note', 'n5'),
            self::call('range', 'note', 'n2', false),
            self::call('items'),
            self::call('anchor'),
        ]);
        self::assertTrue($out['results'][3]);
        self::assertSame(['note:n2', 'folder:C', 'note:n1', 'note:n5'], self::keys($out['results'][4]));
        self::assertSame('note:n5', self::key($out['results'][5]));
    }

    public function testRangeAdditiveKeepsExistingSelection(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'folder', 'C'),
            self::call('toggle', 'note', 'n5'),
            self::call('range', 'note', 'n1', true),
            self::call('items'),
            self::call('anchor'),
        ]);
        self::assertTrue($out['results'][2]);
        self::assertSame(['folder:C', 'note:n5', 'note:n1'], self::keys($out['results'][3]));
        self::assertSame('note:n5', self::key($out['results'][4]));
    }

    public function testRangeNonAdditiveDropsExistingSelection(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'folder', 'C'),
            self::call('toggle', 'note', 'n5'),
            self::call('range', 'note', 'n1', false),
            self::call('items'),
        ]);
        self::assertSame(['note:n1', 'note:n5'], self::keys($out['results'][3]));
    }

    public function testRangeToHiddenTargetReturnsFalseAndChangesNothing(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('range', 'note', 'n3', false),
            self::call('items'),
        ]);
        self::assertFalse($out['results'][1], 'n3 is inside the collapsed folders A and B');
        self::assertSame(['note:n1'], self::keys($out['results'][2]));
        self::assertCount(1, $out['changes']);
    }

    public function testRangeFromMissingAnchorStartsAtTarget(): void
    {
        $out = $this->scenario([
            self::call('range', 'note', 'n5', false),
            self::call('items'),
            self::call('anchor'),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertSame(['note:n5'], self::keys($out['results'][1]));
        self::assertSame('note:n5', self::key($out['results'][2]));
    }

    public function testRangeFromHiddenAnchorStartsAtTarget(): void
    {
        $out = $this->scenario([
            self::call('toggleExpanded', 'A'),
            self::call('toggleExpanded', 'B'),
            self::call('selectOnly', 'note', 'n3'),
            self::call('toggleExpanded', 'B'),
            self::call('range', 'note', 'n1', false),
            self::call('items'),
            self::call('anchor'),
        ]);
        self::assertTrue($out['results'][4]);
        self::assertSame(['note:n1'], self::keys($out['results'][5]));
        self::assertSame('note:n1', self::key($out['results'][6]));
    }

    // Ensure

    public function testEnsureSelectsItemOutsideSelection(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('ensure', 'note', 'n5', ['quiet' => false]),
            self::call('items'),
            self::call('anchor'),
        ]);
        self::assertTrue($out['results'][1]);
        self::assertSame(['note:n5'], self::keys($out['results'][2]));
        self::assertSame('note:n5', self::key($out['results'][3]));
        self::assertCount(2, $out['changes']);
    }

    public function testEnsureInsideSelectionKeepsSelectionAndReturnsFalse(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('toggle', 'note', 'n5'),
            self::call('ensure', 'note', 'n1', ['quiet' => false]),
            self::call('items'),
            self::call('anchor'),
        ]);
        self::assertFalse($out['results'][2]);
        self::assertSame(['note:n1', 'note:n5'], self::keys($out['results'][3]));
        self::assertSame('note:n5', self::key($out['results'][4]), 'the anchor does not move');
        self::assertCount(2, $out['changes']);
    }

    public function testEnsureQuietIsPassedThroughToOnChange(): void
    {
        $out = $this->scenario([
            self::call('ensure', 'note', 'n5', ['quiet' => true]),
            self::call('ensure', 'note', 'n1', ['quiet' => false]),
        ]);
        self::assertCount(2, $out['changes']);
        self::assertTrue($out['changes'][0]['quiet']);
        self::assertFalse($out['changes'][1]['quiet']);
    }

    // Click

    public function testClickPlainSelectsOnlyTheItem(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('click', 'note', 'n5', ['shift' => false, 'additive' => false]),
            self::call('items'),
            self::call('anchor'),
        ]);
        self::assertTrue($out['results'][1]);
        self::assertSame(['note:n5'], self::keys($out['results'][2]));
        self::assertSame('note:n5', self::key($out['results'][3]));
    }

    public function testClickPlainOnSoleSelectionReturnsFalse(): void
    {
        $out = $this->scenario([
            self::call('click', 'note', 'n5', ['shift' => false, 'additive' => false]),
            self::call('click', 'note', 'n5', ['shift' => false, 'additive' => false]),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertFalse($out['results'][1]);
        self::assertCount(1, $out['changes']);
    }

    public function testClickShiftSelectsRangeFromAnchor(): void
    {
        $out = $this->scenario([
            self::call('toggleExpanded', 'A'),
            self::call('selectOnly', 'folder', 'A'),
            self::call('click', 'note', 'n2', ['shift' => true, 'additive' => false]),
            self::call('items'),
            self::call('anchor'),
        ]);
        self::assertTrue($out['results'][2]);
        self::assertSame(['folder:A', 'folder:B', 'note:n2'], self::keys($out['results'][3]));
        self::assertSame('folder:A', self::key($out['results'][4]));
    }

    public function testClickAdditiveTogglesItem(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('click', 'note', 'n5', ['shift' => false, 'additive' => true]),
            self::call('items'),
            self::call('anchor'),
            self::call('click', 'note', 'n1', ['shift' => false, 'additive' => true]),
            self::call('items'),
            self::call('anchor'),
        ]);
        self::assertSame(['note:n1', 'note:n5'], self::keys($out['results'][2]));
        self::assertSame('note:n5', self::key($out['results'][3]));
        self::assertSame(['note:n5'], self::keys($out['results'][5]));
        self::assertSame('note:n5', self::key($out['results'][6]));
    }

    public function testClickAdditiveShiftAddsRangeToSelection(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n5'),
            self::call('click', 'note', 'n1', ['shift' => true, 'additive' => true]),
            self::call('items'),
            self::call('anchor'),
        ]);
        self::assertTrue($out['results'][1]);
        self::assertSame(['note:n5', 'note:n1'], self::keys($out['results'][2]));
        self::assertSame('note:n5', self::key($out['results'][3]));
    }

    public function testClickShiftToHiddenTargetReturnsFalse(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('click', 'note', 'n3', ['shift' => true, 'additive' => false]),
            self::call('items'),
        ]);
        self::assertFalse($out['results'][1]);
        self::assertSame(['note:n1'], self::keys($out['results'][2]));
    }

    // Clear

    public function testClearEmptiesSelectionAndAnchor(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('toggle', 'note', 'n5'),
            self::call('clear'),
            self::get('size'),
            self::call('anchor'),
            self::call('items'),
            self::call('clear'),
        ]);
        self::assertTrue($out['results'][2]);
        self::assertSame(0, $out['results'][3]);
        self::assertNull($out['results'][4]);
        self::assertSame([], $out['results'][5]);
        self::assertFalse($out['results'][6], 'clearing an empty selection changes nothing');
    }

    // Top level and target folder

    public function testTopLevelExcludesItemsInsideSelectedFolder(): void
    {
        $out = $this->scenario([
            self::call('toggleExpanded', 'A'),
            self::call('toggleExpanded', 'B'),
            self::call('selectOnly', 'folder', 'A'),
            self::call('toggle', 'folder', 'B'),
            self::call('toggle', 'note', 'n2'),
            self::call('toggle', 'note', 'n3'),
            self::call('toggle', 'note', 'n1'),
            self::call('topLevel'),
        ]);
        self::assertSame(['folder:A', 'note:n1'], self::keys($out['results'][7]));
    }

    public function testTargetFolderIsNullWhenNothingSelected(): void
    {
        $out = $this->scenario([self::call('targetFolder')]);
        self::assertNull($out['results'][0]);
    }

    public function testTargetFolderOfSelectedFolderIsThatFolder(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'folder', 'B'),
            self::call('targetFolder'),
        ]);
        self::assertSame('B', $out['results'][1]);
    }

    public function testTargetFolderOfNoteInFolderIsItsFolder(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n2'),
            self::call('targetFolder'),
        ]);
        self::assertSame('A', $out['results'][1]);
    }

    public function testTargetFolderOfRootNoteIsNull(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('targetFolder'),
        ]);
        self::assertNull($out['results'][1]);
    }

    // Reconcile

    public function testReconcileDropsVanishedAnchorAndFallsBackToLastSelected(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('toggle', 'note', 'n5'),
            self::call('toggle', 'note', 'n2'),
            self::mutate(['removeNotes' => ['n2']]),
            self::call('items'),
            self::call('anchor'),
        ]);
        self::assertSame(['note:n1', 'note:n5'], self::keys($out['results'][4]));
        self::assertSame('note:n5', self::key($out['results'][5]));
        self::assertSame(['note:n1', 'note:n5'], self::state($out['snapshot'])[0]);
        self::assertSame('note:n5', self::state($out['snapshot'])[1]);
    }

    public function testReconcileDropsVanishedAnchorWithSingleRemainingItem(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('toggle', 'note', 'n5'),
            self::mutate(['removeNotes' => ['n5']]),
            self::call('items'),
            self::call('anchor'),
            self::get('size'),
        ]);
        self::assertSame(['note:n1'], self::keys($out['results'][3]));
        self::assertSame('note:n1', self::key($out['results'][4]));
        self::assertSame(1, $out['results'][5]);
    }

    public function testReconcileKeepsAnchorWhenOnlyOtherItemVanishes(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('toggle', 'note', 'n5'),
            self::call('toggle', 'note', 'n2'),
            self::mutate(['removeNotes' => ['n1']]),
            self::call('items'),
            self::call('anchor'),
        ]);
        self::assertSame(['note:n5', 'note:n2'], self::keys($out['results'][4]));
        self::assertSame('note:n2', self::key($out['results'][5]));
    }

    public function testReconcileDropsVanishedFolder(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'folder', 'C'),
            self::mutate(['removeFolders' => ['C']]),
            self::call('items'),
            self::call('anchor'),
            self::call('only'),
        ]);
        self::assertSame([], $out['results'][2]);
        self::assertNull($out['results'][3]);
        self::assertNull($out['results'][4]);
    }

    public function testReconcileDoesNotNotifyOnQueries(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('toggle', 'note', 'n5'),
            self::mutate(['removeNotes' => ['n5']]),
            self::call('items'),
            self::call('visibleRows'),
            self::call('snapshot'),
        ]);
        self::assertCount(2, $out['changes']);
    }

    public function testIntentAfterDataLossNotifiesOnceForItsOwnChange(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('toggle', 'note', 'n5'),
            self::mutate(['removeNotes' => ['n5']]),
            self::call('toggle', 'note', 'n2'),
        ]);
        self::assertTrue($out['results'][3]);
        self::assertCount(3, $out['changes']);
        self::assertSame(['note:n1', 'note:n2'], self::keys($out['changes'][2]['selection']));
    }

    // Reveal and expand

    public function testRevealExpandsFolderAndItsAncestors(): void
    {
        $out = $this->scenario([
            self::call('reveal', 'B'),
            self::call('isExpanded', 'A'),
            self::call('isExpanded', 'B'),
            self::call('reveal', 'B'),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertTrue($out['results'][1]);
        self::assertTrue($out['results'][2]);
        self::assertFalse($out['results'][3], 'already expanded');
        self::assertSame(['A', 'B'], self::sorted($out['snapshot']['expanded']));
    }

    public function testRevealUnknownIdIsNoOp(): void
    {
        $out = $this->scenario([self::call('reveal', 'nope')]);
        self::assertFalse($out['results'][0]);
        self::assertCount(0, $out['changes']);
    }

    public function testToggleExpandedFlipsFolder(): void
    {
        $out = $this->scenario([
            self::call('toggleExpanded', 'A'),
            self::call('isExpanded', 'A'),
            self::call('toggleExpanded', 'A'),
            self::call('isExpanded', 'A'),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertTrue($out['results'][1]);
        self::assertTrue($out['results'][2]);
        self::assertFalse($out['results'][3]);
        self::assertCount(2, $out['changes']);
    }

    public function testIsExpandedOfUnknownFolderIsFalse(): void
    {
        $out = $this->scenario([self::call('isExpanded', 'nope')]);
        self::assertFalse($out['results'][0]);
    }

    // Visible rows

    public function testVisibleRowsCollapsedFoldersHideChildren(): void
    {
        $out = $this->scenario([self::call('visibleRows')]);
        self::assertSame([
            ['folder:A', 0, false],
            ['folder:C', 0, false],
            ['note:n1', 0, false],
            ['note:n5', 0, false],
        ], self::rows($out['results'][0]));
    }

    public function testVisibleRowsExpandedShowsDepthAndFoldersBeforeNotes(): void
    {
        $out = $this->scenario([
            self::call('toggleExpanded', 'A'),
            self::call('toggleExpanded', 'B'),
            self::call('visibleRows'),
        ]);
        self::assertSame([
            ['folder:A', 0, true],
            ['folder:B', 1, true],
            ['note:n3', 2, false],
            ['note:n2', 1, false],
            ['folder:C', 0, false],
            ['note:n1', 0, false],
            ['note:n5', 0, false],
        ], self::rows($out['results'][2]));
    }

    public function testVisibleRowsFollowReadOrder(): void
    {
        $out = $this->scenario([
            self::mutate(['notes' => array_reverse(self::tree()['notes'])]),
            self::call('visibleRows'),
        ]);
        self::assertSame([
            ['folder:A', 0, false],
            ['folder:C', 0, false],
            ['note:n5', 0, false],
            ['note:n1', 0, false],
        ], self::rows($out['results'][1]));
    }

    public function testVisibleRowsCollapsedParentHidesNestedFolder(): void
    {
        $out = $this->scenario([
            self::call('toggleExpanded', 'A'),
            self::call('toggleExpanded', 'B'),
            self::call('toggleExpanded', 'A'),
            self::call('visibleRows'),
        ]);
        self::assertSame([
            ['folder:A', 0, false],
            ['folder:C', 0, false],
            ['note:n1', 0, false],
            ['note:n5', 0, false],
        ], self::rows($out['results'][3]));
    }

    // Snapshot and restore

    public function testSnapshotReportsSelectionAnchorAndExpanded(): void
    {
        $out = $this->scenario([
            self::call('toggleExpanded', 'A'),
            self::call('selectOnly', 'note', 'n2'),
            self::call('toggle', 'note', 'n1'),
        ]);
        self::assertSame(['note:n2', 'note:n1'], self::keys($out['snapshot']['selection']));
        self::assertSame('note:n1', self::key($out['snapshot']['anchor']));
        self::assertSame(['A'], $out['snapshot']['expanded']);
    }

    public function testRestoreDropsUnknownIds(): void
    {
        $out = $this->scenario([
            self::call('restore', [
                'selection' => [
                    ['type' => 'note', 'id' => 'n1'],
                    ['type' => 'note', 'id' => 'ghost'],
                    ['type' => 'folder', 'id' => 'ghostFolder'],
                ],
                'anchor' => ['type' => 'note', 'id' => 'ghost'],
                'expanded' => ['A', 'ghost'],
            ]),
            self::call('items'),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertSame(['note:n1'], self::keys($out['results'][1]));
        self::assertSame([['note:n1'], 'note:n1', ['A']], self::state($out['snapshot']));
    }

    public function testRestoreKeepsAnchorWhenStillSelected(): void
    {
        $out = $this->scenario([
            self::call('restore', [
                'selection' => [['type' => 'folder', 'id' => 'C'], ['type' => 'note', 'id' => 'n1']],
                'anchor' => ['type' => 'note', 'id' => 'n1'],
                'expanded' => [],
            ]),
            self::call('anchor'),
        ]);
        self::assertSame('note:n1', self::key($out['results'][1]));
    }

    public function testRestoreWithAnchorNotSelectedFallsBackToLastSelected(): void
    {
        $out = $this->scenario([
            self::call('restore', [
                'selection' => [['type' => 'folder', 'id' => 'C'], ['type' => 'note', 'id' => 'n1']],
                'anchor' => ['type' => 'note', 'id' => 'n5'],
                'expanded' => [],
            ]),
            self::call('anchor'),
        ]);
        self::assertSame('note:n1', self::key($out['results'][1]));
    }

    public function testRestoreExpandsAncestorsOfSelectedNote(): void
    {
        $out = $this->scenario([
            self::call('restore', [
                'selection' => [['type' => 'note', 'id' => 'n3']],
                'anchor' => ['type' => 'note', 'id' => 'n3'],
                'expanded' => [],
            ]),
            self::call('isExpanded', 'A'),
            self::call('isExpanded', 'B'),
            self::call('visibleRows'),
        ]);
        self::assertTrue($out['results'][1]);
        self::assertTrue($out['results'][2]);
        self::assertContains(['note:n3', 2, false], self::rows($out['results'][3]));
        self::assertSame(['A', 'B'], self::sorted($out['snapshot']['expanded']));
    }

    public function testRestoreExpandsAncestorsOfSelectedFolder(): void
    {
        $out = $this->scenario([
            self::call('restore', [
                'selection' => [['type' => 'folder', 'id' => 'B']],
                'anchor' => ['type' => 'folder', 'id' => 'B'],
                'expanded' => [],
            ]),
            self::call('isExpanded', 'A'),
        ]);
        self::assertTrue($out['results'][1]);
    }

    public function testRestoreOfEmptySnapshotChangesNothing(): void
    {
        $out = $this->scenario([
            self::call('restore', ['selection' => [], 'anchor' => null, 'expanded' => []]),
        ]);
        self::assertFalse($out['results'][0]);
        self::assertCount(0, $out['changes']);
    }

    public function testRestoreNotifiesOnceWhenChanged(): void
    {
        $out = $this->scenario([
            self::call('restore', [
                'selection' => [['type' => 'note', 'id' => 'n1']],
                'anchor' => ['type' => 'note', 'id' => 'n1'],
                'expanded' => ['A'],
            ]),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertCount(1, $out['changes']);
    }

    public function testSnapshotRoundTripRestoresSameState(): void
    {
        $first = $this->scenario([
            self::call('toggleExpanded', 'A'),
            self::call('toggleExpanded', 'B'),
            self::call('selectOnly', 'note', 'n3'),
            self::call('toggle', 'note', 'n1'),
        ]);
        $second = $this->scenario([
            self::call('restore', $first['snapshot']),
        ]);
        self::assertSame(self::state($first['snapshot']), self::state($second['snapshot']));
    }

    // onChange

    public function testOnChangeCalledOncePerRealChangeAndNotForQueries(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('toggle', 'note', 'n5'),
            self::call('toggleExpanded', 'A'),
            self::call('items'),
            self::call('anchor'),
            self::call('visibleRows'),
            self::call('topLevel'),
            self::call('targetFolder'),
            self::call('snapshot'),
            self::get('size'),
        ]);
        self::assertCount(3, $out['changes']);
    }

    public function testOnChangeNotCalledWhenNothingChanged(): void
    {
        $out = $this->scenario([
            self::call('selectOnly', 'note', 'n1'),
            self::call('selectOnly', 'note', 'n1'),
            self::call('ensure', 'note', 'n1', ['quiet' => false]),
            self::call('clear'),
            self::call('clear'),
            self::call('reveal', 'nope'),
            self::call('range', 'note', 'n3', false),
        ]);
        self::assertCount(2, $out['changes']);
    }

    public function testOnChangeCarriesSelectionAndExpanded(): void
    {
        $out = $this->scenario([
            self::call('toggleExpanded', 'A'),
            self::call('selectOnly', 'note', 'n1'),
        ]);
        self::assertSame(['A'], $out['changes'][0]['expanded']);
        self::assertSame([], $out['changes'][0]['selection']);
        self::assertSame(['note:n1'], self::keys($out['changes'][1]['selection']));
        self::assertSame(['A'], $out['changes'][1]['expanded']);
    }

    public function testOnChangeQuietDefaultsToFalse(): void
    {
        $out = $this->scenario([self::call('selectOnly', 'note', 'n1')]);
        self::assertCount(1, $out['changes']);
        self::assertFalse($out['changes'][0]['quiet'] ?? false);
    }

    public function testQuietEnsureIsReportedAsQuiet(): void
    {
        $out = $this->scenario([
            self::call('ensure', 'note', 'n1', ['quiet' => true]),
            self::call('ensure', 'note', 'n1', ['quiet' => true]),
        ]);
        self::assertFalse($out['results'][1]);
        self::assertCount(1, $out['changes']);
        self::assertTrue($out['changes'][0]['quiet']);
    }
}
