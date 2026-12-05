<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * GET /api/bin/ (top-level binned items only) and GET /api/bin/notes/<id>/ (read one binned note).
 * Binned rows are set up through the delete endpoints, so the tests follow the real flow.
 */
final class BinApiTest extends ApiTestCase
{
    private const DB_TIMESTAMP = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/';
    private const FOLDER_KEYS = ['deleted_at', 'id', 'name', 'parent'];
    private const NOTE_KEYS = ['deleted_at', 'folder', 'id', 'title', 'type'];
    private const NOTE_READ_KEYS = ['body', 'deleted_at', 'folder', 'id', 'title', 'type', 'updated_at'];

    /** @return array{folders: list<array<string, mixed>>, notes: list<array<string, mixed>>} */
    private function bin(?string $user = 'alice'): array
    {
        $response = $this->api('GET', '/api/bin/', null, $user);
        $this->assertSame(200, $response->status(), $response->body());
        return $response->decoded();
    }

    /** Deletes through the API as alice. */
    private function deleteNote(string $note): void
    {
        $this->assertSame(204, $this->api('DELETE', "/api/notes/$note/")->status());
    }

    private function deleteFolder(string $folder): void
    {
        $this->assertSame(204, $this->api('DELETE', "/api/folders/$folder/")->status());
    }

    // ---------- GET /api/bin/ ----------

    public function testEmptyBinListsNothing(): void
    {
        $this->insertNote('Alive');
        $this->insertFolder('AliveFolder');

        $this->assertSame(['folders' => [], 'notes' => []], $this->bin());
    }

    public function testBinListsDeletedNoteAndFolderWithPresenterShape(): void
    {
        $parent = $this->insertFolder('Parent');
        $folder = $this->insertFolder('Gone', $parent);
        $note = $this->insertNote('Loose', $parent);
        $this->deleteFolder($folder);
        $this->deleteNote($note);

        $data = $this->bin();

        $this->assertCount(1, $data['folders']);
        $this->assertCount(1, $data['notes']);
        $this->assertSame(self::FOLDER_KEYS, $this->sortedKeys($data['folders'][0]));
        $this->assertSame(self::NOTE_KEYS, $this->sortedKeys($data['notes'][0]));
        $this->assertSame(['id' => $folder, 'name' => 'Gone', 'parent' => $parent], $this->without($data['folders'][0], 'deleted_at'));
        $this->assertSame(['id' => $note, 'title' => 'Loose', 'folder' => $parent, 'type' => 'markdown'], $this->without($data['notes'][0], 'deleted_at'));
        $this->assertMatchesRegularExpression(self::ISO_TIMESTAMP, (string) $data['folders'][0]['deleted_at']);
        $this->assertMatchesRegularExpression(self::ISO_TIMESTAMP, (string) $data['notes'][0]['deleted_at']);
    }

    public function testBinListsOnlyTopLevelItemsOfADeletedFolder(): void
    {
        $outer = $this->insertFolder('Outer');
        $inner = $this->insertFolder('Inner', $outer);
        $this->insertNote('InInner', $inner);
        $this->insertNote('InOuter', $outer);
        $this->deleteFolder($outer);

        $data = $this->bin();

        $this->assertSame([$outer], array_column($data['folders'], 'id'));
        $this->assertSame([], $data['notes']);
    }

    public function testEarlierBinnedNoteInsideLaterBinnedFolderIsListedSeparately(): void
    {
        $folder = $this->insertFolder('Later');
        $note = $this->insertNote('Earlier', $folder);
        $this->deleteNote($note);
        $this->deleteFolder($folder);

        $data = $this->bin();

        $this->assertSame([$folder], array_column($data['folders'], 'id'));
        $this->assertSame([$note], array_column($data['notes'], 'id'));
        $this->assertSame($folder, $data['notes'][0]['folder']);
        $this->assertLessThan($data['folders'][0]['deleted_at'], $data['notes'][0]['deleted_at'], 'the note was binned first');
    }

    public function testEarlierBinnedSubfolderInsideLaterBinnedFolderIsListedSeparately(): void
    {
        $outer = $this->insertFolder('Outer');
        $inner = $this->insertFolder('Inner', $outer);
        $this->insertNote('InInner', $inner);
        $this->deleteFolder($inner);
        $this->deleteFolder($outer);

        $data = $this->bin();

        $this->assertSame([$outer, $inner], array_column($data['folders'], 'id'), 'most recently deleted first');
        $this->assertSame($outer, $data['folders'][1]['parent']);
        $this->assertSame([], $data['notes']);
    }

    public function testBinIsSortedMostRecentlyDeletedFirst(): void
    {
        $oldest = $this->insertNote('Oldest');
        $newest = $this->insertNote('Newest');
        $middle = $this->insertNote('Middle');
        $oldFolder = $this->insertFolder('OldFolder');
        $newFolder = $this->insertFolder('NewFolder');
        $this->setDeletedAt('notes', [$oldest], '2026-01-01 00:00:00.000000');
        $this->setDeletedAt('notes', [$newest], '2026-03-01 00:00:00.000000');
        $this->setDeletedAt('notes', [$middle], '2026-02-01 00:00:00.000000');
        $this->setDeletedAt('folders', [$oldFolder], '2026-01-15 00:00:00.000000');
        $this->setDeletedAt('folders', [$newFolder], '2026-02-15 00:00:00.000000');

        $data = $this->bin();

        $this->assertSame([$newest, $middle, $oldest], array_column($data['notes'], 'id'));
        $this->assertSame([$newFolder, $oldFolder], array_column($data['folders'], 'id'));
    }

    public function testBinShowsOnlyTheOwnersItems(): void
    {
        $mine = $this->insertNote('Mine');
        $this->deleteNote($mine);
        $theirs = $this->insertNote('Theirs', null, $this->bobId);
        $this->setDeletedAt('notes', [$theirs], '2026-01-01 00:00:00.000000');
        $theirsFolder = $this->insertFolder('TheirsFolder', null, $this->bobId);
        $this->setDeletedAt('folders', [$theirsFolder], '2026-01-01 00:00:00.000000');
        $this->loginAs('bob');

        $this->assertSame([$mine], array_column($this->bin('alice')['notes'], 'id'));
        $this->assertSame([], $this->bin('alice')['folders']);
        $this->assertSame([$theirs], array_column($this->bin('bob')['notes'], 'id'));
        $this->assertSame([$theirsFolder], array_column($this->bin('bob')['folders'], 'id'));
    }

    public function testBinListRequiresLogin(): void
    {
        $response = $this->api('GET', '/api/bin/', null, null);

        $this->assertJsonError($response, 401, 'authentication required');
    }

    public function testBinListRejectsOtherMethodsAfterAuth(): void
    {
        $response = $this->api('POST', '/api/bin/', null);

        $this->assertJsonError($response, 405, 'method not allowed');
        $this->assertSame('GET, DELETE', $response->header('Allow'), 'DELETE empties the bin (see BinEmptyApiTest)');
        $this->assertSame(401, $this->api('POST', '/api/bin/', null, null)->status());
    }

    // ---------- GET /api/bin/notes/<id>/ ----------

    public function testReadBinnedNoteReturnsItsContentAndDeletedAt(): void
    {
        $note = $this->insertNote('Title', null, null, 'the body', null, '2020-05-06 07:08:09.000010');
        $this->deleteNote($note);

        $response = $this->api('GET', "/api/bin/notes/$note/");

        $this->assertSame(200, $response->status(), $response->body());
        $data = $response->decoded();
        $this->assertSame(self::NOTE_READ_KEYS, $this->sortedKeys($data));
        $this->assertSame($note, $data['id']);
        $this->assertSame('Title', $data['title']);
        $this->assertSame('the body', $data['body']);
        $this->assertNull($data['folder']);
        $this->assertSame('2020-05-06T07:08:09.000010+00:00', $data['updated_at']);
        $this->assertMatchesRegularExpression(self::ISO_TIMESTAMP, (string) $data['deleted_at']);
    }

    public function testReadInnerBinnedNoteWorks(): void
    {
        $folder = $this->insertFolder('F');
        $note = $this->insertNote('Inner', $folder, null, 'inside');
        $this->deleteFolder($folder);

        $response = $this->api('GET', "/api/bin/notes/$note/");

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame($folder, $response->decoded()['folder']);
        $this->assertSame('inside', $response->decoded()['body']);
    }

    public function testReadRejectsLiveMissingAndForeignNotesWithTheSameNotFound(): void
    {
        $live = $this->insertNote('Live');
        $this->assertSame(200, $this->api('GET', "/api/notes/$live/")->status(), 'positive control');
        $foreign = $this->insertNote('Theirs', null, $this->bobId);
        $missing = $this->uuid4();

        $liveResponse = $this->api('GET', "/api/bin/notes/$live/");
        $missingResponse = $this->api('GET', "/api/bin/notes/$missing/");
        $foreignResponse = $this->api('GET', "/api/bin/notes/$foreign/");

        $this->assertJsonError($liveResponse, 404, 'not found');
        $this->assertSame($missingResponse->status(), $liveResponse->status());
        $this->assertSame($missingResponse->decoded(), $liveResponse->decoded());
        $this->assertSame($missingResponse->decoded(), $foreignResponse->decoded());
        $this->assertSame(404, $foreignResponse->status());
    }

    public function testReadOfAnotherUsersBinnedNoteIsNotFound(): void
    {
        $theirs = $this->insertNote('Theirs', null, $this->bobId, 'secret');
        $this->setDeletedAt('notes', [$theirs], '2026-01-01 00:00:00.000000');

        $this->assertJsonError($this->api('GET', "/api/bin/notes/$theirs/"), 404, 'not found');
    }

    public function testExistingNoteRouteStillHidesBinnedNotes(): void
    {
        $note = $this->insertNote('Binned');
        $this->deleteNote($note);

        $this->assertJsonError($this->api('GET', "/api/notes/$note/"), 404, 'not found');
    }

    public function testReadBinnedNoteRequiresLoginAndRejectsOtherMethods(): void
    {
        $note = $this->insertNote('Binned');
        $this->deleteNote($note);

        $this->assertJsonError($this->api('GET', "/api/bin/notes/$note/", null, null), 401, 'authentication required');
        $response = $this->api('POST', "/api/bin/notes/$note/", null);
        $this->assertJsonError($response, 405, 'method not allowed');
        $this->assertSame('GET', $response->header('Allow'));
    }

    // ---------- No hard delete outside the bin's own empty action ----------

    public function testNoOtherRouteRemovesBinnedItemsForGood(): void
    {
        $note = $this->insertNote('Binned');
        $this->deleteNote($note);
        $folder = $this->insertFolder('BinnedFolder');
        $this->deleteFolder($folder);

        $attempts = [
            $this->api('DELETE', "/api/bin/notes/$note/"),
            $this->api('DELETE', "/api/bin/folders/$folder/"),
            $this->api('DELETE', '/api/bin/restore/'),
            $this->api('POST', "/api/bin/notes/$note/"),
        ];
        foreach ($attempts as $response) {
            $this->assertContains($response->status(), [404, 405], $response->body());
        }
        $this->assertNotNull($this->noteRow($note), 'binned note must still exist');
        $this->assertNotNull($this->folderRow($folder), 'binned folder must still exist');
        $this->assertNotNull($this->noteRow($note)['deleted_at']);
        $this->assertNotNull($this->folderRow($folder)['deleted_at']);
    }

    /** @param array<string, mixed> $row */
    private function sortedKeys(array $row): array
    {
        $keys = array_keys($row);
        sort($keys);
        return $keys;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function without(array $row, string $key): array
    {
        unset($row[$key]);
        return $row;
    }
}
