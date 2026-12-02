<?php

declare(strict_types=1);

namespace Notebook\Tests;

final class OwnershipApiTest extends ApiTestCase
{
    public function testCannotCreateFolderInForeignParent(): void
    {
        $own = $this->insertFolder('Mine');
        $foreign = $this->insertFolder('X', null, $this->bobId);

        $this->assertSame(201, $this->api('POST', '/api/folders/', ['name' => 'Ok', 'parent' => $own])->status());
        $response = $this->api('POST', '/api/folders/', ['name' => 'B', 'parent' => $foreign]);

        $this->assertJsonError($response, 404, 'not found');
        // Mine, Ok and bob's X; the folder in the foreign parent was not created.
        $this->assertSame(3, $this->folderCount());
    }

    public function testUnknownUuidParentIsStillNotFound(): void
    {
        $response = $this->api('POST', '/api/folders/', ['name' => 'X', 'parent' => '00000000-0000-4000-8000-000000000000']);

        $this->assertJsonError($response, 404, 'not found');
    }

    public function testCannotTouchForeignFolder(): void
    {
        $own = $this->insertFolder('Mine');
        $this->assertSame(200, $this->api('GET', "/api/folders/$own/")->status(), 'positive control');
        $foreign = $this->insertFolder('X', null, $this->bobId);
        $url = "/api/folders/$foreign/";

        $this->assertJsonError($this->api('PATCH', $url, ['name' => 'Y']), 404, 'not found');
        $this->assertJsonError($this->api('GET', $url), 404, 'not found');
        $this->assertJsonError($this->api('DELETE', $url), 404, 'not found');

        $this->assertSame('X', $this->folderRow($foreign)['name']);
    }

    public function testCannotCreateNoteInForeignFolder(): void
    {
        $own = $this->insertFolder('Mine');
        $foreign = $this->insertFolder('X', null, $this->bobId);

        $this->assertSame(201, $this->api('POST', '/api/notes/', ['folder' => $own])->status(), 'positive control');
        $response = $this->api('POST', '/api/notes/', ['folder' => $foreign]);

        $this->assertJsonError($response, 404, 'not found');
        $this->assertSame(1, $this->noteCount());
    }

    public function testCannotAccessForeignNote(): void
    {
        $own = $this->insertNote('Mine', null, null, 'mine');
        $this->assertSame(200, $this->api('GET', "/api/notes/$own/")->status(), 'positive control');
        $note = $this->insertNote('T', null, $this->bobId, 'theirs');
        $url = "/api/notes/$note/";

        $this->assertJsonError($this->api('GET', $url), 404, 'not found');
        $this->assertJsonError(
            $this->api('PUT', $url, ['title' => 'x', 'body' => 'x', 'updated_at' => 'x']),
            404,
            'not found',
        );
        $this->assertJsonError($this->api('DELETE', $url), 404, 'not found');

        $row = $this->noteRow($note);
        $this->assertSame(['T', 'theirs'], [$row['title'], $row['body']]);
    }

    public function testMissingAndForeignItemsAnswerTheSame(): void
    {
        $ownFolder = $this->insertFolder('Mine');
        $this->assertSame(200, $this->api('GET', "/api/folders/$ownFolder/")->status(), 'positive control');
        $foreignFolder = $this->insertFolder('X', null, $this->bobId);
        $foreignNote = $this->insertNote('T', null, $this->bobId);
        $missing = $this->uuid4();

        $pairs = [
            ["/api/folders/$foreignFolder/", "/api/folders/$missing/"],
            ["/api/notes/$foreignNote/", "/api/notes/$missing/"],
        ];
        foreach ($pairs as [$foreignPath, $missingPath]) {
            $foreign = $this->api('GET', $foreignPath);
            $gone = $this->api('GET', $missingPath);
            $this->assertSame(404, $foreign->status());
            $this->assertSame($gone->status(), $foreign->status());
            $this->assertSame($gone->decoded(), $foreign->decoded());
        }
    }

    public function testSecondUserSeesOnlyOwnItems(): void
    {
        $this->insertFolder('AliceFolder');
        $this->insertNote('AliceNote');
        $this->loginAs('bob');
        $bobFolder = $this->insertFolder('BobFolder', null, $this->bobId);

        $response = $this->api('GET', '/api/tree/', null, 'bob');
        $this->assertSame(200, $response->status());
        $data = $response->decoded();

        $this->assertSame([$bobFolder], array_column($data['folders'], 'id'));
        $this->assertSame([], $data['notes']);
    }

    public function testSecondUserCannotReadAliceItems(): void
    {
        $folder = $this->insertFolder('AliceFolder');
        $note = $this->insertNote('AliceNote', null, null, 'secret');
        $this->assertSame(200, $this->api('GET', "/api/notes/$note/")->status(), 'positive control for alice');
        $this->loginAs('bob');

        $this->assertJsonError($this->api('GET', "/api/folders/$folder/", null, 'bob'), 404, 'not found');
        $this->assertJsonError($this->api('GET', "/api/notes/$note/", null, 'bob'), 404, 'not found');
        $this->assertJsonError($this->api('DELETE', "/api/notes/$note/", null, 'bob'), 404, 'not found');
        $this->assertSame('secret', $this->noteRow($note)['body']);
    }
}
