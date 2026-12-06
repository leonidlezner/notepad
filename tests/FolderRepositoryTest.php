<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\FolderRepository;
use Notebook\Uuid;
use Notebook\UserRepository;

/** Owner-scoped folder queries and writes, including chunking over 500 ids. */
final class FolderRepositoryTest extends DatabaseTestCase
{
    private function repo(): FolderRepository
    {
        return new FolderRepository($this->pdo);
    }

    private function user(string $name): int
    {
        return (new UserRepository($this->pdo))->create($name, 'secret-pass')['id'];
    }

    private function folder(int $owner, ?string $parent, string $name, string $createdAt = '2026-01-01 00:00:00.000000'): string
    {
        $id = Uuid::v4();
        $this->pdo->prepare('INSERT INTO folders (id, owner_id, parent_id, name, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $owner, $parent, $name, $createdAt]);
        return $id;
    }

    private function note(int $owner, ?string $folder): string
    {
        $id = Uuid::v4();
        $this->pdo->prepare('INSERT INTO notes (id, owner_id, folder_id, title, body) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $owner, $folder, 'T', '']);
        return $id;
    }

    private function folderExists(string $id): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM folders WHERE id = ?');
        $stmt->execute([$id]);
        return (int) $stmt->fetchColumn() === 1;
    }

    private function parentOf(string $id): ?string
    {
        $stmt = $this->pdo->prepare('SELECT parent_id FROM folders WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetchColumn() ?: null;
    }

    public function testAllReturnsOnlyOwnersFoldersOrderedByNameThenCreatedAt(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $zeta = $this->folder($alice, null, 'Zeta');
        $beta2 = $this->folder($alice, null, 'Beta', '2026-01-02 00:00:00.000000');
        $beta1 = $this->folder($alice, null, 'Beta', '2026-01-01 00:00:00.000000');
        $this->folder($bob, null, 'Alpha');

        $rows = $this->repo()->all($alice);

        $this->assertSame([$beta1, $beta2, $zeta], array_column($rows, 'id'));
        $this->assertEqualsCanonicalizing(['id', 'parent_id', 'name'], array_keys($rows[0]));
        $this->assertSame('Beta', $rows[0]['name']);
    }

    public function testAllReturnsParentIdAndNameKeys(): void
    {
        $alice = $this->user('alice');
        $top = $this->folder($alice, null, 'Top');
        $child = $this->folder($alice, $top, 'Child');

        $rows = $this->repo()->all($alice);

        $byId = array_column($rows, null, 'id');
        $this->assertNull($byId[$top]['parent_id']);
        $this->assertSame($top, $byId[$child]['parent_id']);
        $this->assertSame('Child', $byId[$child]['name']);
    }

    public function testFindReturnsOwnFolder(): void
    {
        $alice = $this->user('alice');
        $id = $this->folder($alice, null, 'Docs');

        $row = $this->repo()->find($alice, $id);

        $this->assertSame($id, $row['id']);
        $this->assertNull($row['parent_id']);
        $this->assertSame('Docs', $row['name']);
    }

    public function testFindReturnsNullForOtherOwnersFolderAndMissingId(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $bobsFolder = $this->folder($bob, null, 'Bob');

        $this->assertNull($this->repo()->find($alice, $bobsFolder));
        $this->assertNull($this->repo()->find($alice, Uuid::v4()));
    }

    public function testCreateReturnsNewLowercaseUuidV4AndStoresRow(): void
    {
        $alice = $this->user('alice');
        $parent = $this->folder($alice, null, 'Parent');

        $id = $this->repo()->create($alice, $parent, 'Child');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id);
        $this->assertSame($parent, $this->parentOf($id));
        $this->assertSame('Child', $this->repo()->find($alice, $id)['name']);
    }

    public function testCreateAtTopLevelAllowsNullParent(): void
    {
        $alice = $this->user('alice');

        $id = $this->repo()->create($alice, null, 'Root');

        $this->assertNull($this->parentOf($id));
    }

    public function testCreateReturnsDifferentIds(): void
    {
        $alice = $this->user('alice');

        $this->assertNotSame($this->repo()->create($alice, null, 'A'), $this->repo()->create($alice, null, 'A'));
    }

    public function testRenameChangesName(): void
    {
        $alice = $this->user('alice');
        $id = $this->folder($alice, null, 'Old');

        $this->assertTrue($this->repo()->rename($alice, $id, 'New'));

        $this->assertSame('New', $this->repo()->find($alice, $id)['name']);
    }

    public function testRenameToTheSameNameReturnsTrue(): void
    {
        $alice = $this->user('alice');
        $id = $this->folder($alice, null, 'Same');

        $this->assertTrue($this->repo()->rename($alice, $id, 'Same'));
    }

    public function testRenameOfAnotherUsersFolderChangesNothingAndReturnsFalse(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $id = $this->folder($alice, null, 'Alices');

        $this->assertFalse($this->repo()->rename($bob, $id, 'Hacked'));

        $this->assertSame('Alices', $this->pdo->query("SELECT name FROM folders WHERE id = '$id'")->fetchColumn());
    }

    public function testRenameOfBinnedFolderChangesNothingAndReturnsFalse(): void
    {
        $alice = $this->user('alice');
        $id = $this->folder($alice, null, 'Binned');
        $this->pdo->prepare('UPDATE folders SET deleted_at = NOW(6) WHERE id = ?')->execute([$id]);

        $this->assertFalse($this->repo()->rename($alice, $id, 'Renamed'));

        $this->assertSame('Binned', $this->repo()->findBinned($alice, $id)['name']);
    }

    public function testSetParentMovesOnlyOwnersFolders(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $target = $this->folder($alice, null, 'Target');
        $a = $this->folder($alice, null, 'A');
        $b = $this->folder($alice, null, 'B');
        $bobsFolder = $this->folder($bob, null, 'BobF');

        $this->repo()->setParent($alice, [$a, $b, $bobsFolder], $target);

        $this->assertSame($target, $this->parentOf($a));
        $this->assertSame($target, $this->parentOf($b));
        $this->assertNull($this->parentOf($bobsFolder));
    }

    public function testSetParentToNullMovesToTopLevel(): void
    {
        $alice = $this->user('alice');
        $parent = $this->folder($alice, null, 'Parent');
        $child = $this->folder($alice, $parent, 'Child');

        $this->repo()->setParent($alice, [$child], null);

        $this->assertNull($this->parentOf($child));
    }

    public function testSetParentWithEmptyArrayIsNoOp(): void
    {
        $alice = $this->user('alice');
        $parent = $this->folder($alice, null, 'Parent');
        $child = $this->folder($alice, $parent, 'Child');

        $this->repo()->setParent($alice, [], null);

        $this->assertSame($parent, $this->parentOf($child));
    }

    public function testSetParentChunksMoreThan500Ids(): void
    {
        $alice = $this->user('alice');
        $target = $this->folder($alice, null, 'Target');
        $ids = [];
        for ($i = 0; $i < 600; $i++) {
            $ids[] = $this->folder($alice, null, "F$i");
        }

        $this->repo()->setParent($alice, $ids, $target);

        $moved = (int) $this->pdo->query("SELECT COUNT(*) FROM folders WHERE parent_id = '$target'")->fetchColumn();
        $this->assertSame(600, $moved);
    }

    public function testDeleteBinsFoldersSubfoldersAndNotesWithOneTimestamp(): void
    {
        $alice = $this->user('alice');
        $top = $this->folder($alice, null, 'Top');
        $sub = $this->folder($alice, $top, 'Sub');
        $note = $this->note($alice, $sub);
        $keep = $this->folder($alice, null, 'Keep');

        $this->repo()->delete($alice, [$top]);

        $stamps = [$this->deletedAt('folders', $top), $this->deletedAt('folders', $sub), $this->deletedAt('notes', $note)];
        foreach ($stamps as $stamp) {
            $this->assertNotNull($stamp);
        }
        $this->assertCount(1, array_unique($stamps), 'the subtree shares one deleted_at');
        $this->assertTrue($this->folderExists($top), 'soft delete keeps the row');
        $this->assertNull($this->deletedAt('folders', $keep));
    }

    private function deletedAt(string $table, string $id): ?string
    {
        $stmt = $this->pdo->prepare("SELECT deleted_at FROM $table WHERE id = ?");
        $stmt->execute([$id]);
        $value = $stmt->fetchColumn();
        return $value === false || $value === null ? null : (string) $value;
    }

    public function testDeleteIsOwnerScoped(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $bobsFolder = $this->folder($bob, null, 'BobF');

        $this->repo()->delete($alice, [$bobsFolder]);

        $this->assertTrue($this->folderExists($bobsFolder));
        $this->assertNull($this->deletedAt('folders', $bobsFolder));
    }

    public function testDeleteChunksMoreThan500Ids(): void
    {
        $alice = $this->user('alice');
        $ids = [];
        for ($i = 0; $i < 600; $i++) {
            $ids[] = $this->folder($alice, null, "F$i");
        }

        $this->repo()->delete($alice, $ids);

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM folders WHERE deleted_at IS NULL')->fetchColumn());
        $this->assertSame(600, (int) $this->pdo->query('SELECT COUNT(*) FROM folders WHERE deleted_at IS NOT NULL')->fetchColumn());
    }

    public function testDeleteWithEmptyArrayIsNoOp(): void
    {
        $alice = $this->user('alice');
        $id = $this->folder($alice, null, 'Stay');

        $this->repo()->delete($alice, []);

        $this->assertTrue($this->folderExists($id));
    }

    public function testParentsReturnsIdToParentMapForOwnerOnly(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $top = $this->folder($alice, null, 'Top');
        $child = $this->folder($alice, $top, 'Child');
        $bobsFolder = $this->folder($bob, null, 'BobF');

        $parents = $this->repo()->parents($alice);

        $this->assertEquals([$top => null, $child => $top], $parents);
        $this->assertArrayNotHasKey($bobsFolder, $parents);
    }
}
