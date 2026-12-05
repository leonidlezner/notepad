<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * Document types across the bin, restore, bulk move and bulk delete, and ownership of typed notes.
 */
final class DocumentTypeBinApiTest extends BulkApiTestCase
{
    private const EXCALIDRAW_BODY = '{"type":"excalidraw","version":2,"elements":[],"appState":{},"files":{}}';

    private function deleteNote(string $note): void
    {
        $this->assertSame(204, $this->api('DELETE', "/api/notes/$note/")->status());
    }

    /** @return list<array<string, mixed>> */
    private function binNotes(): array
    {
        $response = $this->api('GET', '/api/bin/');
        $this->assertSame(200, $response->status(), $response->body());
        return $response->decoded()['notes'];
    }

    public function testBinListShowsTypeOfEachBinnedNote(): void
    {
        $markdown = $this->insertNote('M');
        $board = $this->insertNote('B', null, null, '', null, null, 'excalidraw');
        $this->deleteNote($markdown);
        $this->deleteNote($board);

        $types = array_column($this->binNotes(), 'type', 'id');
        ksort($types);

        $expected = [$markdown => 'markdown', $board => 'excalidraw'];
        ksort($expected);
        $this->assertSame($expected, $types);
    }

    public function testBinListEntryKeysIncludeType(): void
    {
        $board = $this->insertNote('B', null, null, '', null, null, 'excalidraw');
        $this->deleteNote($board);

        $entry = $this->binNotes()[0];

        $keys = array_keys($entry);
        sort($keys);
        $this->assertSame(['deleted_at', 'folder', 'id', 'title', 'type'], $keys);
    }

    public function testBinnedNoteReadReturnsType(): void
    {
        $board = $this->insertNote('B', null, null, self::EXCALIDRAW_BODY, null, null, 'excalidraw');
        $this->deleteNote($board);

        $response = $this->api('GET', "/api/bin/notes/$board/");

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame('excalidraw', $response->decoded()['type']);
        $this->assertSame(self::EXCALIDRAW_BODY, $response->decoded()['body']);
    }

    public function testSoftDeleteKeepsType(): void
    {
        $board = $this->insertNote('B', null, null, '', null, null, 'excalidraw');

        $this->deleteNote($board);

        $this->assertSame('excalidraw', $this->noteRow($board)['type']);
    }

    public function testRestoreKeepsType(): void
    {
        $board = $this->insertNote('B', null, null, '', null, null, 'excalidraw');
        $this->deleteNote($board);

        $response = $this->api('POST', '/api/bin/restore/', ['type' => 'note', 'id' => $board]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame('excalidraw', $this->noteRow($board)['type']);
        $this->assertSame('excalidraw', $this->api('GET', "/api/notes/$board/")->decoded()['type']);
    }

    public function testBulkMoveMixedTypesKeepsEachType(): void
    {
        $target = $this->insertFolder('Target');
        $markdown = $this->insertNote('M');
        $board = $this->insertNote('B', null, null, '', null, null, 'excalidraw');

        $response = $this->api('POST', self::MOVE_URL, [
            'items' => [$this->item('note', $markdown), $this->item('note', $board)],
            'target' => $target,
        ]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame('markdown', $this->noteRow($markdown)['type']);
        $this->assertSame('excalidraw', $this->noteRow($board)['type']);
        $this->assertSame($target, $this->noteRow($board)['folder_id']);
    }

    public function testBulkDeleteMixedTypesBinsBoth(): void
    {
        $markdown = $this->insertNote('M');
        $board = $this->insertNote('B', null, null, '', null, null, 'excalidraw');

        $response = $this->api('POST', self::DELETE_URL, [
            'items' => [$this->item('note', $markdown), $this->item('note', $board)],
        ]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertNoteBinned($markdown);
        $this->assertNoteBinned($board);
        $this->assertSame('excalidraw', $this->noteRow($board)['type']);
    }

    public function testAnotherUsersExcalidrawNoteIsNotFound(): void
    {
        $bobBoard = $this->insertNote('B', null, $this->bobId, self::EXCALIDRAW_BODY, null, null, 'excalidraw');
        $stamp = $this->isoOf($this->noteRow($bobBoard)['updated_at']);

        $this->assertSame(404, $this->api('GET', "/api/notes/$bobBoard/")->status());
        $this->assertSame(404, $this->api('GET', "/api/bin/notes/$bobBoard/")->status());
        $this->assertSame(404, $this->api('PUT', "/api/notes/$bobBoard/", [
            'title' => 'Hacked',
            'body' => self::EXCALIDRAW_BODY,
            'updated_at' => $stamp,
        ])->status());
        $this->assertSame(404, $this->api('DELETE', "/api/notes/$bobBoard/")->status());
        $this->assertSame('excalidraw', $this->noteRow($bobBoard)['type']);
        $this->assertNull($this->noteRow($bobBoard)['deleted_at']);
    }
}
