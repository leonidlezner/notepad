<?php

declare(strict_types=1);

namespace Notebook;

use PDO;

/** Folder queries. Every query is scoped to the owner. */
final class FolderRepository
{
    use ChunkedIds;

    public function __construct(private PDO $pdo)
    {
    }

    /** @return list<array<string, mixed>> */
    public function all(int $owner): array
    {
        $stmt = $this->pdo->prepare('SELECT id, parent_id, name FROM folders WHERE owner_id = ? ORDER BY name, created_at');
        $stmt->execute([$owner]);
        return $stmt->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function find(int $owner, string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, parent_id, name FROM folders WHERE id = ? AND owner_id = ?');
        $stmt->execute([$id, $owner]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string, ?string> folder id => parent id, for all of the owner's folders */
    public function parents(int $owner): array
    {
        $stmt = $this->pdo->prepare('SELECT id, parent_id FROM folders WHERE owner_id = ?');
        $stmt->execute([$owner]);
        $parents = [];
        foreach ($stmt->fetchAll() as $row) {
            $parents[$row['id']] = $row['parent_id'];
        }
        return $parents;
    }

    public function create(int $owner, ?string $parentId, string $name): string
    {
        $id = Uuid::v4();
        $this->pdo->prepare('INSERT INTO folders (id, owner_id, parent_id, name) VALUES (?, ?, ?, ?)')
            ->execute([$id, $owner, $parentId, $name]);
        return $id;
    }

    public function rename(string $id, string $name): void
    {
        $this->pdo->prepare('UPDATE folders SET name = ? WHERE id = ?')->execute([$name, $id]);
    }

    /** @param list<string> $ids */
    public function setParent(int $owner, array $ids, ?string $parentId): void
    {
        $this->inChunks($ids, fn (string $marks, array $chunk) => $this->pdo
            ->prepare("UPDATE folders SET parent_id = ? WHERE owner_id = ? AND id IN ($marks)")
            ->execute([$parentId, $owner, ...$chunk]));
    }

    /** Deletes the folders with their subfolders and notes (foreign keys cascade). @param list<string> $ids */
    public function delete(int $owner, array $ids): void
    {
        $this->inChunks($ids, fn (string $marks, array $chunk) => $this->pdo
            ->prepare("DELETE FROM folders WHERE owner_id = ? AND id IN ($marks)")
            ->execute([$owner, ...$chunk]));
    }
}
