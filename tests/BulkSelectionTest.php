<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\BulkSelection;
use Notebook\FolderGraph;
use Notebook\NotFound;
use PHPUnit\Framework\TestCase;

/** Resolves a bulk selection against the folder graph: drops nested items, rejects unknown ids. */
final class BulkSelectionTest extends TestCase
{
    private function graph(): FolderGraph
    {
        return FolderGraph::fromParents([
            'a' => null,
            'b' => 'a',
            'c' => 'b',
            'x' => null,
            'y' => 'x',
        ]);
    }

    public function testSelectsTopLevelFoldersAndRootNotes(): void
    {
        $selection = BulkSelection::resolve($this->graph(), ['n1' => null], ['a'], ['n1']);

        $this->assertSame(['a'], $selection->folders);
        $this->assertSame(['n1' => null], $selection->notes);
        $this->assertSame(['a'], $selection->selectedFolderIds);
    }

    public function testNestedFoldersAreDropped(): void
    {
        $selection = BulkSelection::resolve($this->graph(), [], ['c', 'a', 'b'], []);

        $this->assertSame(['a'], $selection->folders);
        $this->assertSame(['c', 'a', 'b'], $selection->selectedFolderIds);
    }

    public function testSiblingFoldersKeepInputOrder(): void
    {
        $selection = BulkSelection::resolve($this->graph(), [], ['x', 'a'], []);

        $this->assertSame(['x', 'a'], $selection->folders);
    }

    public function testNotesInsideSelectedFolderAreDropped(): void
    {
        $selection = BulkSelection::resolve(
            $this->graph(),
            ['inA' => 'a', 'inC' => 'c', 'atRoot' => null],
            ['a'],
            ['inA', 'inC', 'atRoot'],
        );

        $this->assertSame(['atRoot' => null], $selection->notes);
    }

    public function testNotesInUnselectedFoldersAreKept(): void
    {
        $selection = BulkSelection::resolve(
            $this->graph(),
            ['inY' => 'y', 'inB' => 'b'],
            ['a'],
            ['inY', 'inB'],
        );

        $this->assertSame(['inY' => 'y'], $selection->notes);
    }

    public function testNoteInSelectedSubfolderIsDroppedWhenAncestorSelected(): void
    {
        $selection = BulkSelection::resolve(
            $this->graph(),
            ['inC' => 'c'],
            ['b', 'a'],
            ['inC'],
        );

        $this->assertSame([], $selection->notes);
        $this->assertSame(['a'], $selection->folders);
    }

    public function testNoteKeepsItsFolderIdInMap(): void
    {
        $selection = BulkSelection::resolve($this->graph(), ['n' => 'y'], [], ['n']);

        $this->assertSame(['n' => 'y'], $selection->notes);
        $this->assertSame([], $selection->folders);
    }

    public function testUnknownFolderIdIsNotFound(): void
    {
        $this->expectException(NotFound::class);
        BulkSelection::resolve($this->graph(), [], ['nope'], []);
    }

    public function testUnknownNoteIdIsNotFound(): void
    {
        $this->expectException(NotFound::class);
        BulkSelection::resolve($this->graph(), ['n1' => null], [], ['n1', 'missing']);
    }

    public function testEmptySelectionResolvesToEmpty(): void
    {
        $selection = BulkSelection::resolve($this->graph(), [], [], []);

        $this->assertSame([], $selection->folders);
        $this->assertSame([], $selection->notes);
        $this->assertSame([], $selection->selectedFolderIds);
    }

    public function testPropertiesAreReadonly(): void
    {
        $selection = BulkSelection::resolve($this->graph(), [], ['a'], []);

        $this->expectException(\Error::class);
        $this->expectExceptionMessage('readonly');
        $selection->folders = [];
    }
}
