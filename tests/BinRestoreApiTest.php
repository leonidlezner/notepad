<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * POST /api/bin/restore/ with {"type": "note"|"folder", "id": "<uuid>"}. Restores a top-level binned item
 * together with everything that shares its deleted_at.
 */
final class BinRestoreApiTest extends BulkApiTestCase
{
    private const RESTORE_URL = '/api/bin/restore/';

    private function restore(string $type, string $id, ?string $user = 'alice'): \Notebook\Response
    {
        return $this->api('POST', self::RESTORE_URL, ['type' => $type, 'id' => $id], $user);
    }

    private function deleteNote(string $note): void
    {
        $this->assertSame(204, $this->api('DELETE', "/api/notes/$note/")->status());
    }

    private function deleteFolder(string $folder): void
    {
        $this->assertSame(204, $this->api('DELETE', "/api/folders/$folder/")->status());
    }

    /** @return list<string> ids of the alive items of the given kind in the bin list */
    private function binIds(string $kind): array
    {
        $response = $this->api('GET', '/api/bin/');
        $this->assertSame(200, $response->status(), $response->body());
        return array_column($response->decoded()[$kind], 'id');
    }

    /** @return array{folders: list<array<string, mixed>>, notes: list<array<string, mixed>>} */
    private function tree(): array
    {
        $response = $this->api('GET', '/api/tree/');
        $this->assertSame(200, $response->status(), $response->body());
        return $response->decoded();
    }

    // ---------- Happy path ----------

    public function testRestoreNoteReturnsItToItsAliveFolderAndLeavesTheBin(): void
    {
        $folder = $this->insertFolder('F');
        $note = $this->insertNote('N', $folder, null, 'text');
        $this->deleteNote($note);
        $this->assertSame([$note], $this->binIds('notes'), 'positive control: the note is binned');

        $response = $this->restore('note', $note);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['restored' => ['folders' => 0, 'notes' => 1]], $response->decoded());
        $this->assertNull($this->noteRow($note)['deleted_at']);
        $this->assertSame($folder, $this->noteRow($note)['folder_id']);
        $this->assertSame([], $this->binIds('notes'));
        $this->assertSame([$note], array_column($this->tree()['notes'], 'id'));
    }

    public function testRestoreNoteNeverChangesUpdatedAt(): void
    {
        $note = $this->insertNote('N', null, null, 'text', null, '2020-01-01 00:00:00.000000');
        $before = $this->noteRow($note)['updated_at'];
        $this->deleteNote($note);
        $this->assertSame($before, $this->noteRow($note)['updated_at'], 'delete must not change updated_at');

        $this->assertSame(200, $this->restore('note', $note)->status());

        $this->assertSame($before, $this->noteRow($note)['updated_at'], 'restore must not change updated_at');
    }

    public function testRestoredNoteIsEditableAgain(): void
    {
        $note = $this->insertNote('Old', null, null, 'old body');
        $this->deleteNote($note);
        $this->assertSame(200, $this->restore('note', $note)->status());
        $loaded = $this->loadNote($note);

        $response = $this->api('PUT', "/api/notes/$note/", ['title' => 'New', 'body' => 'new body', 'updated_at' => $loaded['updated_at']]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame('new body', $this->noteRow($note)['body']);
    }

    public function testRestoreFolderBringsBackItsContentsWithTheSameDeletedAt(): void
    {
        $folder = $this->insertFolder('F');
        $sub = $this->insertFolder('Sub', $folder);
        $noteInFolder = $this->insertNote('InF', $folder);
        $noteInSub = $this->insertNote('InSub', $sub);
        $this->deleteFolder($folder);

        $response = $this->restore('folder', $folder);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['restored' => ['folders' => 2, 'notes' => 2]], $response->decoded());
        $this->assertFolderAlive($folder);
        $this->assertFolderAlive($sub);
        $this->assertNoteAlive($noteInFolder);
        $this->assertNoteAlive($noteInSub);
        $this->assertSame($folder, $this->folderRow($sub)['parent_id']);
        $this->assertSame([], $this->binIds('folders'));
        $this->assertSame([], $this->binIds('notes'));
        $treeIds = array_column($this->tree()['folders'], 'id');
        sort($treeIds);
        $expected = [$folder, $sub];
        sort($expected);
        $this->assertSame($expected, $treeIds);
    }

    public function testRestoreFolderGoesBackUnderItsAliveOriginalParent(): void
    {
        $parent = $this->insertFolder('Parent');
        $folder = $this->insertFolder('F', $parent);
        $this->deleteFolder($folder);

        $response = $this->restore('folder', $folder);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame($parent, $this->folderRow($folder)['parent_id']);
        $parents = array_column($this->tree()['folders'], 'parent', 'id');
        $this->assertSame($parent, $parents[$folder] ?? null, 'the restored folder is back in its parent in the tree');
    }

    public function testRestoreFolderBelowDeepParentStaysUnderItWhenWithinDepthLimit(): void
    {
        $parent = $this->insertFolder('P');
        $x = $this->insertFolder('X', $parent);
        $this->insertFolder('Y', $x);
        $this->deleteFolder($x);
        $chain = $this->buildChain(57);
        $this->assertSame(200, $this->move([$this->item('folder', $parent)], end($chain))->status(), 'control: P goes to depth 58');

        $response = $this->restore('folder', $x);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame($parent, $this->folderRow($x)['parent_id']);
    }

    // ---------- Parent rules ----------

    public function testRestoreFolderGoesToTopLevelWhenOriginalParentIsStillBinned(): void
    {
        $parent = $this->insertFolder('Parent');
        $folder = $this->insertFolder('F', $parent);
        $this->deleteFolder($folder);
        $this->deleteFolder($parent);
        $this->assertSame([$parent, $folder], $this->binIds('folders'), 'positive control: both are separate bin entries');

        $response = $this->restore('folder', $folder);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['restored' => ['folders' => 1, 'notes' => 0]], $response->decoded());
        $this->assertNull($this->folderRow($folder)['parent_id']);
        $this->assertFolderBinned($parent);
        $this->assertSame([$folder], array_column($this->tree()['folders'], 'id'));
    }

    public function testRestoreNoteGoesToTopLevelWhenItsFolderIsStillBinned(): void
    {
        $folder = $this->insertFolder('F');
        $note = $this->insertNote('Earlier', $folder);
        $this->deleteNote($note);
        $this->deleteFolder($folder);
        $this->assertSame([$note], $this->binIds('notes'), 'positive control: the earlier note is its own entry');

        $response = $this->restore('note', $note);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['restored' => ['folders' => 0, 'notes' => 1]], $response->decoded());
        $this->assertNull($this->noteRow($note)['folder_id'], 'binned parent is not kept');
        $this->assertSame([$note], array_column($this->tree()['notes'], 'id'));
        $this->assertFolderBinned($folder);
    }

    public function testOlderBinnedNoteStaysBinnedWhenItsFolderIsRestored(): void
    {
        $folder = $this->insertFolder('F');
        $older = $this->insertNote('Older', $folder);
        $this->deleteNote($older);
        $this->insertNote('Newer', $folder);
        $this->deleteFolder($folder);

        $response = $this->restore('folder', $folder);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['restored' => ['folders' => 1, 'notes' => 1]], $response->decoded());
        $this->assertNotNull($this->noteRow($older)['deleted_at'], 'the older note keeps its own deleted_at');
        $this->assertSame([$older], $this->binIds('notes'), 'and is listed as its own entry, now that its folder is alive');

        $back = $this->restore('note', $older);
        $this->assertSame(200, $back->status(), $back->body());
        $this->assertSame($folder, $this->noteRow($older)['folder_id'], 'it goes back to its alive folder');
    }

    public function testRestoreFolderBeyondDepthLimitFallsBackToTopLevel(): void
    {
        $parent = $this->insertFolder('P');
        $x = $this->insertFolder('X', $parent);
        $y = $this->insertFolder('Y', $x);
        $z = $this->insertFolder('Z', $y);
        $w = $this->insertFolder('W', $z);
        $this->deleteFolder($x);
        $chain = $this->buildChain(60);
        $this->assertSame(200, $this->move([$this->item('folder', $parent)], end($chain))->status(), 'control: P goes to depth 61');

        $response = $this->restore('folder', $x);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['restored' => ['folders' => 4, 'notes' => 0]], $response->decoded());
        $this->assertNull($this->folderRow($x)['parent_id'], 'restoring under P would reach depth 65: top level instead');
        $this->assertSame($x, $this->folderRow($y)['parent_id']);
        $this->assertFolderAlive($w);
    }

    // ---------- Refusals ----------

    public function testRestoringAnAliveItemIsNotFound(): void
    {
        $folder = $this->insertFolder('F');
        $note = $this->insertNote('N');

        $this->assertJsonError($this->restore('note', $note), 404, 'not found');
        $this->assertJsonError($this->restore('folder', $folder), 404, 'not found');
        $this->assertNoteAlive($note);
        $this->assertFolderAlive($folder);
    }

    public function testRestoringTwiceIsNotFoundTheSecondTime(): void
    {
        $note = $this->insertNote('N');
        $this->deleteNote($note);
        $this->assertSame(200, $this->restore('note', $note)->status());

        $this->assertJsonError($this->restore('note', $note), 404, 'not found');
        $this->assertNoteAlive($note);
    }

    public function testRestoringAnInnerBinnedItemIsNotFound(): void
    {
        $folder = $this->insertFolder('F');
        $sub = $this->insertFolder('Sub', $folder);
        $inner = $this->insertNote('Inner', $sub);
        $this->deleteFolder($folder);
        $this->assertSame([$folder], $this->binIds('folders'), 'positive control');

        $this->assertJsonError($this->restore('note', $inner), 404, 'not found');
        $this->assertJsonError($this->restore('folder', $sub), 404, 'not found');
        $this->assertNotNull($this->noteRow($inner)['deleted_at']);
        $this->assertNotNull($this->folderRow($sub)['deleted_at']);
    }

    public function testUnknownAndForeignItemsAreNotFound(): void
    {
        $control = $this->insertNote('Control');
        $this->deleteNote($control);
        $this->assertSame(200, $this->restore('note', $control)->status(), 'positive control');
        $theirs = $this->insertNote('Theirs', null, $this->bobId);
        $this->loginAs('bob');
        $this->assertSame(204, $this->api('DELETE', "/api/notes/$theirs/", null, 'bob')->status());

        $this->assertJsonError($this->restore('note', $this->uuid4()), 404, 'not found');
        $this->assertJsonError($this->restore('note', $theirs), 404, 'not found');
        $this->assertJsonError($this->restore('folder', $this->uuid4()), 404, 'not found');
        $this->assertNotNull($this->noteRow($theirs)['deleted_at'], 'bob\'s item must stay binned');
    }

    public function testValidationRunsBeforeNotFoundAndChangesNothing(): void
    {
        $note = $this->insertNote('N');
        $this->deleteNote($note);
        $bodies = [
            [],
            ['type' => 'note'],
            ['id' => $note],
            ['type' => 'bogus', 'id' => $note],
            ['type' => 'Note', 'id' => $note],
            ['type' => 'note', 'id' => 'nope'],
            ['type' => 'folder', 'id' => 'nope'],
            ['type' => 'note', 'id' => 5],
            ['type' => 'note', 'id' => null],
        ];
        foreach ($bodies as $body) {
            $response = $this->api('POST', self::RESTORE_URL, $body);
            $this->assertSame(400, $response->status(), json_encode($body) . ' => ' . $response->body());
        }
        $this->assertSame(400, $this->rawApi('POST', self::RESTORE_URL, '{not json', 'alice', $this->csrfOf('alice'))->status());
        $this->assertSame(400, $this->rawApi('POST', self::RESTORE_URL, '[1, 2]', 'alice', $this->csrfOf('alice'))->status());
        $this->assertNotNull($this->noteRow($note)['deleted_at']);
    }

    public function testRestoreRejectsOtherMethodsAfterAuth(): void
    {
        $response = $this->api('GET', self::RESTORE_URL);

        $this->assertJsonError($response, 405, 'method not allowed');
        $this->assertSame('POST', $response->header('Allow'));
        $this->assertSame(401, $this->api('GET', self::RESTORE_URL, null, null)->status());
    }

    public function testRestoreRequiresLogin(): void
    {
        $note = $this->insertNote('N');
        $this->deleteNote($note);

        $response = $this->api('POST', self::RESTORE_URL, ['type' => 'note', 'id' => $note], null);

        $this->assertJsonError($response, 401, 'authentication required');
        $this->assertNotNull($this->noteRow($note)['deleted_at']);
    }

    public function testRestoreEnforcesCsrf(): void
    {
        $note = $this->insertNote('N');
        $this->deleteNote($note);
        $body = (string) json_encode(['type' => 'note', 'id' => $note]);

        $response = $this->rawApi('POST', self::RESTORE_URL, $body, 'alice', null);

        $this->assertJsonError($response, 403, 'CSRF verification failed');
        $this->assertNotNull($this->noteRow($note)['deleted_at']);
    }
}
