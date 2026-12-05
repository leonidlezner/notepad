<?php

declare(strict_types=1);

namespace Notebook\Tests;

final class NoteApiTest extends ApiTestCase
{
    public function testCreateNoteDefaultsToUntitledAtRoot(): void
    {
        $response = $this->api('POST', '/api/notes/');

        $this->assertSame(201, $response->status());
        $data = $response->decoded();
        $this->assertSame('Untitled', $data['title']);
        $this->assertSame('', $data['body']);
        $this->assertNull($data['folder']);
        $this->assertMatchesRegularExpression(self::ISO_TIMESTAMP, (string) $data['updated_at']);
        $this->assertMatchesRegularExpression(self::UUID_V4, (string) $data['id']);
        $this->assertSame(1, $this->noteCount());
        $this->assertSame($this->aliceId, (int) $this->noteRow($data['id'])['owner_id']);
    }

    public function testCreateNoteInFolder(): void
    {
        $folder = $this->insertFolder('F');

        $response = $this->api('POST', '/api/notes/', ['folder' => $folder]);

        $this->assertSame(201, $response->status());
        $this->assertSame($folder, $response->decoded()['folder']);
        $this->assertSame($folder, $this->noteRow($response->decoded()['id'])['folder_id']);
    }

    public function testGetNoteIncludesBody(): void
    {
        $note = $this->insertNote('T', null, null, 'hello');

        $response = $this->api('GET', "/api/notes/$note/");

        $this->assertSame(200, $response->status());
        $data = $response->decoded();
        $this->assertSame('hello', $data['body']);
        $this->assertSame('T', $data['title']);
        $this->assertMatchesRegularExpression(self::ISO_TIMESTAMP, (string) $data['updated_at']);
    }

    public function testSaveUpdatesTitleAndBody(): void
    {
        $note = $this->insertNote();
        $loaded = $this->loadNote($note);

        $response = $this->api('PUT', "/api/notes/$note/", [
            'title' => 'New',
            'body' => 'Text',
            'updated_at' => $loaded['updated_at'],
        ]);

        $this->assertSame(200, $response->status());
        $row = $this->noteRow($note);
        $this->assertSame('New', $row['title']);
        $this->assertSame('Text', $row['body']);
        $this->assertNotSame($loaded['updated_at'], $response->decoded()['updated_at']);
    }

    public function testSaveSetsNewerUpdatedAt(): void
    {
        $note = $this->insertNote('Orig', null, null, '', null, '2020-01-01 00:00:00.000000');
        $loaded = $this->loadNote($note);

        $response = $this->api('PUT', "/api/notes/$note/", [
            'title' => 'Orig',
            'body' => 'changed',
            'updated_at' => $loaded['updated_at'],
        ]);

        $this->assertSame(200, $response->status());
        $oldStamp = new \DateTimeImmutable((string) $loaded['updated_at']);
        $this->assertGreaterThan($oldStamp, new \DateTimeImmutable((string) $response->decoded()['updated_at']));
        $this->assertGreaterThan($oldStamp, new \DateTimeImmutable((string) $this->noteRow($note)['updated_at']));
    }

    public function testDeleteNote(): void
    {
        $note = $this->insertNote();

        $response = $this->api('DELETE', "/api/notes/$note/");

        $this->assertSame(204, $response->status());
        $this->assertSame('', $response->body());
        $this->assertNoteBinned($note);
        $this->assertSame(0, $this->liveNoteCount());
    }

    public function testNotesCollectionRejectsGetWithMethodNotAllowed(): void
    {
        $response = $this->api('GET', '/api/notes/');

        $this->assertJsonError($response, 405, 'method not allowed');
        $this->assertSame('POST', $response->header('Allow'));
    }
}
