<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\NoteRepository;
use Notebook\Uuid;
use Notebook\UserRepository;

/** Owner-scoped note queries and writes, including chunking over 500 ids. */
final class NoteRepositoryTest extends DatabaseTestCase
{
    private const OLD = '2026-01-01 00:00:00.000000';

    private function repo(): NoteRepository
    {
        return new NoteRepository($this->pdo);
    }

    private function user(string $name): int
    {
        return (new UserRepository($this->pdo))->create($name, 'secret-pass')['id'];
    }

    private function folder(int $owner, string $name): string
    {
        $id = Uuid::v4();
        $this->pdo->prepare('INSERT INTO folders (id, owner_id, parent_id, name) VALUES (?, ?, NULL, ?)')
            ->execute([$id, $owner, $name]);
        return $id;
    }

    private function note(int $owner, ?string $folder, string $title = 'T', string $createdAt = self::OLD, string $body = ''): string
    {
        $id = Uuid::v4();
        $this->pdo->prepare(
            'INSERT INTO notes (id, owner_id, folder_id, title, body, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$id, $owner, $folder, $title, $body, $createdAt, self::OLD]);
        return $id;
    }

    private function row(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM notes WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function testAllReturnsOnlyOwnersNotesOrderedByTitleThenCreatedAt(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $zeta = $this->note($alice, null, 'Zeta');
        $beta2 = $this->note($alice, null, 'Beta', '2026-01-02 00:00:00.000000');
        $beta1 = $this->note($alice, null, 'Beta', '2026-01-01 00:00:00.000000');
        $this->note($bob, null, 'Alpha');

        $rows = $this->repo()->all($alice);

        $this->assertSame([$beta1, $beta2, $zeta], array_column($rows, 'id'));
        $this->assertEqualsCanonicalizing(['id', 'folder_id', 'title', 'type'], array_keys($rows[0]));
    }

    public function testFindReturnsOwnNoteWithAllFields(): void
    {
        $alice = $this->user('alice');
        $folder = $this->folder($alice, 'F');
        $id = $this->note($alice, $folder, 'Title', self::OLD, 'Body text');

        $row = $this->repo()->find($alice, $id);

        $this->assertSame($id, $row['id']);
        $this->assertSame($folder, $row['folder_id']);
        $this->assertSame('Title', $row['title']);
        $this->assertSame('Body text', $row['body']);
        $this->assertArrayHasKey('updated_at', $row);
    }

    public function testFindReturnsNullForOtherOwnersNoteAndMissingId(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $bobsNote = $this->note($bob, null);

        $this->assertNull($this->repo()->find($alice, $bobsNote));
        $this->assertNull($this->repo()->find($alice, Uuid::v4()));
    }

    public function testByIdsReturnsOwnersFoundNotesAsIdToFolder(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $folder = $this->folder($alice, 'F');
        $inFolder = $this->note($alice, $folder);
        $atRoot = $this->note($alice, null);
        $bobsNote = $this->note($bob, null);

        $found = $this->repo()->byIds($alice, [$inFolder, $atRoot, $bobsNote, Uuid::v4()]);

        $this->assertEquals([$inFolder => $folder, $atRoot => null], $found);
    }

    public function testByIdsWithEmptyArrayReturnsEmpty(): void
    {
        $alice = $this->user('alice');

        $this->assertSame([], $this->repo()->byIds($alice, []));
    }

    public function testByIdsChunksMoreThan500Ids(): void
    {
        $alice = $this->user('alice');
        $ids = [];
        for ($i = 0; $i < 600; $i++) {
            $ids[] = $this->note($alice, null, "N$i");
        }

        $found = $this->repo()->byIds($alice, $ids);

        $this->assertCount(600, $found);
    }

    public function testCreateReturnsNewUuidAndStoresUntitledEmptyNote(): void
    {
        $alice = $this->user('alice');
        $folder = $this->folder($alice, 'F');

        $id = $this->repo()->create($alice, $folder);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id);
        $row = $this->repo()->find($alice, $id);
        $this->assertSame('Untitled', $row['title']);
        $this->assertSame('', $row['body']);
        $this->assertSame($folder, $row['folder_id']);
    }

    public function testCreateWithNullFolderIsAtRoot(): void
    {
        $alice = $this->user('alice');

        $id = $this->repo()->create($alice, null);

        $this->assertNull($this->repo()->find($alice, $id)['folder_id']);
    }

    public function testSaveUpdatesTitleAndBodyAndMovesUpdatedAtForward(): void
    {
        $alice = $this->user('alice');
        $id = $this->note($alice, null, 'Old', self::OLD, 'old body');
        $before = $this->repo()->find($alice, $id)['updated_at'];

        $this->assertTrue($this->repo()->save($alice, $id, 'New', 'new body'));

        $after = $this->repo()->find($alice, $id);
        $this->assertSame('New', $after['title']);
        $this->assertSame('new body', $after['body']);
        $this->assertGreaterThan(0, strcmp($after['updated_at'], $before));
    }

    public function testSaveTwiceInQuickSuccessionStillMovesForward(): void
    {
        $alice = $this->user('alice');
        $id = $this->note($alice, null);
        $this->repo()->save($alice, $id, 'One', '');
        $first = $this->repo()->find($alice, $id)['updated_at'];

        $this->repo()->save($alice, $id, 'Two', '');

        $this->assertGreaterThan(0, strcmp($this->repo()->find($alice, $id)['updated_at'], $first));
    }

    public function testSaveOfAnotherUsersNoteChangesNothingAndReturnsFalse(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $id = $this->note($alice, null, 'Alices', self::OLD, 'alices body');
        $before = $this->row($id);

        $this->assertFalse($this->repo()->save($bob, $id, 'Hacked', 'hacked'));

        $this->assertSame($before, $this->row($id));
    }

    public function testSaveOfBinnedNoteChangesNothingAndReturnsFalse(): void
    {
        $alice = $this->user('alice');
        $id = $this->note($alice, null, 'Binned', self::OLD, 'binned body');
        $this->pdo->prepare('UPDATE notes SET deleted_at = NOW(6) WHERE id = ?')->execute([$id]);
        $before = $this->row($id);

        $this->assertFalse($this->repo()->save($alice, $id, 'Changed', 'changed'));

        $this->assertSame($before, $this->row($id));
        $this->assertSame(['Binned', 'binned body'], [$before['title'], $before['body']]);
    }

    public function testSaveOfOwnLiveNoteChangesItAndReturnsTrue(): void
    {
        $alice = $this->user('alice');
        $id = $this->note($alice, null, 'Old', self::OLD, 'old body');

        $this->assertTrue($this->repo()->save($alice, $id, 'New', 'new body'));

        $row = $this->row($id);
        $this->assertSame(['New', 'new body'], [$row['title'], $row['body']]);
        $this->assertGreaterThan(0, strcmp($row['updated_at'], self::OLD));
    }

    public function testSetFolderMovesOnlyOwnersNotesAndKeepsUpdatedAt(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $target = $this->folder($alice, 'Target');
        $mine = $this->note($alice, null);
        $bobsNote = $this->note($bob, null);

        $this->repo()->setFolder($alice, [$mine, $bobsNote], $target);

        $this->assertSame($target, $this->row($mine)['folder_id']);
        $this->assertNull($this->row($bobsNote)['folder_id']);
        $this->assertSame(self::OLD, $this->row($mine)['updated_at']);
    }

    public function testSetFolderToNullAndEmptyArray(): void
    {
        $alice = $this->user('alice');
        $folder = $this->folder($alice, 'F');
        $note = $this->note($alice, $folder);

        $this->repo()->setFolder($alice, [], null);
        $this->assertSame($folder, $this->row($note)['folder_id']);

        $this->repo()->setFolder($alice, [$note], null);
        $this->assertNull($this->row($note)['folder_id']);
    }

    public function testSetFolderChunksMoreThan500Ids(): void
    {
        $alice = $this->user('alice');
        $target = $this->folder($alice, 'Target');
        $ids = [];
        for ($i = 0; $i < 600; $i++) {
            $ids[] = $this->note($alice, null, "N$i");
        }

        $this->repo()->setFolder($alice, $ids, $target);

        $this->assertSame(600, (int) $this->pdo->query("SELECT COUNT(*) FROM notes WHERE folder_id = '$target'")->fetchColumn());
    }

    public function testDeleteBinsOwnersNotesOnly(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $mine = $this->note($alice, null);
        $bobsNote = $this->note($bob, null);

        $this->repo()->delete($alice, [$mine, $bobsNote]);

        $this->assertNotNull($this->row($mine));
        $this->assertNotNull($this->row($mine)['deleted_at']);
        $this->assertNull($this->row($bobsNote)['deleted_at']);
    }

    public function testDeleteChunksMoreThan500Ids(): void
    {
        $alice = $this->user('alice');
        $ids = [];
        for ($i = 0; $i < 600; $i++) {
            $ids[] = $this->note($alice, null, "N$i");
        }

        $this->repo()->delete($alice, $ids);

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM notes WHERE deleted_at IS NULL')->fetchColumn());
        $this->assertSame(600, (int) $this->pdo->query('SELECT COUNT(*) FROM notes WHERE deleted_at IS NOT NULL')->fetchColumn());
    }

    public function testCountInFoldersCountsDirectNotesOnlyForOwner(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $f1 = $this->folder($alice, 'F1');
        $f2 = $this->folder($alice, 'F2');
        $bobsFolder = $this->folder($bob, 'BF');
        $this->note($alice, $f1);
        $this->note($alice, $f1);
        $this->note($alice, $f2);
        $this->note($alice, null);
        $this->note($bob, $bobsFolder);

        $this->assertSame(3, $this->repo()->countInFolders($alice, [$f1, $f2]));
        $this->assertSame(2, $this->repo()->countInFolders($alice, [$f1]));
        $this->assertSame(0, $this->repo()->countInFolders($alice, [$bobsFolder]));
        $this->assertSame(0, $this->repo()->countInFolders($alice, []));
    }

    public function testCountInFoldersChunksMoreThan500Ids(): void
    {
        $alice = $this->user('alice');
        $folders = [];
        for ($i = 0; $i < 600; $i++) {
            $folders[] = $this->folder($alice, "F$i");
        }
        $this->note($alice, $folders[599]);
        $this->note($alice, $folders[0]);

        $this->assertSame(2, $this->repo()->countInFolders($alice, $folders));
    }
}
