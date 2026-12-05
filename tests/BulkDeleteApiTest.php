<?php

declare(strict_types=1);

namespace Notebook\Tests;

final class BulkDeleteApiTest extends BulkApiTestCase
{
    public function testDeleteSelectedNotesAndFoldersMixed(): void
    {
        $n1 = $this->insertNote('N1');
        $n2 = $this->insertNote('N2');
        $folder = $this->insertFolder('F');
        $this->insertNote('Inside', $folder);
        $keep = $this->insertNote('Keep');
        $items = [$this->item('note', $n1), $this->item('note', $n2), $this->item('folder', $folder)];

        $response = $this->delete($items);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['deleted' => ['folders' => 1, 'notes' => 2]], $response->decoded());
        $this->assertNoteBinned($n1);
        $this->assertNoteBinned($n2);
        $this->assertFolderBinned($folder);
        $this->assertSame([$keep], array_keys($this->aliveNoteFolders()));
    }

    public function testDeleteFolderCascadesToContents(): void
    {
        $outer = $this->insertFolder('Outer');
        $inner = $this->insertFolder('Inner', $outer);
        $a = $this->insertNote('A', $outer);
        $b = $this->insertNote('B', $inner);

        $response = $this->delete([$this->item('folder', $outer)]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(1, $response->decoded()['deleted']['folders']);
        $this->assertSame(0, $this->liveFolderCount());
        $this->assertSame(0, $this->liveNoteCount());
        $this->assertNoteBinned($a);
        $this->assertNoteBinned($b);
    }

    public function testDeleteLeavesOtherUsersDataUntouched(): void
    {
        $mine = $this->insertFolder('Mine');
        $this->insertNote('MineNote', $mine);
        $theirsFolder = $this->insertFolder('Theirs', null, $this->bobId);
        $theirsNote = $this->insertNote('TheirsNote', $theirsFolder, $this->bobId);

        $response = $this->delete([$this->item('folder', $mine)]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['deleted' => ['folders' => 1, 'notes' => 0]], $response->decoded());
        $this->assertSame(1, $this->liveFolderCount());
        $this->assertSame($theirsFolder, $this->folderRow($theirsFolder)['id']);
        $this->assertSame($theirsFolder, $this->noteRow($theirsNote)['folder_id']);
        $this->assertNull($this->noteRow($theirsNote)['deleted_at']);
        $this->assertSame(1, $this->liveNoteCount());
    }

    public function testItemsNestedInSelectedFolderAreIgnoredOnDelete(): void
    {
        $outer = $this->insertFolder('Outer');
        $inner = $this->insertFolder('Inner', $outer);
        $note = $this->insertNote('N', $outer);
        $items = [$this->item('folder', $outer), $this->item('folder', $inner), $this->item('note', $note)];

        $response = $this->delete($items);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['deleted' => ['folders' => 1, 'notes' => 0]], $response->decoded());
        $this->assertSame(0, $this->liveFolderCount());
        $this->assertSame(0, $this->liveNoteCount());
    }

    public function testDeleteOnlyNotes(): void
    {
        $n1 = $this->insertNote('N1');
        $n2 = $this->insertNote('N2');

        $response = $this->delete([$this->item('note', $n1), $this->item('note', $n2)]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['deleted' => ['folders' => 0, 'notes' => 2]], $response->decoded());
        $this->assertSame(0, $this->liveNoteCount());
        $this->assertNoteBinned($n1);
        $this->assertNoteBinned($n2);
    }

    public function testDuplicateIdsAreCountedOnceOnDelete(): void
    {
        $note = $this->insertNote('N');

        $response = $this->delete(array_fill(0, 2, $this->item('note', $note)));

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['deleted' => ['folders' => 0, 'notes' => 1]], $response->decoded());
    }

    public function testDeleteRequiresLogin(): void
    {
        $note = $this->insertNote('N');

        $response = $this->delete([$this->item('note', $note)], null);

        $this->assertJsonError($response, 401, 'authentication required');
        $this->assertNoteAlive($note);
    }

    public function testDeleteEnforcesCsrf(): void
    {
        $note = $this->insertNote('N');
        $body = json_encode(['items' => [$this->item('note', $note)]]);

        $response = $this->rawApi('POST', self::DELETE_URL, (string) $body, 'alice', null);

        $this->assertJsonError($response, 403, 'CSRF verification failed');
        $this->assertNoteAlive($note);
    }

    public function testWrongMethodIsNotAllowedAfterAuth(): void
    {
        $response = $this->api('GET', self::DELETE_URL);

        $this->assertSame(405, $response->status(), $response->body());
        $this->assertSame(['error' => 'method not allowed'], $response->decoded());
        $this->assertSame(401, $this->api('GET', self::DELETE_URL, null, null)->status());
    }

    public function testMalformedInputIsBadRequestAndChangesNothing(): void
    {
        $note = $this->insertNote('N');
        $valid = $this->item('note', $note);
        $badBodies = [
            ['items' => ['a' => 1]],
            ['items' => 'x'],
            ['items' => null],
            [],
            ['items' => []],
            ['items' => ['note']],
            ['items' => [null]],
            ['items' => [['id' => $note]]],
            ['items' => [['type' => 'note']]],
            ['items' => [['type' => 'Note', 'id' => $note]]],
            ['items' => [['type' => 'file', 'id' => $note]]],
            ['items' => [['type' => 'note', 'id' => 'nope']]],
            ['items' => [['type' => 'note', 'id' => 5]]],
            ['items' => [$valid, ['type' => 'note', 'id' => 'nope']]],
        ];
        foreach ($badBodies as $body) {
            $response = $this->api('POST', self::DELETE_URL, $body);
            $this->assertSame(400, $response->status(), json_encode($body) . ' => ' . $response->body());
        }
        $this->assertSame(400, $this->rawApi('POST', self::DELETE_URL, '{not json', 'alice', $this->csrfOf('alice'))->status());
        $this->assertSame(400, $this->rawApi('POST', self::DELETE_URL, '[1, 2]', 'alice', $this->csrfOf('alice'))->status());
        $this->assertNoteAlive($note);
    }

    public function testMoreThan1000ItemsIsBadRequest(): void
    {
        $items = [];
        for ($i = 0; $i < 1001; $i++) {
            $items[] = $this->item('note', $this->uuid4());
        }

        $this->assertSame(400, $this->delete($items)->status());
    }

    public function testForeignItemIsNotFoundAndNothingIsDeleted(): void
    {
        $this->assertDeleteEndpointLive();
        $own = $this->insertNote('Mine');
        $theirs = $this->insertNote('Theirs', null, $this->bobId);

        $response = $this->delete([$this->item('note', $own), $this->item('note', $theirs)]);

        $this->assertJsonError($response, 404, 'not found');
        $this->assertNoteAlive($own);
        $this->assertNoteAlive($theirs);
    }

    public function testForeignFolderIsNotFound(): void
    {
        $this->assertDeleteEndpointLive();
        $foreign = $this->insertFolder('X', null, $this->bobId);
        $foreignNote = $this->insertNote('Theirs', $foreign, $this->bobId);

        $response = $this->delete([$this->item('folder', $foreign)]);

        $this->assertJsonError($response, 404, 'not found');
        $this->assertFolderAlive($foreign);
        $this->assertNoteAlive($foreignNote);
    }

    public function testMissingItemIsNotFound(): void
    {
        $this->assertDeleteEndpointLive();
        $own = $this->insertNote('Mine');

        $response = $this->delete([$this->item('note', $own), $this->item('folder', $this->uuid4())]);

        $this->assertJsonError($response, 404, 'not found');
        $this->assertNoteAlive($own);
    }

    public function testValidationRunsBeforeNotFound(): void
    {
        $foreign = $this->insertNote('Theirs', null, $this->bobId);

        $response = $this->delete([$this->item('bogus', $foreign)]);

        $this->assertSame(400, $response->status(), $response->body());
        $this->assertNoteAlive($foreign);
    }

    /** @return array<string, ?string> id => folder id of the alive notes of alice and bob */
    private function aliveNoteFolders(): array
    {
        return $this->pdo->query('SELECT id, folder_id FROM notes WHERE deleted_at IS NULL ORDER BY id')
            ->fetchAll(\PDO::FETCH_KEY_PAIR);
    }
}
