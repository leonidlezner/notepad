<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * DELETE /api/bin/ (empty bin): permanently removes every binned folder and note of the logged-in user,
 * inner rows included, in one transaction. Live items and other users' items are untouched.
 * Binned rows are set up through the delete endpoints, so the tests follow the real flow.
 */
final class BinEmptyApiTest extends BulkApiTestCase
{
    private const URL = '/api/bin/';

    /** @return array{folders: list<array<string, mixed>>, notes: list<array<string, mixed>>} */
    private function bin(?string $user = 'alice'): array
    {
        $response = $this->api('GET', self::URL, null, $user);
        $this->assertSame(200, $response->status(), $response->body());
        return $response->decoded();
    }

    private function emptyBin(?string $user = 'alice'): \Notebook\Response
    {
        return $this->api('DELETE', self::URL, null, $user);
    }

    private function countWhere(string $table, string $condition): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM $table WHERE $condition")->fetchColumn();
    }

    // ---------- Result and removal ----------

    public function testEmptyBinAnswersZerosAndChangesNothing(): void
    {
        $live = $this->insertNote('Alive');
        $this->insertFolder('AliveFolder');

        $response = $this->emptyBin();

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['deleted' => ['folders' => 0, 'notes' => 0]], $response->decoded());
        $this->assertNotNull($this->noteRow($live));
        $this->assertSame(1, $this->liveNoteCount());
    }

    public function testEmptyBinRemovesBinnedRowsAndCountsThemIncludingInnerOnes(): void
    {
        $folder = $this->insertFolder('F');
        $inner = $this->insertFolder('S', $folder);
        $innerNote = $this->insertNote('InInner', $inner);
        $folderNote = $this->insertNote('InF', $folder);
        $this->deleteFolder($folder);
        $loose = $this->insertNote('Loose');
        $this->deleteNote($loose);

        $response = $this->emptyBin();

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['deleted' => ['folders' => 2, 'notes' => 3]], $response->decoded());
        $this->assertNull($this->folderRow($folder), 'binned folder row must be gone');
        $this->assertNull($this->folderRow($inner), 'binned subfolder row must be gone');
        $this->assertNull($this->noteRow($innerNote));
        $this->assertNull($this->noteRow($folderNote));
        $this->assertNull($this->noteRow($loose));
    }

    public function testEmptyBinLeavesLiveItemsInTheTree(): void
    {
        $liveFolder = $this->insertFolder('LiveFolder');
        $liveNote = $this->insertNote('LiveNote', $liveFolder);
        $gone = $this->insertNote('Gone');
        $this->deleteNote($gone);

        $this->assertSame(200, $this->emptyBin()->status());

        $this->assertFolderAlive($liveFolder);
        $this->assertNoteAlive($liveNote);
        $this->assertSame($liveFolder, $this->noteRow($liveNote)['folder_id']);
        $tree = $this->api('GET', '/api/tree/')->decoded();
        $this->assertSame([$liveFolder], array_column($tree['folders'], 'id'));
        $this->assertSame([$liveNote], array_column($tree['notes'], 'id'));
    }

    public function testEmptyBinNeverTouchesAnotherUsersItemsLiveOrBinned(): void
    {
        $bobLive = $this->insertNote('BobLive', null, $this->bobId);
        $bobBinned = $this->insertNote('BobBinned', null, $this->bobId);
        $this->setDeletedAt('notes', [$bobBinned], '2026-01-01 00:00:00.000000');
        $bobFolder = $this->insertFolder('BobFolder', null, $this->bobId);
        $this->setDeletedAt('folders', [$bobFolder], '2026-01-01 00:00:00.000000');
        $mine = $this->insertNote('Mine');
        $this->deleteNote($mine);

        $response = $this->emptyBin('alice');

        $this->assertSame(['deleted' => ['folders' => 0, 'notes' => 1]], $response->decoded());
        $this->assertNull($this->noteRow($mine));
        $this->assertNotNull($this->noteRow($bobLive), "bob's live note must survive");
        $this->assertNotNull($this->noteRow($bobBinned), "bob's binned note must survive");
        $this->assertNotNull($this->folderRow($bobFolder), "bob's binned folder must survive");
        $this->loginAs('bob');
        $this->assertSame([$bobBinned], array_column($this->bin('bob')['notes'], 'id'));
        $this->assertSame([$bobFolder], array_column($this->bin('bob')['folders'], 'id'));
    }

    public function testBobEmptyingHisBinKeepsAlicesBinnedItems(): void
    {
        $mine = $this->insertNote('Mine');
        $this->deleteNote($mine);
        $this->insertNote('BobsLive', null, $this->bobId);
        $theirs = $this->insertNote('Bobs', null, $this->bobId);
        $this->setDeletedAt('notes', [$theirs], '2026-01-01 00:00:00.000000');
        $this->loginAs('bob');

        $response = $this->emptyBin('bob');

        $this->assertSame(['deleted' => ['folders' => 0, 'notes' => 1]], $response->decoded());
        $this->assertNull($this->noteRow($theirs));
        $this->assertNotNull($this->noteRow($mine), "alice's binned note must survive bob's empty");
        $this->assertSame([$mine], array_column($this->bin('alice')['notes'], 'id'));
    }

    public function testSecondEmptyAnswersZeros(): void
    {
        $note = $this->insertNote('Gone');
        $this->deleteNote($note);
        $this->assertSame(200, $this->emptyBin()->status());

        $response = $this->emptyBin();

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['deleted' => ['folders' => 0, 'notes' => 0]], $response->decoded());
    }

    public function testAfterEmptyingBinIsEmptyAndBinnedItemsAreGoneForEveryRoute(): void
    {
        $folder = $this->insertFolder('F');
        $note = $this->insertNote('Inner', $folder);
        $this->deleteFolder($folder);
        $this->assertSame(200, $this->emptyBin()->status());

        $this->assertSame(['folders' => [], 'notes' => []], $this->bin());
        $this->assertJsonError($this->api('GET', "/api/bin/notes/$note/"), 404, 'not found');
        $this->assertJsonError($this->api('POST', '/api/bin/restore/', ['type' => 'folder', 'id' => $folder]), 404, 'not found');
        $this->assertJsonError($this->api('POST', '/api/bin/restore/', ['type' => 'note', 'id' => $note]), 404, 'not found');
        $this->assertSame(0, $this->countWhere('folders', 'deleted_at IS NOT NULL'));
        $this->assertSame(0, $this->countWhere('notes', 'deleted_at IS NOT NULL'));
    }

    // ---------- Large binned trees ----------

    public function testSixtyFourLevelBinnedChainIsRemovedInOneCall(): void
    {
        $chain = $this->buildChain(64);
        $this->insertNote('Deepest', $chain[63]);
        $this->assertSame(204, $this->api('DELETE', "/api/folders/$chain[0]/")->status());

        $response = $this->emptyBin();

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['deleted' => ['folders' => 64, 'notes' => 1]], $response->decoded());
        $this->assertSame(0, $this->folderCount());
        $this->assertSame(0, $this->noteCount());
    }

    public function testBinnedSubtreeWithOverAThousandItemsIsRemovedInOneCall(): void
    {
        $folder = $this->insertFolder('Big');
        $sub = $this->insertFolder('Sub', $folder);
        $this->bulkInsertNotes(1200, $folder);
        $this->bulkInsertNotes(5, $sub);
        $this->assertSame(204, $this->api('DELETE', "/api/folders/$folder/")->status());
        $this->assertSame(1205, $this->countWhere('notes', 'deleted_at IS NOT NULL'), 'control: 1205 binned notes');

        $response = $this->emptyBin();

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['deleted' => ['folders' => 2, 'notes' => 1205]], $response->decoded());
        $this->assertSame(0, $this->folderCount());
        $this->assertSame(0, $this->noteCount());
    }

    // ---------- Check order and errors ----------

    public function testEmptyBinRequiresLoginBeforeAnythingElse(): void
    {
        $note = $this->insertNote('Gone');
        $this->deleteNote($note);

        $response = $this->emptyBin(null);

        $this->assertJsonError($response, 401, 'authentication required');
        $this->assertNotNull($this->noteRow($note)['deleted_at'], 'anonymous request must not empty the bin');
    }

    public function testEmptyBinChecksCsrfBeforeEverythingElse(): void
    {
        $note = $this->insertNote('Gone');
        $this->deleteNote($note);

        $missing = $this->rawApi('DELETE', self::URL, '', 'alice', null);
        $wrong = $this->rawApi('DELETE', self::URL, '', 'alice', 'not-the-token');

        $this->assertJsonError($missing, 403, 'CSRF verification failed');
        $this->assertJsonError($wrong, 403, 'CSRF verification failed');
        $this->assertNotNull($this->noteRow($note)['deleted_at'], 'a request without a valid token must not empty the bin');
    }

    public function testBinRejectsOtherMethodsWithAllowGetAndDelete(): void
    {
        $note = $this->insertNote('Gone');
        $this->deleteNote($note);

        foreach (['POST', 'PUT', 'PATCH'] as $method) {
            $response = $this->api($method, self::URL, null);
            $this->assertJsonError($response, 405, 'method not allowed');
            $this->assertSame('GET, DELETE', $response->header('Allow'), $method);
        }
        $this->assertNotNull($this->noteRow($note)['deleted_at'], 'a rejected method must not empty the bin');
    }

    public function testMethodCheckComesAfterLogin(): void
    {
        $response = $this->api('POST', self::URL, null, null);

        $this->assertJsonError($response, 401, 'authentication required');
    }

    public function testMethodCheckComesAfterCsrf(): void
    {
        $response = $this->rawApi('POST', self::URL, '{}', 'alice', null);

        $this->assertJsonError($response, 403, 'CSRF verification failed');
    }

    public function testGetBinStillWorksAfterTheNewRoute(): void
    {
        $note = $this->insertNote('Gone');
        $this->deleteNote($note);

        $this->assertSame([$note], array_column($this->bin()['notes'], 'id'));
    }

    private function deleteFolder(string $folder): void
    {
        $this->assertSame(204, $this->api('DELETE', "/api/folders/$folder/")->status());
    }

    private function deleteNote(string $note): void
    {
        $this->assertSame(204, $this->api('DELETE', "/api/notes/$note/")->status());
    }
}
