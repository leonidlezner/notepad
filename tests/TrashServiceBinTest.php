<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Database;
use Notebook\FolderRepository;
use Notebook\NotFound;
use Notebook\NoteRepository;
use Notebook\TrashService;
use Notebook\Uuid;
use Notebook\UserRepository;
use PDOException;

/**
 * TrashService::bin() (ADR 0010 soft delete, one bin operation for the three delete endpoints).
 *
 * Assumed constructor, as App::registerApi() builds it: new TrashService(FolderRepository $folders,
 * NoteRepository $notes, UserRepository $users, PDO $pdo). The PDO is the last argument, so the existing
 * three-argument wiring stays valid; it stamps the bin with Database::now($pdo).
 *
 * bin() takes the owner's lock, resolves the selection all or nothing (NotFound for any missing, foreign or
 * binned item) and bins everything with one timestamp. Returns the top-level selected items only.
 */
final class TrashServiceBinTest extends DatabaseTestCase
{
    private const BINNED_AT = '2026-01-01 00:00:00.000000';

    private function user(string $name): int
    {
        return (new UserRepository($this->pdo))->create($name, 'secret-pass')['id'];
    }

    private function service(): TrashService
    {
        return new TrashService(
            new FolderRepository($this->pdo),
            new NoteRepository($this->pdo),
            new UserRepository($this->pdo),
            $this->pdo,
        );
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

    private function liveFolderCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM folders WHERE deleted_at IS NULL')->fetchColumn();
    }

    private function liveNoteCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM notes WHERE deleted_at IS NULL')->fetchColumn();
    }

    private function foldersBinnedAt(?string $deletedAt): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM folders WHERE deleted_at = ?');
        $stmt->execute([$deletedAt]);
        return (int) $stmt->fetchColumn();
    }

    private function notesBinnedAt(?string $deletedAt): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM notes WHERE deleted_at = ?');
        $stmt->execute([$deletedAt]);
        return (int) $stmt->fetchColumn();
    }

    private function deletedAt(string $table, string $id): ?string
    {
        $stmt = $this->pdo->prepare("SELECT deleted_at FROM $table WHERE id = ?");
        $stmt->execute([$id]);
        $value = $stmt->fetchColumn();
        return $value === false || $value === null ? null : (string) $value;
    }

    /** Asserts bin() refuses the selection with NotFound and that nothing was binned. */
    private function assertRefusedAndNothingBinned(int $owner, array $folders, array $notes, string $message): void
    {
        $liveFolders = $this->liveFolderCount();
        $liveNotes = $this->liveNoteCount();
        try {
            $this->service()->bin($owner, $folders, $notes);
            $this->fail("$message: bin() must throw NotFound");
        } catch (NotFound) {
        }
        $this->assertSame($liveFolders, $this->liveFolderCount(), "$message: no folder may be binned");
        $this->assertSame($liveNotes, $this->liveNoteCount(), "$message: no note may be binned");
    }

    public function testBinsOneNoteAndCountsIt(): void
    {
        $alice = $this->user('alice');
        $note = $this->note($alice, null, 'One');

        $result = $this->service()->bin($alice, [], [$note]);

        $this->assertSame(['folders' => 0, 'notes' => 1], $result);
        $this->assertNotNull($this->deletedAt('notes', $note));
    }

    public function testBinsSeveralNotesAndCountsThem(): void
    {
        $alice = $this->user('alice');
        $a = $this->note($alice, null, 'A');
        $b = $this->note($alice, null, 'B');
        $kept = $this->note($alice, null, 'Kept');

        $result = $this->service()->bin($alice, [], [$a, $b]);

        $this->assertSame(['folders' => 0, 'notes' => 2], $result);
        $this->assertNotNull($this->deletedAt('notes', $a));
        $this->assertNotNull($this->deletedAt('notes', $b));
        $this->assertNull($this->deletedAt('notes', $kept));
    }

    public function testFolderWithSubfoldersAndNotesIsBinnedWithOneTimestamp(): void
    {
        $alice = $this->user('alice');
        $root = $this->folder($alice, null, 'Root');
        $child = $this->folder($alice, $root, 'Child');
        $grand = $this->folder($alice, $child, 'Grand');
        $rootNote = $this->note($alice, $root, 'R');
        $deepNote = $this->note($alice, $grand, 'D');
        $otherRoot = $this->folder($alice, null, 'Other');

        $result = $this->service()->bin($alice, [$root], []);

        $this->assertSame(['folders' => 1, 'notes' => 0], $result, 'counts are the top-level selected items');
        $stamps = [
            $this->deletedAt('folders', $root),
            $this->deletedAt('folders', $child),
            $this->deletedAt('folders', $grand),
            $this->deletedAt('notes', $rootNote),
            $this->deletedAt('notes', $deepNote),
        ];
        foreach ($stamps as $stamp) {
            $this->assertNotNull($stamp, 'everything under the selected folder must be binned');
        }
        $this->assertCount(1, array_unique($stamps), 'the whole subtree must share one deleted_at');
        $this->assertNull($this->deletedAt('folders', $otherRoot), 'a sibling folder stays alive');
        $this->assertSame(3, $this->foldersBinnedAt($stamps[0]), 'all three folders of the subtree carry the shared timestamp');
        $this->assertSame(2, $this->notesBinnedAt($stamps[0]), 'both notes of the subtree carry the shared timestamp');
    }

    public function testNoteInsideSelectedFolderIsNotCounted(): void
    {
        $alice = $this->user('alice');
        $folder = $this->folder($alice, null, 'F');
        $inside = $this->note($alice, $folder, 'Inside');

        $result = $this->service()->bin($alice, [$folder], [$inside]);

        $this->assertSame(['folders' => 1, 'notes' => 0], $result);
        $this->assertSame($this->deletedAt('folders', $folder), $this->deletedAt('notes', $inside), 'the note goes with the folder, same time');
    }

    public function testFolderAndNoteOutsideItAreBothCounted(): void
    {
        $alice = $this->user('alice');
        $folder = $this->folder($alice, null, 'F');
        $note = $this->note($alice, null, 'Loose');

        $result = $this->service()->bin($alice, [$folder], [$note]);

        $this->assertSame(['folders' => 1, 'notes' => 1], $result);
        $this->assertNotNull($this->deletedAt('folders', $folder));
        $this->assertNotNull($this->deletedAt('notes', $note));
    }

    public function testItemAlreadyInTheBinKeepsItsOwnTime(): void
    {
        $alice = $this->user('alice');
        $oldNote = $this->note($alice, null, 'Old', self::BINNED_AT);
        $live = $this->note($alice, null, 'Live');

        $result = $this->service()->bin($alice, [], [$live]);

        $this->assertSame(['folders' => 0, 'notes' => 1], $result);
        $this->assertSame(self::BINNED_AT, $this->deletedAt('notes', $oldNote), 'the earlier bin time must not be overwritten');
        $this->assertNotNull($this->deletedAt('notes', $live));
    }

    public function testRequestingAnAlreadyBinnedNoteIsNotFoundAndChangesNothing(): void
    {
        $alice = $this->user('alice');
        $binned = $this->note($alice, null, 'Binned', self::BINNED_AT);
        $live = $this->note($alice, null, 'Live');

        $this->assertRefusedAndNothingBinned($alice, [], [$binned, $live], 'binned note mixed with a live one');
        $this->assertSame(self::BINNED_AT, $this->deletedAt('notes', $binned));
    }

    public function testRequestingAnAlreadyBinnedFolderIsNotFoundAndKeepsItsTime(): void
    {
        $alice = $this->user('alice');
        $binned = $this->folder($alice, null, 'Binned', self::BINNED_AT);
        $live = $this->folder($alice, null, 'Live');

        $this->assertRefusedAndNothingBinned($alice, [$binned, $live], [], 'binned folder mixed with a live one');
        $this->assertSame(self::BINNED_AT, $this->deletedAt('folders', $binned));
    }

    public function testMissingForeignAndUnknownIdsAreNotFoundAndBinNothing(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $liveNote = $this->note($alice, null, 'Mine');
        $liveFolder = $this->folder($alice, null, 'MineFolder');
        $foreignNote = $this->note($bob, null, 'Bobs');
        $foreignFolder = $this->folder($bob, null, 'BobsFolder');
        $unknown = Uuid::v4();

        $this->assertRefusedAndNothingBinned($alice, [], [$liveNote, $unknown], 'unknown note id');
        $this->assertRefusedAndNothingBinned($alice, [], [$liveNote, $foreignNote], 'foreign note id');
        $this->assertRefusedAndNothingBinned($alice, [$liveFolder, $unknown], [], 'unknown folder id');
        $this->assertRefusedAndNothingBinned($alice, [$liveFolder, $foreignFolder], [$liveNote], 'foreign folder id mixed with valid items');
        $this->assertRefusedAndNothingBinned($alice, [$liveFolder], [$liveNote, $foreignNote, $unknown], 'several bad ids mixed with valid items');

        $this->assertNull($this->deletedAt('notes', $liveNote));
        $this->assertNull($this->deletedAt('folders', $liveFolder));
        $this->assertNull($this->deletedAt('notes', $foreignNote), "bob's note must not be touched by alice");
        $this->assertNull($this->deletedAt('folders', $foreignFolder), "bob's folder must not be touched by alice");
    }

    public function testEmptySelectionReturnsZerosAndChangesNothing(): void
    {
        $alice = $this->user('alice');
        $folder = $this->folder($alice, null, 'F');
        $note = $this->note($alice, $folder, 'N');

        $result = $this->service()->bin($alice, [], []);

        $this->assertSame(['folders' => 0, 'notes' => 0], $result);
        $this->assertNull($this->deletedAt('folders', $folder));
        $this->assertNull($this->deletedAt('notes', $note));
    }

    public function testBinTakesTheUsersLock(): void
    {
        $alice = $this->user('alice');
        $note = $this->note($alice, null, 'Waiting');
        $other = Database::connect($GLOBALS['NOTEBOOK_TEST_DB_CONFIG']);
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

        // Another connection holds alice's lock, as a concurrent folder or note operation would.
        $other->beginTransaction();
        try {
            $other->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$alice]);

            try {
                $this->service()->bin($alice, [], [$note]);
                $this->fail('bin() must wait for the user lock: it binned while another connection held it');
            } catch (PDOException $error) {
                $this->assertSame(1205, (int) ($error->errorInfo[1] ?? 0), 'expected a lock wait timeout');
            }
        } finally {
            if ($other->inTransaction()) {
                $other->rollBack();
            }
        }

        $this->assertFalse($this->pdo->inTransaction(), 'the failed bin must roll back its transaction');
        $this->assertNull($this->deletedAt('notes', $note), 'nothing may be binned while the lock was not granted');
    }
}
