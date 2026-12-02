<?php

declare(strict_types=1);

namespace Notebook\Tests;

final class TreeApiTest extends ApiTestCase
{
    public function testTreeContainsOnlyOwnItemsWithoutBodies(): void
    {
        $folder = $this->insertFolder('F');
        $note = $this->insertNote('N', $folder, null, 'secret');
        $this->insertFolder('Other', null, $this->bobId);
        $this->insertNote('OtherNote', null, $this->bobId);

        $response = $this->api('GET', '/api/tree/');

        $this->assertSame(200, $response->status());
        $data = $response->decoded();
        $this->assertSame(['F'], array_column($data['folders'], 'name'));
        $this->assertSame($folder, $data['folders'][0]['id']);
        $this->assertNull($data['folders'][0]['parent']);
        $this->assertSame(['N'], array_column($data['notes'], 'title'));
        $this->assertSame($folder, $data['notes'][0]['folder']);
        $this->assertSame($note, $data['notes'][0]['id']);
        $this->assertArrayNotHasKey('body', $data['notes'][0]);
    }

    public function testTreeShowsParentOfNestedFolder(): void
    {
        $parent = $this->insertFolder('P');
        $child = $this->insertFolder('C', $parent);

        $response = $this->api('GET', '/api/tree/');
        $this->assertSame(200, $response->status());
        $data = $response->decoded();

        $children = array_values(array_filter($data['folders'], fn (array $f): bool => $f['id'] === $child));
        $this->assertCount(1, $children);
        $this->assertSame($parent, $children[0]['parent']);
    }

    public function testTreeIsEmptyForUserWithoutItems(): void
    {
        $this->insertFolder('Other', null, $this->aliceId);
        $this->loginAs('bob');

        $response = $this->api('GET', '/api/tree/', null, 'bob');

        $this->assertSame(200, $response->status());
        $this->assertSame(['folders' => [], 'notes' => []], $response->decoded());
    }

    public function testTreeOrdersFoldersByNameThenCreatedAt(): void
    {
        $b = $this->insertFolder('b', null, null, '2026-01-01 10:00:00.000000');
        $aNew = $this->insertFolder('a', null, null, '2026-01-03 10:00:00.000000');
        $aOld = $this->insertFolder('a', null, null, '2026-01-02 10:00:00.000000');

        $response = $this->api('GET', '/api/tree/');
        $this->assertSame(200, $response->status());
        $data = $response->decoded();

        $this->assertSame([$aOld, $aNew, $b], array_column($data['folders'], 'id'));
    }

    public function testTreeOrdersNotesByTitleThenCreatedAt(): void
    {
        $b = $this->insertNote('b', null, null, '', '2026-01-01 10:00:00.000000');
        $aNew = $this->insertNote('a', null, null, '', '2026-01-03 10:00:00.000000');
        $aOld = $this->insertNote('a', null, null, '', '2026-01-02 10:00:00.000000');

        $response = $this->api('GET', '/api/tree/');
        $this->assertSame(200, $response->status());
        $data = $response->decoded();

        $this->assertSame([$aOld, $aNew, $b], array_column($data['notes'], 'id'));
    }

    public function testTreeRejectsPostWithMethodNotAllowed(): void
    {
        $response = $this->api('POST', '/api/tree/', ['x' => 1]);

        $this->assertJsonError($response, 405, 'method not allowed');
        $this->assertSame('GET', $response->header('Allow'));
    }
}
