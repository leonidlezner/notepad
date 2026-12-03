<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\UserRepository;
use Notebook\Uuid;

/** Deleting a user whose folder chain is deeper than MySQL's 15-level cascade limit. */
final class UserRepositoryDeepDeleteTest extends DatabaseTestCase
{
    private function repo(): UserRepository
    {
        return new UserRepository($this->pdo);
    }

    /**
     * Inserts a chain of $length folders for $owner, with a note at the top, middle and deepest level.
     * @return list<string> folder ids, top first
     */
    private function chainWithNotes(int $owner, int $length): array
    {
        $ids = [];
        $parent = null;
        for ($i = 0; $i < $length; $i++) {
            $id = Uuid::v4();
            $this->pdo->prepare('INSERT INTO folders (id, owner_id, parent_id, name) VALUES (?, ?, ?, ?)')
                ->execute([$id, $owner, $parent, "Level$i"]);
            $ids[] = $id;
            $parent = $id;
        }
        foreach ([0, intdiv($length, 2), $length - 1] as $level) {
            $this->pdo->prepare('INSERT INTO notes (id, owner_id, folder_id, title, body) VALUES (?, ?, ?, ?, ?)')
                ->execute([Uuid::v4(), $owner, $ids[$level], "Note$level", '']);
        }
        return $ids;
    }

    private function countWhere(string $table, string $column, int $owner): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM $table WHERE $column = ?");
        $stmt->execute([$owner]);
        return (int) $stmt->fetchColumn();
    }

    private function addSession(int $user): void
    {
        $this->pdo->prepare('INSERT INTO sessions (id, user_id, csrf_token) VALUES (?, ?, ?)')
            ->execute([hash('sha256', Uuid::v4()), $user, bin2hex(random_bytes(32))]);
    }

    public function testDeleteUserWithFortyDeepChainRemovesAllTheirData(): void
    {
        $alice = $this->repo()->create('alice', 'secret-pass')['id'];
        $bob = $this->repo()->create('bob', 'secret-pass')['id'];
        $this->chainWithNotes($alice, 40);
        $this->chainWithNotes($bob, 3);
        $this->addSession($alice);
        $this->addSession($bob);

        $this->repo()->delete($alice);

        $this->assertNull($this->repo()->find($alice));
        $this->assertSame(0, $this->countWhere('folders', 'owner_id', $alice));
        $this->assertSame(0, $this->countWhere('notes', 'owner_id', $alice));
        $this->assertSame(0, $this->countWhere('sessions', 'user_id', $alice));
        $this->assertNotNull($this->repo()->find($bob));
        $this->assertSame(3, $this->countWhere('folders', 'owner_id', $bob));
        $this->assertSame(3, $this->countWhere('notes', 'owner_id', $bob));
        $this->assertSame(1, $this->countWhere('sessions', 'user_id', $bob));
    }

    public function testDeleteUserWithSixtyFourDeepChainRemovesAllTheirData(): void
    {
        $alice = $this->repo()->create('alice', 'secret-pass')['id'];
        $bob = $this->repo()->create('bob', 'secret-pass')['id'];
        $this->chainWithNotes($alice, 64);
        $this->chainWithNotes($bob, 2);

        $this->repo()->delete($alice);

        $this->assertNull($this->repo()->find($alice));
        $this->assertSame(0, $this->countWhere('folders', 'owner_id', $alice));
        $this->assertSame(0, $this->countWhere('notes', 'owner_id', $alice));
        $this->assertSame(2, $this->countWhere('folders', 'owner_id', $bob));
        $this->assertSame(3, $this->countWhere('notes', 'owner_id', $bob));
    }
}
