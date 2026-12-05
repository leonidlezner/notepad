<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\UserRepository;

/**
 * Deleting a user removes binned rows too (foreign key cascade from users), and leaves other users' bins alone.
 */
final class BinUserDeleteTest extends DatabaseTestCase
{
    private function binnedFolder(int $owner, string $name): string
    {
        $id = \Notebook\Uuid::v4();
        $this->pdo->prepare('INSERT INTO folders (id, owner_id, parent_id, name, deleted_at) VALUES (?, ?, NULL, ?, NOW(6))')
            ->execute([$id, $owner, $name]);
        return $id;
    }

    private function binnedNote(int $owner, ?string $folder, string $title): string
    {
        $id = \Notebook\Uuid::v4();
        $this->pdo->prepare('INSERT INTO notes (id, owner_id, folder_id, title, body, deleted_at) VALUES (?, ?, ?, ?, ?, NOW(6))')
            ->execute([$id, $owner, $folder, $title, '']);
        return $id;
    }

    private function countWhere(string $table, int $owner): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM $table WHERE owner_id = ?");
        $stmt->execute([$owner]);
        return (int) $stmt->fetchColumn();
    }

    public function testDeletingAUserRemovesTheirBinnedRowsAndLeavesOthersBinsAlone(): void
    {
        $repo = new UserRepository($this->pdo);
        $alice = $repo->create('alice', 'secret-pass')['id'];
        $bob = $repo->create('bob', 'secret-pass')['id'];
        $folder = $this->binnedFolder($alice, 'Binned');
        $this->binnedNote($alice, $folder, 'Inner');
        $this->binnedNote($alice, null, 'Loose');
        $this->assertSame(1, $this->countWhere('folders', $alice), 'control: alice has a binned folder');
        $this->assertSame(2, $this->countWhere('notes', $alice), 'control: alice has two binned notes');
        $bobsFolder = $this->binnedFolder($bob, 'BobBinned');
        $bobsNote = $this->binnedNote($bob, $bobsFolder, 'BobInner');

        $repo->delete($alice);

        $this->assertSame(0, $this->countWhere('folders', $alice));
        $this->assertSame(0, $this->countWhere('notes', $alice));
        $this->assertSame(1, $this->countWhere('folders', $bob));
        $this->assertSame(1, $this->countWhere('notes', $bob));
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM notes WHERE id = ? AND deleted_at IS NOT NULL');
        $stmt->execute([$bobsNote]);
        $this->assertSame(1, (int) $stmt->fetchColumn(), 'bob\'s binned note must survive');
    }
}
