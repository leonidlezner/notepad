<?php

declare(strict_types=1);

namespace Notebook\Tests;

final class ValidationApiTest extends ApiTestCase
{
    public function testCreateFolderRequiresName(): void
    {
        foreach ([['name' => '  '], ['name' => ''], []] as $body) {
            $response = $this->api('POST', '/api/folders/', $body);
            $this->assertSame(400, $response->status(), json_encode($body));
        }
        $this->assertSame(0, $this->folderCount());
    }

    public function testFolderNameIsTrimmed(): void
    {
        $response = $this->api('POST', '/api/folders/', ['name' => '  Padded  ']);

        $this->assertSame(201, $response->status());
        $this->assertSame('Padded', $this->folderRow($response->decoded()['id'])['name']);
    }

    public function testNonUuidParentOrFolderIsBadRequest(): void
    {
        foreach (['nope', ['a'], ['a' => 1], 5, true] as $bad) {
            $response = $this->api('POST', '/api/folders/', ['name' => 'X', 'parent' => $bad]);
            $this->assertSame(400, $response->status(), json_encode($bad));
            $response = $this->api('POST', '/api/notes/', ['folder' => $bad]);
            $this->assertSame(400, $response->status(), json_encode($bad));
        }
        $this->assertSame(0, $this->folderCount());
        $this->assertSame(0, $this->noteCount());
    }

    public function testMalformedAndDeeplyNestedJsonIsBadRequest(): void
    {
        $bodies = [
            '{not json',
            '[1, 2]',
            str_repeat('[', 100000) . str_repeat(']', 100000),
            str_repeat('{"a":', 100000) . '1' . str_repeat('}', 100000),
        ];
        foreach (['/api/folders/', '/api/notes/'] as $path) {
            foreach ($bodies as $body) {
                $response = $this->rawApi('POST', $path, $body, 'alice', $this->csrfOf('alice'));
                $this->assertSame(400, $response->status(), substr($body, 0, 20));
            }
        }
    }

    public function testFolderNameMustBeAString(): void
    {
        foreach ([null, 5, ['a'], ['a' => 1], true] as $bad) {
            $response = $this->api('POST', '/api/folders/', ['name' => $bad]);
            $this->assertSame(400, $response->status(), json_encode($bad));
        }
        $folder = $this->insertFolder('Old');

        $response = $this->api('PATCH', "/api/folders/$folder/", ['name' => ['a' => 1]]);

        $this->assertSame(400, $response->status());
        $this->assertSame('Old', $this->folderRow($folder)['name']);
    }

    public function testFolderNameLengthIsLimited(): void
    {
        $response = $this->api('POST', '/api/folders/', ['name' => str_repeat('x', 256)]);
        $this->assertSame(400, $response->status());

        $response = $this->api('POST', '/api/folders/', ['name' => str_repeat('x', 255)]);
        $this->assertSame(201, $response->status());
        $folder = $response->decoded()['id'];

        $response = $this->api('PATCH', "/api/folders/$folder/", ['name' => str_repeat('y', 256)]);
        $this->assertSame(400, $response->status());
        $this->assertSame(str_repeat('x', 255), $this->folderRow($folder)['name']);
    }

    public function testNoteFieldsMustBeStrings(): void
    {
        $note = $this->insertNote('T', null, null, 'keep');
        $stamp = $this->loadNote($note)['updated_at'];

        $payloads = [
            ['title' => ['a' => 1], 'body' => 'x'],
            ['title' => 5, 'body' => 'x'],
            ['title' => 'x', 'body' => null],
            ['title' => 'x', 'body' => ['a']],
            ['title' => null, 'body' => 'x'],
        ];
        foreach ($payloads as $payload) {
            $response = $this->api('PUT', "/api/notes/$note/", $payload + ['updated_at' => $stamp]);
            $this->assertSame(400, $response->status(), json_encode($payload));
        }
        $row = $this->noteRow($note);
        $this->assertSame(['T', 'keep'], [$row['title'], $row['body']]);
    }

    public function testNoteTitleLengthIsLimited(): void
    {
        $note = $this->insertNote('T');
        $stamp = $this->loadNote($note)['updated_at'];

        $response = $this->api('PUT', "/api/notes/$note/", ['title' => str_repeat('x', 256), 'body' => '', 'updated_at' => $stamp]);
        $this->assertSame(400, $response->status());

        $response = $this->api('PUT', "/api/notes/$note/", ['title' => str_repeat('x', 255), 'body' => '', 'updated_at' => $stamp]);
        $this->assertSame(200, $response->status());
    }

    public function testBlankNoteTitleBecomesUntitled(): void
    {
        $note = $this->insertNote('Was set');
        $stamp = $this->loadNote($note)['updated_at'];

        $response = $this->api('PUT', "/api/notes/$note/", ['title' => '   ', 'body' => '', 'updated_at' => $stamp]);

        $this->assertSame(200, $response->status());
        $this->assertSame('Untitled', $response->decoded()['title']);
        $this->assertSame('Untitled', $this->noteRow($note)['title']);
    }

    public function testNoteTitleIsTrimmed(): void
    {
        $note = $this->insertNote();
        $stamp = $this->loadNote($note)['updated_at'];

        $response = $this->api('PUT', "/api/notes/$note/", ['title' => '  T  ', 'body' => '', 'updated_at' => $stamp]);

        $this->assertSame(200, $response->status());
        $this->assertSame('T', $this->noteRow($note)['title']);
    }
}
