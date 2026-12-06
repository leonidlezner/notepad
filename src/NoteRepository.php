<?php

declare(strict_types=1);

namespace Notebook;

use PDO;

/** Note queries. Every query is scoped to the owner. */
final class NoteRepository
{
    use ChunkedIds;

    public function __construct(private PDO $pdo)
    {
    }

    /** @return list<array<string, mixed>> summaries without bodies */
    public function all(int $owner): array
    {
        $stmt = $this->pdo->prepare('SELECT id, folder_id, title, type FROM notes WHERE owner_id = ? AND deleted_at IS NULL ORDER BY title, created_at');
        $stmt->execute([$owner]);
        return array_values($stmt->fetchAll());
    }

    /** @return array<string, mixed>|null */
    public function find(int $owner, string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, folder_id, title, type, body, updated_at FROM notes WHERE id = ? AND owner_id = ? AND deleted_at IS NULL');
        $stmt->execute([$id, $owner]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * The owner's notes among the given ids.
     *
     * @param list<string> $ids
     * @return array<string, ?string> id => folder id
     */
    public function byIds(int $owner, array $ids): array
    {
        $found = [];
        $this->inChunks($ids, function (string $marks, array $chunk) use ($owner, &$found): void {
            $stmt = $this->pdo->prepare("SELECT id, folder_id FROM notes WHERE owner_id = ? AND deleted_at IS NULL AND id IN ($marks)");
            $stmt->execute([$owner, ...$chunk]);
            foreach ($stmt->fetchAll() as $row) {
                $found[$row['id']] = $row['folder_id'];
            }
        });
        return $found;
    }

    public function create(int $owner, ?string $folderId, string $type = DocumentTypes::MARKDOWN): string
    {
        $id = Uuid::v4();
        $this->pdo->prepare("INSERT INTO notes (id, owner_id, folder_id, title, type, body, created_at, updated_at) VALUES (?, ?, ?, 'Untitled', ?, '', NOW(6), NOW(6))")
            ->execute([$id, $owner, $folderId, $type]);
        return $id;
    }

    /**
     * Like find(), but locks the row until the end of the transaction, so a conflict check and the update that follows
     * cannot interleave with another save.
     *
     * @return array<string, mixed>|null
     */
    public function findForUpdate(int $owner, string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, folder_id, title, type, body, updated_at FROM notes WHERE id = ? AND owner_id = ? AND deleted_at IS NULL FOR UPDATE');
        $stmt->execute([$id, $owner]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * Saves title and body and moves updated_at strictly forward, so a save is always visible to the conflict check.
     * Only the owner's live notes are saved; false means there was no such note.
     */
    public function save(int $owner, string $id, string $title, string $body): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE notes SET title = ?, body = ?, updated_at = GREATEST(NOW(6), updated_at + INTERVAL 1 MICROSECOND) '
            . 'WHERE id = ? AND owner_id = ? AND deleted_at IS NULL'
        );
        $stmt->execute([$title, $body, $id, $owner]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Moves notes without touching updated_at: a move is not an edit.
     *
     * @param list<string> $ids
     */
    public function setFolder(int $owner, array $ids, ?string $folderId): void
    {
        $this->inChunks($ids, fn (string $marks, array $chunk) => $this->pdo
            ->prepare("UPDATE notes SET folder_id = ? WHERE owner_id = ? AND id IN ($marks)")
            ->execute([$folderId, $owner, ...$chunk]));
    }

    /**
     * Moves notes to the bin.
     *
     * @param list<string> $ids
     */
    public function delete(int $owner, array $ids, ?string $at = null): void
    {
        $at ??= Database::now($this->pdo);
        $this->inChunks($ids, fn (string $marks, array $chunk) => $this->pdo
            ->prepare("UPDATE notes SET deleted_at = ? WHERE owner_id = ? AND deleted_at IS NULL AND id IN ($marks)")
            ->execute([$at, $owner, ...$chunk]));
    }

    /**
     * The binned notes that are top-level in the bin: no folder, or a folder that is alive or was binned at another
     * time. Most recently deleted first.
     *
     * @return list<array<string, mixed>>
     */
    public function binned(int $owner): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT n.id, n.folder_id, n.title, n.type, n.deleted_at FROM notes n LEFT JOIN folders f ON f.id = n.folder_id '
            . 'WHERE n.owner_id = ? AND n.deleted_at IS NOT NULL '
            . 'AND (f.id IS NULL OR f.deleted_at IS NULL OR f.deleted_at <> n.deleted_at) '
            . 'ORDER BY n.deleted_at DESC, n.title, n.created_at'
        );
        $stmt->execute([$owner]);
        return array_values($stmt->fetchAll());
    }

    /** @return array<string, mixed>|null a binned note, top-level in the bin or not */
    public function findBinned(int $owner, string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, folder_id, title, type, body, updated_at, deleted_at FROM notes WHERE id = ? AND owner_id = ? AND deleted_at IS NOT NULL');
        $stmt->execute([$id, $owner]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** Removes every binned note of the owner for good. @return int the number of notes removed */
    public function purgeBinned(int $owner): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM notes WHERE owner_id = ? AND deleted_at IS NOT NULL');
        $stmt->execute([$owner]);
        return $stmt->rowCount();
    }

    /** Takes a binned note out of the bin and puts it into the folder. updated_at stays as it was. */
    public function restore(int $owner, string $id, ?string $folderId): void
    {
        $this->pdo->prepare('UPDATE notes SET deleted_at = NULL, folder_id = ? WHERE owner_id = ? AND id = ? AND deleted_at IS NOT NULL')
            ->execute([$folderId, $owner, $id]);
    }

    /**
     * Takes the notes that were binned together with these folders out of the bin; returns how many.
     *
     * @param list<string> $folderIds
     */
    public function restoreInFolders(int $owner, array $folderIds, string $deletedAt): int
    {
        $restored = 0;
        $this->inChunks($folderIds, function (string $marks, array $chunk) use ($owner, $deletedAt, &$restored): void {
            $stmt = $this->pdo->prepare("UPDATE notes SET deleted_at = NULL WHERE owner_id = ? AND deleted_at = ? AND folder_id IN ($marks)");
            $stmt->execute([$owner, $deletedAt, ...$chunk]);
            $restored += $stmt->rowCount();
        });
        return $restored;
    }

    /**
     * Number of notes directly in any of the folders.
     *
     * @param list<string> $folderIds
     */
    public function countInFolders(int $owner, array $folderIds): int
    {
        $count = 0;
        $this->inChunks($folderIds, function (string $marks, array $chunk) use ($owner, &$count): void {
            $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM notes WHERE owner_id = ? AND deleted_at IS NULL AND folder_id IN ($marks)");
            $stmt->execute([$owner, ...$chunk]);
            $count += (int) $stmt->fetchColumn();
        });
        return $count;
    }
}
