<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Contract of the pure tree model public/static/notes/js/tree-model.js (createTreeModel) and of the pure helpers
 * public/static/notes/js/tree-graph.js (ancestorsOf, descendantFolderIds). Both ES modules are run with node
 * (skipped when node is missing). The model driver creates one instance, loads the scenario data silently, then
 * runs the steps {call, args} and answers {results (one entry per step), snapshot: {folders, notes}, changes
 * (one {folders, notes} entry per onChange call, taken at the time of the call)}.
 *
 * Fixture tree: folders A (Alpha, root) > B (Beta), C (Gamma, root); notes n1 at root, n2 in A, n3 in B, n4 in C,
 * n5 at root. Folder order is the sorted order by name (the array is always sorted by name).
 */
final class TreeModelTest extends TestCase
{
    private const MODEL_MODULE = __DIR__ . '/../public/static/notes/js/tree-model.js';
    private const GRAPH_MODULE = __DIR__ . '/../public/static/notes/js/tree-graph.js';

    private const MODEL_DRIVER = <<<'JS'
    import * as mod from '__MODULE__';
    let input = '';
    process.stdin.setEncoding('utf8');
    process.stdin.on('data', (d) => { input += d; });
    process.stdin.on('end', () => {
      const scenario = JSON.parse(input);
      const plain = (value) => (value === undefined ? null : JSON.parse(JSON.stringify(value)));
      const changes = [];
      let model = null;
      const state = () => ({ folders: plain(model.folders()), notes: plain(model.notes()) });
      model = mod.createTreeModel({ onChange: () => changes.push(state()) });
      model.load({ folders: scenario.folders, notes: scenario.notes });
      changes.length = 0;
      const results = scenario.steps.map((step) => plain(model[step.call](...(step.args || []))));
      process.stdout.write(JSON.stringify({ results, snapshot: state(), changes }));
    });
    JS;

    private const GRAPH_DRIVER = <<<'JS'
    import * as mod from '__MODULE__';
    let input = '';
    process.stdin.setEncoding('utf8');
    process.stdin.on('data', (d) => { input += d; });
    process.stdin.on('end', () => {
      const scenario = JSON.parse(input);
      const plain = (value) => (value === undefined ? null : JSON.parse(JSON.stringify(value)));
      const results = scenario.steps.map((step) => plain(mod[step.call](scenario.folders, ...(step.args || []))));
      process.stdout.write(JSON.stringify({ results }));
    });
    JS;

    private static ?bool $nodeAvailable = null;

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
                ['id' => 'n1', 'folder' => null, 'title' => 'Root one', 'type' => 'markdown'],
                ['id' => 'n2', 'folder' => 'A', 'title' => 'In A', 'type' => 'markdown'],
                ['id' => 'n3', 'folder' => 'B', 'title' => 'In B', 'type' => 'markdown'],
                ['id' => 'n4', 'folder' => 'C', 'title' => 'In C', 'type' => 'markdown'],
                ['id' => 'n5', 'folder' => null, 'title' => 'Root two', 'type' => 'markdown'],
            ],
        ];
    }

    /** A parent cycle X <-> Y, a self-parent Z, and a note in X. */
    private static function cyclic(): array
    {
        return [
            'folders' => [
                ['id' => 'X', 'parent' => 'Y', 'name' => 'Xa'],
                ['id' => 'Y', 'parent' => 'X', 'name' => 'Ya'],
                ['id' => 'Z', 'parent' => 'Z', 'name' => 'Zed'],
            ],
            'notes' => [
                ['id' => 'm1', 'folder' => 'X', 'title' => 'In X', 'type' => 'markdown'],
            ],
        ];
    }

    private static function call(string $name, mixed ...$args): array
    {
        return ['call' => $name, 'args' => $args];
    }

    /** @param array<string, mixed>|null $data */
    private function model(array $steps, ?array $data = null): array
    {
        return $this->runModule(
            self::MODEL_DRIVER,
            self::MODEL_MODULE,
            ($data ?? self::tree()) + ['steps' => $steps],
        );
    }

    /** @param list<array<string, mixed>> $folders */
    private function graph(array $steps, array $folders): array
    {
        return $this->runModule(self::GRAPH_DRIVER, self::GRAPH_MODULE, ['folders' => $folders, 'steps' => $steps]);
    }

    private function runModule(string $driver, string $module, array $scenario): array
    {
        if (!self::nodeAvailable()) {
            self::markTestSkipped('node is not installed');
        }
        $code = str_replace('__MODULE__', 'file://' . $module, $driver);
        $process = proc_open(
            ['node', '--input-type=module', '-e', $code],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode($scenario, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + 20;
        do {
            $status = proc_get_status($process);
            $stdout .= stream_get_contents($pipes[1]);
            $stderr .= stream_get_contents($pipes[2]);
            if ($status['running'] && microtime(true) > $deadline) {
                proc_terminate($process, 9);
                proc_close($process);
                self::fail('node did not finish within 20 seconds (infinite loop in the module?)');
            }
            if ($status['running']) {
                usleep(2000);
            }
        } while ($status['running']);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        self::assertSame(0, $status['exitcode'], "node failed: $stderr");
        return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function nodeAvailable(): bool
    {
        if (self::$nodeAvailable === null) {
            exec('command -v node 2>/dev/null', $out, $code);
            self::$nodeAvailable = $code === 0;
        }
        return self::$nodeAvailable;
    }

    /** @return list<string> */
    private static function ids(array $items): array
    {
        return array_column($items, 'id');
    }

    /** @return list<string> */
    private static function sorted(array $ids): array
    {
        sort($ids);
        return $ids;
    }

    /** @return array{0: list<string>, 1: list<string>} sorted note ids and folder ids of a deleteScope result */
    private static function scope(array $result): array
    {
        return [self::sorted($result['noteIds']), self::sorted($result['folderIds'])];
    }

    /** @return list<string> folder names of a folders list */
    private static function names(array $folders): array
    {
        return array_column($folders, 'name');
    }

    private static function item(string $type, string $id): array
    {
        return ['type' => $type, 'id' => $id];
    }

    // load

    public function testLoadReplacesBothArraysAndNotifiesOnce(): void
    {
        $out = $this->model([
            self::call('load', [
                'folders' => [['id' => 'X', 'parent' => null, 'name' => 'Xray']],
                'notes' => [['id' => 'm1', 'folder' => 'X', 'title' => 'Only', 'type' => 'markdown']],
            ]),
            self::call('folders'),
            self::call('notes'),
            self::call('folder', 'A'),
            self::call('note', 'n1'),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertSame(['X'], self::ids($out['results'][1]));
        self::assertSame(['m1'], self::ids($out['results'][2]));
        self::assertNull($out['results'][3]);
        self::assertNull($out['results'][4]);
        self::assertCount(1, $out['changes']);
        self::assertSame(['X'], self::ids($out['snapshot']['folders']));
    }

    // addFolder

    public function testAddFolderSortsByNameIgnoringCase(): void
    {
        $out = $this->model([
            self::call('addFolder', ['id' => 'D', 'parent' => null, 'name' => 'delta']),
            self::call('addFolder', ['id' => 'E', 'parent' => null, 'name' => 'BRAVO']),
            self::call('folders'),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertTrue($out['results'][1]);
        // Beta < BRAVO < delta < Gamma when case is ignored; a case-sensitive sort would put BRAVO first.
        self::assertSame(['A', 'B', 'E', 'D', 'C'], self::ids($out['results'][2]));
        self::assertCount(2, $out['changes']);
    }

    public function testAddFolderTiesKeepCreationOrder(): void
    {
        $out = $this->model([
            self::call('addFolder', ['id' => 'F', 'parent' => null, 'name' => 'gamma']),
            self::call('folders'),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertSame(['A', 'B', 'C', 'F'], self::ids($out['results'][1]), 'equal names keep the older folder first');
    }

    public function testAddFolderNestedIsSortedWithinItsParent(): void
    {
        $out = $this->model([
            self::call('addFolder', ['id' => 'G', 'parent' => 'A', 'name' => 'Aardvark']),
            self::call('childrenOf', 'A'),
            self::call('childrenOf', null),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertSame(['G', 'B'], self::ids($out['results'][1]['folders']));
        self::assertSame(['A', 'C'], self::ids($out['results'][2]['folders']));
        self::assertSame(['n2'], self::ids($out['results'][1]['notes']));
    }

    // renameFolder

    public function testRenameFolderResortsByName(): void
    {
        $out = $this->model([
            self::call('renameFolder', 'A', 'Zulu'),
            self::call('folders'),
            self::call('folder', 'A'),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertSame(['B', 'C', 'A'], self::ids($out['results'][1]));
        self::assertSame('Zulu', $out['results'][2]['name']);
        self::assertCount(1, $out['changes']);
    }

    public function testRenameFolderToSameNameChangesNothing(): void
    {
        $out = $this->model([self::call('renameFolder', 'A', 'Alpha')]);
        self::assertFalse($out['results'][0]);
        self::assertCount(0, $out['changes']);
    }

    public function testRenameUnknownFolderChangesNothing(): void
    {
        $out = $this->model([self::call('renameFolder', 'nope', 'X')]);
        self::assertFalse($out['results'][0]);
        self::assertCount(0, $out['changes']);
        self::assertSame(['A', 'B', 'C'], self::ids($out['snapshot']['folders']));
    }

    // addNote

    public function testAddNoteIsAppendedAtTheEnd(): void
    {
        $out = $this->model([
            self::call('addNote', ['id' => 'n0', 'folder' => 'C', 'title' => 'Aaa', 'type' => 'markdown']),
            self::call('notes'),
        ]);
        self::assertTrue($out['results'][0]);
        // "Aaa" would sort first, so this also shows notes are not re-sorted.
        self::assertSame(['n1', 'n2', 'n3', 'n4', 'n5', 'n0'], self::ids($out['results'][1]));
        self::assertCount(1, $out['changes']);
    }

    // setNote

    public function testSetNoteMergesTitleWithoutResorting(): void
    {
        $out = $this->model([
            self::call('setNote', 'n1', ['title' => 'Zzz']),
            self::call('notes'),
            self::call('note', 'n1'),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertSame(['n1', 'n2', 'n3', 'n4', 'n5'], self::ids($out['results'][1]));
        self::assertSame(
            ['id' => 'n1', 'folder' => null, 'title' => 'Zzz', 'type' => 'markdown'],
            $out['results'][2],
        );
        self::assertCount(1, $out['changes']);
    }

    public function testSetNoteUnknownIdChangesNothing(): void
    {
        $out = $this->model([self::call('setNote', 'ghost', ['title' => 'x'])]);
        self::assertFalse($out['results'][0]);
        self::assertCount(0, $out['changes']);
    }

    public function testSetNoteSameTitleChangesNothing(): void
    {
        $out = $this->model([self::call('setNote', 'n1', ['title' => 'Root one'])]);
        self::assertFalse($out['results'][0]);
        self::assertCount(0, $out['changes']);
    }

    // moveItems

    public function testMoveNoteIntoFolder(): void
    {
        $out = $this->model([
            self::call('moveItems', [self::item('note', 'n1')], 'C'),
            self::call('note', 'n1'),
            self::call('notes'),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertSame('C', $out['results'][1]['folder']);
        self::assertSame(['n1', 'n2', 'n3', 'n4', 'n5'], self::ids($out['results'][2]));
        self::assertCount(1, $out['changes']);
    }

    public function testMoveNoteToTopLevel(): void
    {
        $out = $this->model([
            self::call('moveItems', [self::item('note', 'n2')], null),
            self::call('note', 'n2'),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertNull($out['results'][1]['folder']);
    }

    public function testMoveFolderIntoFolder(): void
    {
        $out = $this->model([
            self::call('moveItems', [self::item('folder', 'C')], 'A'),
            self::call('folder', 'C'),
            self::call('folders'),
            self::call('childrenOf', 'A'),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertSame('A', $out['results'][1]['parent']);
        self::assertSame(['A', 'B', 'C'], self::ids($out['results'][2]), 'a move does not re-sort folders');
        self::assertSame(['B', 'C'], self::ids($out['results'][3]['folders']));
        self::assertCount(1, $out['changes']);
    }

    public function testMoveFolderToTopLevel(): void
    {
        $out = $this->model([
            self::call('moveItems', [self::item('folder', 'B')], null),
            self::call('folder', 'B'),
            self::call('childrenOf', null),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertNull($out['results'][1]['parent']);
        self::assertSame(['A', 'B', 'C'], self::ids($out['results'][2]['folders']));
    }

    public function testMoveSeveralItemsAtOnce(): void
    {
        $out = $this->model([
            self::call('moveItems', [self::item('note', 'n1'), self::item('note', 'n5'), self::item('folder', 'C')], 'B'),
            self::call('note', 'n1'),
            self::call('note', 'n5'),
            self::call('folder', 'C'),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertSame('B', $out['results'][1]['folder']);
        self::assertSame('B', $out['results'][2]['folder']);
        self::assertSame('B', $out['results'][3]['parent']);
        self::assertCount(1, $out['changes']);
    }

    public function testMoveToCurrentParentChangesNothing(): void
    {
        $out = $this->model([
            self::call('moveItems', [self::item('note', 'n2')], 'A'),
            self::call('moveItems', [self::item('folder', 'B')], 'A'),
        ]);
        self::assertFalse($out['results'][0]);
        self::assertFalse($out['results'][1]);
        self::assertCount(0, $out['changes']);
    }

    public function testMoveIgnoresUnknownIds(): void
    {
        $out = $this->model([
            self::call('moveItems', [self::item('note', 'ghost'), self::item('note', 'n1')], 'C'),
            self::call('note', 'n1'),
            self::call('moveItems', [self::item('note', 'ghost')], 'C'),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertSame('C', $out['results'][1]['folder']);
        self::assertFalse($out['results'][2]);
        self::assertCount(1, $out['changes']);
    }

    // canDrop

    public function testCanDropRejectsFolderIntoItselfOrIntoADescendant(): void
    {
        $out = $this->model([
            self::call('canDrop', [self::item('folder', 'A')], 'A'),
            self::call('canDrop', [self::item('folder', 'A')], 'B'),
        ]);
        self::assertFalse($out['results'][0], 'self');
        self::assertFalse($out['results'][1], 'descendant');
    }

    public function testCanDropAllowsParentUnrelatedAndTopLevelTargets(): void
    {
        $out = $this->model([
            self::call('canDrop', [self::item('folder', 'B')], 'A'),
            self::call('canDrop', [self::item('folder', 'B')], 'C'),
            self::call('canDrop', [self::item('folder', 'A')], 'C'),
            self::call('canDrop', [self::item('folder', 'A')], null),
        ]);
        self::assertTrue($out['results'][0], 'dropping into its own parent is not a cycle');
        self::assertTrue($out['results'][1], 'unrelated folder');
        self::assertTrue($out['results'][2], 'unrelated folder');
        self::assertTrue($out['results'][3], 'null target is the top level');
    }

    public function testCanDropMixedItemsIsFalseWhenAnyFolderBlocks(): void
    {
        $out = $this->model([
            self::call('canDrop', [self::item('note', 'n1'), self::item('folder', 'A')], 'B'),
            self::call('canDrop', [self::item('note', 'n2'), self::item('folder', 'C')], 'B'),
        ]);
        self::assertFalse($out['results'][0]);
        self::assertTrue($out['results'][1]);
    }

    public function testCanDropNotesAndEmptyItemsAreAlwaysAllowed(): void
    {
        $out = $this->model([
            self::call('canDrop', [self::item('note', 'n1')], 'B'),
            self::call('canDrop', [], 'A'),
            self::call('canDrop', [], null),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertTrue($out['results'][1]);
        self::assertTrue($out['results'][2]);
    }

    // deleteScope

    public function testDeleteScopeOfNoteIsOnlyTheNote(): void
    {
        $out = $this->model([self::call('deleteScope', [self::item('note', 'n1')])]);
        self::assertSame([['n1'], []], self::scope($out['results'][0]));
    }

    public function testDeleteScopeOfFolderIncludesChildFoldersAndNotesInside(): void
    {
        $out = $this->model([self::call('deleteScope', [self::item('folder', 'A')])]);
        self::assertSame([['n2', 'n3'], ['A', 'B']], self::scope($out['results'][0]));
    }

    public function testDeleteScopeOfFolderAndItsChildHasNoDuplicates(): void
    {
        $out = $this->model([
            self::call('deleteScope', [self::item('folder', 'A'), self::item('folder', 'B')]),
        ]);
        self::assertSame([['n2', 'n3'], ['A', 'B']], self::scope($out['results'][0]));
    }

    public function testDeleteScopeOfFolderAndUnrelatedNote(): void
    {
        $out = $this->model([
            self::call('deleteScope', [self::item('folder', 'A'), self::item('note', 'n1')]),
        ]);
        self::assertSame([['n1', 'n2', 'n3'], ['A', 'B']], self::scope($out['results'][0]));
    }

    public function testDeleteScopeOfFolderAndNoteInsideHasNoDuplicates(): void
    {
        $out = $this->model([
            self::call('deleteScope', [self::item('folder', 'A'), self::item('note', 'n2')]),
        ]);
        self::assertSame([['n2', 'n3'], ['A', 'B']], self::scope($out['results'][0]));
    }

    public function testDeleteScopeOfLeafFolderWithNote(): void
    {
        $out = $this->model([self::call('deleteScope', [self::item('folder', 'C')])]);
        self::assertSame([['n4'], ['C']], self::scope($out['results'][0]));
    }

    public function testDeleteScopeIgnoresUnknownIdsAndEmptyItems(): void
    {
        $out = $this->model([
            self::call('deleteScope', [self::item('note', 'ghost'), self::item('folder', 'ghost')]),
            self::call('deleteScope', [self::item('note', 'ghost'), self::item('note', 'n4')]),
            self::call('deleteScope', []),
        ]);
        self::assertSame([[], []], self::scope($out['results'][0]));
        self::assertSame([['n4'], []], self::scope($out['results'][1]));
        self::assertSame([[], []], self::scope($out['results'][2]));
    }

    // removeItems

    public function testRemoveNoteOnly(): void
    {
        $out = $this->model([
            self::call('removeItems', [self::item('note', 'n1')]),
            self::call('notes'),
            self::call('folders'),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertSame(['n2', 'n3', 'n4', 'n5'], self::ids($out['results'][1]));
        self::assertSame(['A', 'B', 'C'], self::ids($out['results'][2]));
        self::assertCount(1, $out['changes']);
    }

    public function testRemoveFolderRemovesSubfoldersAndNotesInside(): void
    {
        $out = $this->model([self::call('removeItems', [self::item('folder', 'A')])]);
        self::assertTrue($out['results'][0]);
        self::assertSame(['C'], self::ids($out['snapshot']['folders']));
        self::assertSame(['n1', 'n4', 'n5'], self::ids($out['snapshot']['notes']));
        self::assertCount(1, $out['changes']);
    }

    public function testRemoveFolderAndItsChildNotifiesOnce(): void
    {
        $out = $this->model([
            self::call('removeItems', [self::item('folder', 'A'), self::item('folder', 'B')]),
        ]);
        self::assertTrue($out['results'][0]);
        self::assertSame(['C'], self::ids($out['snapshot']['folders']));
        self::assertSame(['n1', 'n4', 'n5'], self::ids($out['snapshot']['notes']));
        self::assertCount(1, $out['changes']);
    }

    public function testRemoveFolderAndUnrelatedNote(): void
    {
        $out = $this->model([
            self::call('removeItems', [self::item('folder', 'A'), self::item('note', 'n1')]),
        ]);
        self::assertSame(['C'], self::ids($out['snapshot']['folders']));
        self::assertSame(['n4', 'n5'], self::ids($out['snapshot']['notes']));
        self::assertCount(1, $out['changes']);
    }

    public function testRemoveUnknownItemsChangesNothing(): void
    {
        $out = $this->model([self::call('removeItems', [self::item('note', 'ghost')])]);
        self::assertFalse($out['results'][0]);
        self::assertCount(0, $out['changes']);
        self::assertSame(['n1', 'n2', 'n3', 'n4', 'n5'], self::ids($out['snapshot']['notes']));
    }

    // queries

    public function testChildrenOfReturnsOneLevel(): void
    {
        $out = $this->model([
            self::call('childrenOf', null),
            self::call('childrenOf', 'A'),
            self::call('childrenOf', 'B'),
            self::call('childrenOf', 'C'),
            self::call('childrenOf', 'nope'),
        ]);
        self::assertSame([['A', 'C'], ['n1', 'n5']], [self::ids($out['results'][0]['folders']), self::ids($out['results'][0]['notes'])]);
        self::assertSame([['B'], ['n2']], [self::ids($out['results'][1]['folders']), self::ids($out['results'][1]['notes'])]);
        self::assertSame([[], ['n3']], [self::ids($out['results'][2]['folders']), self::ids($out['results'][2]['notes'])]);
        self::assertSame([[], ['n4']], [self::ids($out['results'][3]['folders']), self::ids($out['results'][3]['notes'])]);
        self::assertSame([[], []], [self::ids($out['results'][4]['folders']), self::ids($out['results'][4]['notes'])]);
    }

    public function testFolderAndNoteLookups(): void
    {
        $out = $this->model([
            self::call('folder', 'B'),
            self::call('folder', 'nope'),
            self::call('note', 'n3'),
            self::call('note', 'ghost'),
        ]);
        self::assertSame(['id' => 'B', 'parent' => 'A', 'name' => 'Beta'], $out['results'][0]);
        self::assertNull($out['results'][1]);
        self::assertSame(['id' => 'n3', 'folder' => 'B', 'title' => 'In B', 'type' => 'markdown'], $out['results'][2]);
        self::assertNull($out['results'][3]);
    }

    public function testAncestorsOfListsParentsNearestFirst(): void
    {
        $out = $this->model([
            self::call('ancestorsOf', 'B'),
            self::call('ancestorsOf', 'A'),
            self::call('ancestorsOf', 'nope'),
        ]);
        self::assertSame(['A'], $out['results'][0]);
        self::assertSame([], $out['results'][1]);
        self::assertSame([], $out['results'][2]);
    }

    public function testDescendantFolderIdsStartsWithTheFolderItself(): void
    {
        $out = $this->model([
            self::call('descendantFolderIds', 'A'),
            self::call('descendantFolderIds', 'C'),
            self::call('descendantFolderIds', 'nope'),
        ]);
        self::assertSame(['A', 'B'], $out['results'][0]);
        self::assertSame(['C'], $out['results'][1]);
        self::assertSame(['nope'], $out['results'][2]);
    }

    public function testNotesInFoldersReturnsNotesOfTheGivenFolders(): void
    {
        $out = $this->model([
            self::call('notesInFolders', ['A', 'B']),
            self::call('notesInFolders', ['C']),
            self::call('notesInFolders', []),
            self::call('notesInFolders', ['nope']),
        ]);
        self::assertSame(['n2', 'n3'], self::sorted(self::ids($out['results'][0])));
        self::assertSame(['n4'], self::ids($out['results'][1]));
        self::assertSame([], $out['results'][2]);
        self::assertSame([], $out['results'][3]);
    }

    public function testAncestorsOfTerminatesOnParentCycle(): void
    {
        $out = $this->model([self::call('ancestorsOf', 'X')], self::cyclic());
        self::assertSame(['Y'], $out['results'][0]);
    }

    public function testDescendantFolderIdsTerminatesOnParentCycle(): void
    {
        $out = $this->model([
            self::call('descendantFolderIds', 'X'),
            self::call('descendantFolderIds', 'Z'),
        ], self::cyclic());
        self::assertSame(['X', 'Y'], $out['results'][0]);
        self::assertSame(['Z'], $out['results'][1]);
    }

    public function testQueriesAndRemovalTerminateOnParentCycle(): void
    {
        $out = $this->model([
            self::call('childrenOf', 'X'),
            self::call('notesInFolders', ['X', 'Y']),
            self::call('deleteScope', [self::item('folder', 'X')]),
            self::call('removeItems', [self::item('folder', 'X')]),
        ], self::cyclic());
        self::assertSame(['Y'], self::ids($out['results'][0]['folders']));
        self::assertSame(['m1'], self::ids($out['results'][0]['notes']));
        self::assertSame(['m1'], self::ids($out['results'][1]));
        self::assertSame([['m1'], ['X', 'Y']], self::scope($out['results'][2]));
        self::assertTrue($out['results'][3]);
        self::assertSame(['Z'], self::ids($out['snapshot']['folders']));
        self::assertSame([], self::ids($out['snapshot']['notes']));
    }

    // onChange

    public function testOnChangeOncePerChangingOperation(): void
    {
        $out = $this->model([
            self::call('addFolder', ['id' => 'D', 'parent' => null, 'name' => 'Delta']),
            self::call('renameFolder', 'D', 'Dee'),
            self::call('addNote', ['id' => 'n6', 'folder' => 'C', 'title' => 'New', 'type' => 'markdown']),
            self::call('setNote', 'n1', ['title' => 'Changed']),
            self::call('moveItems', [self::item('note', 'n1')], 'C'),
            self::call('removeItems', [self::item('note', 'n5')]),
        ]);
        self::assertSame([true, true, true, true, true, true], $out['results']);
        self::assertCount(6, $out['changes']);
    }

    public function testOnChangeNotCalledForQueries(): void
    {
        $out = $this->model([
            self::call('folders'),
            self::call('notes'),
            self::call('folder', 'A'),
            self::call('note', 'n1'),
            self::call('childrenOf', null),
            self::call('ancestorsOf', 'B'),
            self::call('descendantFolderIds', 'A'),
            self::call('notesInFolders', ['A']),
            self::call('canDrop', [self::item('folder', 'A')], 'B'),
            self::call('deleteScope', [self::item('folder', 'A')]),
        ]);
        self::assertCount(0, $out['changes']);
    }

    public function testOnChangeNotCalledForNoOps(): void
    {
        $out = $this->model([
            self::call('renameFolder', 'nope', 'X'),
            self::call('renameFolder', 'A', 'Alpha'),
            self::call('setNote', 'ghost', ['title' => 'x']),
            self::call('moveItems', [self::item('note', 'n2')], 'A'),
            self::call('removeItems', [self::item('note', 'ghost')]),
            self::call('load', ['folders' => [], 'notes' => []]),
        ]);
        self::assertSame([false, false, false, false, false], array_slice($out['results'], 0, 5));
        self::assertCount(1, $out['changes'], 'only the load, which replaced the data, notifies');
    }

    public function testOnChangeSeesTheStateAfterTheChange(): void
    {
        $out = $this->model([
            self::call('addFolder', ['id' => 'D', 'parent' => null, 'name' => 'Delta']),
        ]);
        self::assertCount(1, $out['changes']);
        self::assertSame(['A', 'B', 'D', 'C'], self::ids($out['changes'][0]['folders']));
    }

    // tree-graph.js (pure helpers over a folders array)

    /** Chain P1 > P2 > P3, and P1 > P4 with P4 > P5. */
    private static function chain(): array
    {
        return [
            ['id' => 'P1', 'parent' => null, 'name' => 'One'],
            ['id' => 'P2', 'parent' => 'P1', 'name' => 'Two'],
            ['id' => 'P3', 'parent' => 'P2', 'name' => 'Three'],
            ['id' => 'P4', 'parent' => 'P1', 'name' => 'Four'],
            ['id' => 'P5', 'parent' => 'P4', 'name' => 'Five'],
        ];
    }

    public function testGraphAncestorsOfListsParentsNearestFirst(): void
    {
        $out = $this->graph([
            self::call('ancestorsOf', 'P3'),
            self::call('ancestorsOf', 'P5'),
            self::call('ancestorsOf', 'P1'),
        ], self::chain());
        self::assertSame(['P2', 'P1'], $out['results'][0]);
        self::assertSame(['P4', 'P1'], $out['results'][1]);
        self::assertSame([], $out['results'][2]);
    }

    public function testGraphAncestorsOfUnknownIdIsEmpty(): void
    {
        $out = $this->graph([self::call('ancestorsOf', 'ghost')], self::chain());
        self::assertSame([], $out['results'][0]);
    }

    public function testGraphAncestorsOfTerminatesOnCycles(): void
    {
        $cyclic = self::cyclic()['folders'];
        $out = $this->graph([
            self::call('ancestorsOf', 'X'),
            self::call('ancestorsOf', 'Z'),
        ], $cyclic);
        self::assertSame(['Y'], $out['results'][0]);
        self::assertSame([], $out['results'][1], 'a self-parent is not its own ancestor');
    }

    public function testGraphDescendantFolderIdsStartsWithTheFolderItself(): void
    {
        $out = $this->graph([self::call('descendantFolderIds', 'P1')], self::chain());
        $ids = $out['results'][0];
        self::assertSame('P1', $ids[0]);
        self::assertSame(['P1', 'P2', 'P3', 'P4', 'P5'], self::sorted($ids));
    }

    public function testGraphDescendantFolderIdsOfLeafIsItself(): void
    {
        $out = $this->graph([self::call('descendantFolderIds', 'P3')], self::chain());
        self::assertSame(['P3'], $out['results'][0]);
    }

    public function testGraphDescendantFolderIdsOfUnknownIdIsTheIdItself(): void
    {
        $out = $this->graph([self::call('descendantFolderIds', 'ghost')], self::chain());
        self::assertSame(['ghost'], $out['results'][0]);
    }

    public function testGraphDescendantFolderIdsTerminatesOnCycles(): void
    {
        $cyclic = self::cyclic()['folders'];
        $out = $this->graph([
            self::call('descendantFolderIds', 'X'),
            self::call('descendantFolderIds', 'Z'),
        ], $cyclic);
        self::assertSame(['X', 'Y'], $out['results'][0]);
        self::assertSame(['Z'], $out['results'][1]);
    }
}
