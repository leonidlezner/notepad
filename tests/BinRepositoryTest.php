<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\FolderRepository;
use Notebook\NoteRepository;
use Notebook\Uuid;
use Notebook\UserRepository;

/**
 * Binned rows (deleted_at set) are invisible to every owner-scoped read query, and the parents map
 * that FolderGraph works on never refers to a parent it does not contain.
 */
final class BinRepositoryTest extends DatabaseTestCase
{
    private const BINNED_AT = '2026-01-01 00:00:00.000000';

    private function user(string $name): int
    {
        return (new UserRepository($this->pdo))->create($name, 'secret-pass')['id'];
    }

    private function folder(int $owner, ?string $parent, string $name, ?string $deletedAt = null): string
    {
        $id = Uuid::v4();
        $this->pdo->prepare('INSERT INTO folders (id, owner_id, parent_id, name, deleted_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $owner, $parent, $name, $deletedAt]);
        return $id;
    }

    private function note(int $owner, ?string $folder, string $title, ?string $deletedAt = null): string
    {
        $id = Uuid::v4();
        $this->pdo->prepare('INSERT INTO notes (id, owner_id, folder_id, title, body, deleted_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$id, $owner, $folder, $title, '', $deletedAt]);
        return $id;
    }

    public function testFolderQueriesIgnoreBinnedFolders(): void
    {
        $alice = $this->user('alice');
        $alive = $this->folder($alice, null, 'Alive');
        $binned = $this->folder($alice, null, 'Binned', self::BINNED_AT);
        $repo = new FolderRepository($this->pdo);
        $this->assertSame([$alive], array_column($repo->all($alice), 'id'), 'control: the alive folder is listed');

        $this->assertSame([$alive], array_column($repo->all($alice), 'id'));
        $this->assertNull($repo->find($alice, $binned));
        $this->assertNotNull($repo->find($alice, $alive));
        $this->assertSame([$alive => null], $repo->parents($alice));
    }

    public function testParentsOnlyRefersToFoldersItContains(): void
    {
        $alice = $this->user('alice');
        $top = $this->folder($alice, null, 'Top');
        $child = $this->folder($alice, $top, 'Child');
        $binnedParent = $this->folder($alice, null, 'BinnedParent', self::BINNED_AT);
        $this->folder($alice, $binnedParent, 'BinnedChild', self::BINNED_AT);
        $aliveUnderTop = $this->folder($alice, $child, 'Grand');

        $parents = (new FolderRepository($this->pdo))->parents($alice);

        $this->assertEquals([$top => null, $child => $top, $aliveUnderTop => $child], $parents);
        foreach ($parents as $parent) {
            if ($parent !== null) {
                $this->assertArrayHasKey($parent, $parents, 'a parent id must be a key of the map');
            }
        }
    }

    public function testNoteQueriesIgnoreBinnedNotes(): void
    {
        $alice = $this->user('alice');
        $folder = $this->folder($alice, null, 'F');
        $alive = $this->note($alice, $folder, 'Alive');
        $binned = $this->note($alice, $folder, 'Binned', self::BINNED_AT);
        $repo = new NoteRepository($this->pdo);
        $this->assertSame([$alive], array_column($repo->all($alice), 'id'), 'control: the alive note is listed');

        $this->assertSame([$alive], array_column($repo->all($alice), 'id'));
        $this->assertNull($repo->find($alice, $binned));
        $this->assertSame([$alive => $folder], $repo->byIds($alice, [$alive, $binned]));
        $this->assertSame(1, $repo->countInFolders($alice, [$folder]));
    }

    public function testCountInFoldersIgnoresBinnedNotesOfAliveFolder(): void
    {
        $alice = $this->user('alice');
        $folder = $this->folder($alice, null, 'F');
        $this->note($alice, $folder, 'A');
        $this->note($alice, $folder, 'B', self::BINNED_AT);
        $this->note($alice, $folder, 'C', self::BINNED_AT);

        $this->assertSame(1, (new NoteRepository($this->pdo))->countInFolders($alice, [$folder]));
    }
}
