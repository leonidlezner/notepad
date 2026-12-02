<?php

declare(strict_types=1);

namespace Notebook\Tests;

final class BulkMoveApiTest extends BulkApiTestCase
{
    public function testMoveNoteIntoFolder(): void
    {
        $folder = $this->insertFolder('F');
        $note = $this->insertNote('N');

        $response = $this->move([$this->item('note', $note)], $folder);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['moved' => ['folders' => 0, 'notes' => 1]], $response->decoded());
        $this->assertSame($folder, $this->noteRow($note)['folder_id']);
    }

    public function testMoveNoteToRoot(): void
    {
        $folder = $this->insertFolder('F');
        $note = $this->insertNote('N', $folder);

        $response = $this->move([$this->item('note', $note)], null);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['moved' => ['folders' => 0, 'notes' => 1]], $response->decoded());
        $this->assertNull($this->noteRow($note)['folder_id']);
    }

    public function testMoveFolderIntoFolder(): void
    {
        $target = $this->insertFolder('Target');
        $folder = $this->insertFolder('Moving');

        $response = $this->move([$this->item('folder', $folder)], $target);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['moved' => ['folders' => 1, 'notes' => 0]], $response->decoded());
        $this->assertSame($target, $this->folderRow($folder)['parent_id']);
    }

    public function testMoveNestedFolderToRoot(): void
    {
        $outer = $this->insertFolder('Outer');
        $inner = $this->insertFolder('Inner', $outer);

        $response = $this->move([$this->item('folder', $inner)], null);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertNull($this->folderRow($inner)['parent_id']);
    }

    public function testMoveManyItemsAtOnce(): void
    {
        $target = $this->insertFolder('Target');
        $notes = [$this->insertNote('N0'), $this->insertNote('N1'), $this->insertNote('N2')];
        $folder = $this->insertFolder('Other');
        $items = [...array_map(fn (string $n): array => $this->item('note', $n), $notes), $this->item('folder', $folder)];

        $response = $this->move($items, $target);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['moved' => ['folders' => 1, 'notes' => 3]], $response->decoded());
        foreach ($notes as $note) {
            $this->assertSame($target, $this->noteRow($note)['folder_id']);
        }
        $this->assertSame($target, $this->folderRow($folder)['parent_id']);
    }

    public function testItemAlreadyInTargetIsNoOpButOk(): void
    {
        $folder = $this->insertFolder('F');
        $note = $this->insertNote('N', $folder);
        $child = $this->insertFolder('C', $folder);

        $response = $this->move([$this->item('note', $note), $this->item('folder', $child)], $folder);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['moved' => ['folders' => 0, 'notes' => 0]], $response->decoded());
    }

    public function testRootItemMovedToRootIsNoOpButOk(): void
    {
        $note = $this->insertNote('N');

        $response = $this->move([$this->item('note', $note)], null);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['moved' => ['folders' => 0, 'notes' => 0]], $response->decoded());
    }

    public function testFolderCannotBeMovedIntoItself(): void
    {
        $folder = $this->insertFolder('A');
        $note = $this->insertNote('N');

        $response = $this->move([$this->item('note', $note), $this->item('folder', $folder)], $folder);

        $this->assertSame(400, $response->status(), $response->body());
        $this->assertNull($this->folderRow($folder)['parent_id']);
        $this->assertNull($this->noteRow($note)['folder_id']);
    }

    public function testFolderCannotBeMovedIntoOwnDescendant(): void
    {
        $a = $this->insertFolder('A');
        $b = $this->insertFolder('B', $a);
        $c = $this->insertFolder('C', $b);

        $response = $this->move([$this->item('folder', $a)], $c);

        $this->assertSame(400, $response->status(), $response->body());
        $this->assertNull($this->folderRow($a)['parent_id']);
        $this->assertSame($a, $this->folderRow($b)['parent_id']);
    }

    public function testDescendantMoveRejectsWholeBatch(): void
    {
        $a = $this->insertFolder('A');
        $b = $this->insertFolder('B', $a);
        $note = $this->insertNote('N');

        $response = $this->move([$this->item('note', $note), $this->item('folder', $a)], $b);

        $this->assertSame(400, $response->status(), $response->body());
        $this->assertNull($this->noteRow($note)['folder_id']);
        $this->assertNull($this->folderRow($a)['parent_id']);
    }

    public function testItemsNestedInSelectedFolderAreIgnored(): void
    {
        $target = $this->insertFolder('Target');
        $outer = $this->insertFolder('Outer');
        $inner = $this->insertFolder('Inner', $outer);
        $note = $this->insertNote('N', $outer);
        $items = [$this->item('folder', $outer), $this->item('folder', $inner), $this->item('note', $note)];

        $response = $this->move($items, $target);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['moved' => ['folders' => 1, 'notes' => 0]], $response->decoded());
        $this->assertSame($target, $this->folderRow($outer)['parent_id']);
        $this->assertSame($outer, $this->folderRow($inner)['parent_id']);
        $this->assertSame($outer, $this->noteRow($note)['folder_id']);
    }

    public function testMovingNoteDoesNotChangeUpdatedAt(): void
    {
        $folder = $this->insertFolder('F');
        $note = $this->insertNote('N', null, null, 'keep', null, self::OLD_TIMESTAMP);

        $response = $this->move([$this->item('note', $note)], $folder);

        $this->assertSame(200, $response->status(), $response->body());
        $row = $this->noteRow($note);
        $this->assertSame($folder, $row['folder_id']);
        $this->assertSame(self::OLD_TIMESTAMP, $row['updated_at']);
        $this->assertSame('keep', $row['body']);
    }

    public function testNamesNeedNotBeUnique(): void
    {
        $first = $this->insertFolder('Same');
        $second = $this->insertFolder('Same');

        $response = $this->move([$this->item('folder', $second)], $first);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame($first, $this->folderRow($second)['parent_id']);
    }

    public function testDuplicateIdsAreCountedOnce(): void
    {
        $folder = $this->insertFolder('F');
        $note = $this->insertNote('N');

        $response = $this->move(array_fill(0, 3, $this->item('note', $note)), $folder);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['moved' => ['folders' => 0, 'notes' => 1]], $response->decoded());
    }

    public function testMoveRequiresLogin(): void
    {
        $folder = $this->insertFolder('F');
        $note = $this->insertNote('N');

        $response = $this->move([$this->item('note', $note)], $folder, null);

        $this->assertJsonError($response, 401, 'authentication required');
        $this->assertNull($this->noteRow($note)['folder_id']);
    }

    public function testMoveEnforcesCsrf(): void
    {
        $folder = $this->insertFolder('F');
        $note = $this->insertNote('N');
        $body = json_encode(['items' => [$this->item('note', $note)], 'target' => $folder]);

        $response = $this->rawApi('POST', self::MOVE_URL, (string) $body, 'alice', null);

        $this->assertJsonError($response, 403, 'CSRF verification failed');
        $this->assertNull($this->noteRow($note)['folder_id']);
    }

    public function testWrongMethodIsNotAllowedAfterAuth(): void
    {
        $response = $this->api('GET', self::MOVE_URL);

        $this->assertSame(405, $response->status(), $response->body());
        $this->assertSame(['error' => 'method not allowed'], $response->decoded());
        $this->assertSame(401, $this->api('GET', self::MOVE_URL, null, null)->status());
    }

    public function testMalformedInputIsBadRequestAndChangesNothing(): void
    {
        $folder = $this->insertFolder('F');
        $note = $this->insertNote('N');
        $valid = $this->item('note', $note);
        $badBodies = [
            ['items' => ['a' => 1], 'target' => null],
            ['items' => 'x', 'target' => null],
            ['items' => null, 'target' => null],
            ['items' => 5, 'target' => null],
            ['target' => null],
            ['items' => [], 'target' => null],
            ['items' => ['note'], 'target' => null],
            ['items' => [null], 'target' => null],
            ['items' => [['x']], 'target' => null],
            ['items' => [['id' => $note]], 'target' => null],
            ['items' => [['type' => 'note']], 'target' => null],
            ['items' => [['type' => 'Folder', 'id' => $folder]], 'target' => null],
            ['items' => [['type' => 'file', 'id' => $note]], 'target' => null],
            ['items' => [['type' => null, 'id' => $note]], 'target' => null],
            ['items' => [['type' => 'note', 'id' => 'nope']], 'target' => null],
            ['items' => [['type' => 'note', 'id' => 5]], 'target' => null],
            ['items' => [['type' => 'note', 'id' => null]], 'target' => null],
            ['items' => [$valid], 'target' => 'nope'],
            ['items' => [$valid], 'target' => 5],
            ['items' => [$valid], 'target' => []],
            ['items' => [$valid], 'target' => ['id' => $folder]],
            ['items' => [$valid]],
            ['items' => [$valid, ['type' => 'note', 'id' => 'nope']], 'target' => $folder],
        ];
        foreach ($badBodies as $body) {
            $response = $this->api('POST', self::MOVE_URL, $body);
            $this->assertSame(400, $response->status(), json_encode($body) . ' => ' . $response->body());
        }
        $this->assertSame(400, $this->rawApi('POST', self::MOVE_URL, '{not json', 'alice', $this->csrfOf('alice'))->status());
        $this->assertSame(400, $this->rawApi('POST', self::MOVE_URL, '[1, 2]', 'alice', $this->csrfOf('alice'))->status());
        $this->assertNull($this->noteRow($note)['folder_id']);
    }

    public function testMoreThan1000ItemsIsBadRequest(): void
    {
        $items = [];
        for ($i = 0; $i < 1001; $i++) {
            $items[] = $this->item('note', $this->uuid4());
        }

        $this->assertSame(400, $this->move($items, null)->status());
    }

    public function testExactly1000ItemsIsAcceptedUpToTheLimit(): void
    {
        $folder = $this->insertFolder('F');
        $notes = $this->bulkInsertNotes(1000);
        $items = array_map(fn (string $n): array => $this->item('note', $n), $notes);

        $response = $this->move($items, $folder);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['moved' => ['folders' => 0, 'notes' => 1000]], $response->decoded());
        $this->assertSame(1000, (int) $this->pdo->query("SELECT COUNT(*) FROM notes WHERE folder_id = '$folder'")->fetchColumn());
    }

    public function testForeignItemIsNotFoundAndNothingMoves(): void
    {
        $this->assertMoveEndpointLive();
        $folder = $this->insertFolder('F');
        $own = $this->insertNote('Mine');
        $theirs = $this->insertNote('Theirs', null, $this->bobId);

        $response = $this->move([$this->item('note', $own), $this->item('note', $theirs)], $folder);

        $this->assertJsonError($response, 404, 'not found');
        $this->assertNull($this->noteRow($own)['folder_id']);
        $this->assertNull($this->noteRow($theirs)['folder_id']);
    }

    public function testForeignFolderIsNotFound(): void
    {
        $this->assertMoveEndpointLive();
        $foreign = $this->insertFolder('X', null, $this->bobId);

        $response = $this->move([$this->item('folder', $foreign)], null);

        $this->assertJsonError($response, 404, 'not found');
        $this->assertNull($this->folderRow($foreign)['parent_id']);
    }

    public function testMissingItemIsNotFound(): void
    {
        $this->assertMoveEndpointLive();
        $folder = $this->insertFolder('F');
        $note = $this->insertNote('N');

        $response = $this->move([$this->item('note', $note), $this->item('note', $this->uuid4())], $folder);

        $this->assertJsonError($response, 404, 'not found');
        $this->assertNull($this->noteRow($note)['folder_id']);
    }

    public function testMoveIntoForeignTargetIsNotFound(): void
    {
        $this->assertMoveEndpointLive();
        $foreign = $this->insertFolder('X', null, $this->bobId);
        $note = $this->insertNote('N');

        $response = $this->move([$this->item('note', $note)], $foreign);

        $this->assertJsonError($response, 404, 'not found');
        $this->assertNull($this->noteRow($note)['folder_id']);
    }

    public function testMoveIntoMissingTargetIsNotFound(): void
    {
        $this->assertMoveEndpointLive();
        $note = $this->insertNote('N');

        $response = $this->move([$this->item('note', $note)], $this->uuid4());

        $this->assertJsonError($response, 404, 'not found');
        $this->assertNull($this->noteRow($note)['folder_id']);
    }

    public function testValidationRunsBeforeNotFound(): void
    {
        $foreign = $this->insertNote('Theirs', null, $this->bobId);

        $this->assertSame(400, $this->api('POST', self::MOVE_URL, ['items' => [$this->item('bogus', $foreign)], 'target' => null])->status());
        $this->assertSame(400, $this->api('POST', self::MOVE_URL, ['items' => [$this->item('note', $foreign)], 'target' => 'nope'])->status());
    }
}
