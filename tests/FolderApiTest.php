<?php

declare(strict_types=1);

namespace Notebook\Tests;

final class FolderApiTest extends ApiTestCase
{
    public function testCreateFolderAtRootAndNested(): void
    {
        $response = $this->api('POST', '/api/folders/', ['name' => 'A']);
        $this->assertSame(201, $response->status());
        $parentId = $response->decoded()['id'];

        $response = $this->api('POST', '/api/folders/', ['name' => 'B', 'parent' => $parentId]);
        $this->assertSame(201, $response->status());
        $childId = $response->decoded()['id'];

        $child = $this->folderRow($childId);
        $this->assertSame($parentId, $child['parent_id']);
        $this->assertSame('B', $child['name']);
        $this->assertSame($this->aliceId, (int) $child['owner_id']);
        $this->assertNull($this->folderRow($parentId)['parent_id']);
    }

    public function testCreatedFolderIdIsLowercaseUuidV4(): void
    {
        $response = $this->api('POST', '/api/folders/', ['name' => 'A']);

        $this->assertSame(201, $response->status());
        $this->assertMatchesRegularExpression(self::UUID_V4, (string) $response->decoded()['id']);
    }

    public function testRenameFolder(): void
    {
        $folder = $this->insertFolder('Old');

        $response = $this->api('PATCH', "/api/folders/$folder/", ['name' => 'New']);

        $this->assertSame(200, $response->status());
        $this->assertSame('New', $this->folderRow($folder)['name']);
    }

    public function testFolderDetailReportsContentsCount(): void
    {
        $root = $this->insertFolder('Root');
        $child = $this->insertFolder('Child', $root);
        $this->insertNote('A', $root);
        $this->insertNote('B', $child);

        $response = $this->api('GET', "/api/folders/$root/");

        $this->assertSame(200, $response->status());
        $data = $response->decoded();
        $this->assertSame($root, $data['id']);
        $this->assertSame('Root', $data['name']);
        $this->assertSame(1, $data['folder_count']);
        $this->assertSame(2, $data['note_count']);
    }

    public function testFolderDetailDoesNotHangOnExistingCycle(): void
    {
        $a = $this->insertFolder('A');
        $b = $this->insertFolder('B', $a);
        $this->pdo->prepare('UPDATE folders SET parent_id = ? WHERE id = ?')->execute([$b, $a]);

        $response = $this->api('GET', "/api/folders/$a/");

        $this->assertSame(200, $response->status());
        $this->assertSame(1, $response->decoded()['folder_count']);
    }

    public function testFolderCountsIgnoreOtherOwnersItems(): void
    {
        $a = $this->insertFolder('A');
        $this->insertFolder('X', $a, $this->bobId);
        $this->insertNote('Theirs', $a, $this->bobId);

        $response = $this->api('GET', "/api/folders/$a/");
        $this->assertSame(200, $response->status());
        $data = $response->decoded();

        $this->assertSame(0, $data['folder_count']);
        $this->assertSame(0, $data['note_count']);
    }

    public function testDeleteFolderCascades(): void
    {
        $root = $this->insertFolder('Root');
        $child = $this->insertFolder('Child', $root);
        $note = $this->insertNote('N', $child);

        $response = $this->api('DELETE', "/api/folders/$root/");

        $this->assertSame(204, $response->status());
        $this->assertSame('', $response->body());
        $this->assertFolderBinned($root);
        $this->assertFolderBinned($child);
        $this->assertNoteBinned($note);
        $this->assertSame(0, $this->liveFolderCount());
        $this->assertSame(0, $this->liveNoteCount());
    }

    public function testFoldersCollectionRejectsGetWithMethodNotAllowed(): void
    {
        $response = $this->api('GET', '/api/folders/');

        $this->assertJsonError($response, 405, 'method not allowed');
        $this->assertSame('POST', $response->header('Allow'));
    }

    public function testFolderDetailRejectsPutWithMethodNotAllowed(): void
    {
        $folder = $this->insertFolder('F');

        $response = $this->api('PUT', "/api/folders/$folder/", ['name' => 'X']);

        $this->assertJsonError($response, 405, 'method not allowed');
        $allowed = array_map('trim', explode(',', (string) $response->header('Allow')));
        sort($allowed);
        $this->assertSame(['DELETE', 'GET', 'PATCH'], $allowed);
        $this->assertSame('F', $this->folderRow($folder)['name']);
    }

    public function testRenameDeepFolderStillWorks(): void
    {
        $chain = $this->insertFolderChain(64);
        $deepest = end($chain);

        $response = $this->api('PATCH', "/api/folders/$deepest/", ['name' => 'Renamed']);

        $this->assertSame(200, $response->status());
        $this->assertSame('Renamed', $this->folderRow($deepest)['name']);
    }

    public function testCreateFolderAtDepth64IsAccepted(): void
    {
        $chain = $this->insertFolderChain(63); // deepest folder has depth 63

        $response = $this->api('POST', '/api/folders/', ['name' => 'Deep', 'parent' => end($chain)]);

        $this->assertSame(201, $response->status());
    }

    public function testCreateFolderAtDepth65IsRejected(): void
    {
        $chain = $this->insertFolderChain(64); // deepest folder has depth 64
        $before = $this->folderCount();

        $response = $this->api('POST', '/api/folders/', ['name' => 'TooDeep', 'parent' => end($chain)]);

        $this->assertSame(400, $response->status());
        $this->assertSame($before, $this->folderCount());
        $this->assertFalse((bool) $this->pdo->query("SELECT 1 FROM folders WHERE name = 'TooDeep'")->fetchColumn());
    }

    public function testCreatingNestedChainViaApiStopsAtDepth64(): void
    {
        $parent = null;
        for ($depth = 1; $depth <= 64; $depth++) {
            $body = ['name' => "Level$depth"] + ($parent === null ? [] : ['parent' => $parent]);
            $response = $this->api('POST', '/api/folders/', $body);
            $this->assertSame(201, $response->status(), "depth $depth");
            $parent = $response->decoded()['id'];
        }

        $response = $this->api('POST', '/api/folders/', ['name' => 'Level65', 'parent' => $parent]);

        $this->assertSame(400, $response->status());
        $this->assertSame(64, $this->folderCount());
    }
}
