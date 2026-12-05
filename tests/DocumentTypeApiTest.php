<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * Document types on the notes API: POST /api/notes/ takes an optional type (markdown|excalidraw, default markdown),
 * every note shape carries the type, and a type cannot be changed by PUT.
 */
final class DocumentTypeApiTest extends ApiTestCase
{
    private const EXCALIDRAW_BODY = '{"type":"excalidraw","version":2,"elements":[],"appState":{},"files":{}}';

    private function sortedKeys(array $row): array
    {
        $keys = array_keys($row);
        sort($keys);
        return $keys;
    }

    public function testCreateWithoutTypeIsMarkdown(): void
    {
        $response = $this->api('POST', '/api/notes/');

        $this->assertSame(201, $response->status(), $response->body());
        $this->assertSame('markdown', $response->decoded()['type']);
        $this->assertSame('markdown', $this->noteRow($response->decoded()['id'])['type']);
    }

    public function testCreateExplicitMarkdownType(): void
    {
        $response = $this->api('POST', '/api/notes/', ['type' => 'markdown']);

        $this->assertSame(201, $response->status(), $response->body());
        $this->assertSame('markdown', $response->decoded()['type']);
    }

    public function testCreateExcalidrawNoteHasEmptyBody(): void
    {
        $response = $this->api('POST', '/api/notes/', ['type' => 'excalidraw', 'title' => 'Board']);

        $this->assertSame(201, $response->status(), $response->body());
        $data = $response->decoded();
        $this->assertSame('excalidraw', $data['type']);
        $this->assertSame('', $data['body']);
        $this->assertSame('excalidraw', $this->noteRow($data['id'])['type']);
    }

    public function testCreateInFolderKeepsType(): void
    {
        $folder = $this->insertFolder('F');

        $response = $this->api('POST', '/api/notes/', ['type' => 'excalidraw', 'folder' => $folder]);

        $this->assertSame(201, $response->status(), $response->body());
        $this->assertSame($folder, $response->decoded()['folder']);
        $this->assertSame('excalidraw', $response->decoded()['type']);
    }

    public function testUnknownTypeIsBadRequestAndCreatesNothing(): void
    {
        $response = $this->api('POST', '/api/notes/', ['type' => 'whiteboard']);

        $this->assertSame(400, $response->status(), $response->body());
        $this->assertArrayHasKey('error', $response->decoded());
        $this->assertSame(0, $this->noteCount());
    }

    public function testNonStringTypeIsBadRequest(): void
    {
        foreach ([5, true, ['markdown'], ['a' => 1]] as $bad) {
            $response = $this->api('POST', '/api/notes/', ['type' => $bad]);
            $this->assertSame(400, $response->status(), json_encode($bad));
        }
        $this->assertSame(0, $this->noteCount());
    }

    public function testBadTypeIsCheckedBeforeFolderOwnership(): void
    {
        $bobFolder = $this->insertFolder('Bob', null, $this->bobId);

        $response = $this->api('POST', '/api/notes/', ['type' => 'whiteboard', 'folder' => $bobFolder]);

        $this->assertSame(400, $response->status(), $response->body());
        $this->assertSame(0, $this->noteCount());
    }

    public function testBadTypeIsCheckedBeforeMissingFolder(): void
    {
        $response = $this->api('POST', '/api/notes/', ['type' => 'whiteboard', 'folder' => $this->uuid4()]);

        $this->assertSame(400, $response->status(), $response->body());
    }

    public function testGetNoteReturnsType(): void
    {
        $markdown = $this->insertNote('M');
        $board = $this->insertNote('B', null, null, '', null, null, 'excalidraw');

        $this->assertSame('markdown', $this->api('GET', "/api/notes/$markdown/")->decoded()['type']);
        $this->assertSame('excalidraw', $this->api('GET', "/api/notes/$board/")->decoded()['type']);
    }

    public function testGetNoteShapeIncludesType(): void
    {
        $note = $this->insertNote('T', null, null, 'hello');

        $data = $this->api('GET', "/api/notes/$note/")->decoded();

        $this->assertSame(['body', 'folder', 'id', 'title', 'type', 'updated_at'], $this->sortedKeys($data));
    }

    public function testPutResponseIncludesType(): void
    {
        $note = $this->insertNote('T', null, null, '', null, null, 'excalidraw');
        $loaded = $this->loadNote($note);

        $response = $this->api('PUT', "/api/notes/$note/", [
            'title' => 'T2',
            'body' => self::EXCALIDRAW_BODY,
            'updated_at' => $loaded['updated_at'],
        ]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame('excalidraw', $response->decoded()['type']);
    }

    public function testPutWithSameTypeIsAccepted(): void
    {
        $note = $this->insertNote('T', null, null, 'text');
        $loaded = $this->loadNote($note);

        $response = $this->api('PUT', "/api/notes/$note/", [
            'type' => 'markdown',
            'title' => 'T',
            'body' => 'text 2',
            'updated_at' => $loaded['updated_at'],
        ]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame('markdown', $this->noteRow($note)['type']);
    }

    public function testPutChangingTypeIsBadRequestAndKeepsNote(): void
    {
        $note = $this->insertNote('T', null, null, 'text');
        $loaded = $this->loadNote($note);
        $before = $this->noteRow($note);

        $response = $this->api('PUT', "/api/notes/$note/", [
            'type' => 'excalidraw',
            'title' => 'Changed',
            'body' => self::EXCALIDRAW_BODY,
            'updated_at' => $loaded['updated_at'],
        ]);

        $this->assertSame(400, $response->status(), $response->body());
        $this->assertArrayHasKey('error', $response->decoded());
        $this->assertSame('markdown', $this->noteRow($note)['type']);
        $this->assertSame($before['title'], $this->noteRow($note)['title']);
        $this->assertSame($before['body'], $this->noteRow($note)['body']);
    }

    public function testPutChangingTypeIsValidationBeforeConflict(): void
    {
        $note = $this->insertNote('T', null, null, 'text');
        $stale = $this->loadNote($note)['updated_at'];
        $this->api('PUT', "/api/notes/$note/", ['title' => 'Newer', 'body' => 'x', 'updated_at' => $stale]);

        $response = $this->api('PUT', "/api/notes/$note/", [
            'type' => 'excalidraw',
            'title' => 'Stale',
            'body' => self::EXCALIDRAW_BODY,
            'updated_at' => $stale,
        ]);

        $this->assertSame(400, $response->status(), 'type change is validation, so it must not answer 409');
    }

    public function testPutUnknownTypeIsBadRequest(): void
    {
        $note = $this->insertNote('T', null, null, 'text');
        $loaded = $this->loadNote($note);

        $response = $this->api('PUT', "/api/notes/$note/", [
            'type' => 'whiteboard',
            'title' => 'T',
            'body' => 'text',
            'updated_at' => $loaded['updated_at'],
        ]);

        $this->assertSame(400, $response->status(), $response->body());
        $this->assertSame('markdown', $this->noteRow($note)['type']);
    }

    public function testTreeSummariesIncludeType(): void
    {
        $folder = $this->insertFolder('F');
        $this->insertNote('M', $folder);
        $this->insertNote('B', null, null, '', null, null, 'excalidraw');

        $notes = $this->api('GET', '/api/tree/')->decoded()['notes'];

        $byTitle = array_column($notes, 'type', 'title');
        $this->assertSame(['B' => 'excalidraw', 'M' => 'markdown'], $byTitle);
        foreach ($notes as $note) {
            $this->assertSame(['folder', 'id', 'title', 'type'], $this->sortedKeys($note));
        }
    }
}
