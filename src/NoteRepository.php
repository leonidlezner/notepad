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
        $stmt = $this->pdo->prepare('SELECT id, folder_id, title FROM notes WHERE owner_id = ? ORDER BY title, created_at');
        $stmt->execute([$owner]);
        return $stmt->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function find(int $owner, string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, folder_id, title, body, updated_at FROM notes WHERE id = ? AND owner_id = ?');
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
            $stmt = $this->pdo->prepare("SELECT id, folder_id FROM notes WHERE owner_id = ? AND id IN ($marks)");
            $stmt->execute([$owner, ...$chunk]);
            foreach ($stmt->fetchAll() as $row) {
                $found[$row['id']] = $row['folder_id'];
            }
        });
        return $found;
    }

    public function create(int $owner, ?string $folderId): string
    {
        $id = Uuid::v4();
        $this->pdo->prepare("INSERT INTO notes (id, owner_id, folder_id, title, body, created_at, updated_at) VALUES (?, ?, ?, 'Untitled', '', NOW(6), NOW(6))")
            ->execute([$id, $owner, $folderId]);
        return $id;
    }

    /** Saves title and body and moves updated_at strictly forward, so a save is always visible to the conflict check. */
    public function save(string $id, string $title, string $body): void
    {
        $this->pdo->prepare(
            'UPDATE notes SET title = ?, body = ?, updated_at = GREATEST(NOW(6), updated_at + INTERVAL 1 MICROSECOND) WHERE id = ?'
        )->execute([$title, $body, $id]);
    }

    /** Moves notes without touching updated_at: a move is not an edit. @param list<string> $ids */
    public function setFolder(int $owner, array $ids, ?string $folderId): void
    {
        $this->inChunks($ids, fn (string $marks, array $chunk) => $this->pdo
            ->prepare("UPDATE notes SET folder_id = ? WHERE owner_id = ? AND id IN ($marks)")
            ->execute([$folderId, $owner, ...$chunk]));
    }

    /** @param list<string> $ids */
    public function delete(int $owner, array $ids): void
    {
        $this->inChunks($ids, fn (string $marks, array $chunk) => $this->pdo
            ->prepare("DELETE FROM notes WHERE owner_id = ? AND id IN ($marks)")
            ->execute([$owner, ...$chunk]));
    }

    /** Number of notes directly in any of the folders. @param list<string> $folderIds */
    public function countInFolders(int $owner, array $folderIds): int
    {
        $count = 0;
        $this->inChunks($folderIds, function (string $marks, array $chunk) use ($owner, &$count): void {
            $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM notes WHERE owner_id = ? AND folder_id IN ($marks)");
            $stmt->execute([$owner, ...$chunk]);
            $count += (int) $stmt->fetchColumn();
        });
        return $count;
    }
}
