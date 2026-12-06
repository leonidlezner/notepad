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
        $stmt = $this->pdo->prepare('SELECT id, parent_id, name FROM folders WHERE owner_id = ? AND deleted_at IS NULL ORDER BY name, created_at');
        $stmt->execute([$owner]);
        return array_values($stmt->fetchAll());
    }

    /** @return array<string, mixed>|null */
    public function find(int $owner, string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, parent_id, name FROM folders WHERE id = ? AND owner_id = ? AND deleted_at IS NULL');
        $stmt->execute([$id, $owner]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string, ?string> folder id => parent id, for all of the owner's folders */
    public function parents(int $owner): array
    {
        $stmt = $this->pdo->prepare('SELECT id, parent_id FROM folders WHERE owner_id = ? AND deleted_at IS NULL');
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

    /** Renames the owner's live folder; false means there was no such folder. */
    public function rename(int $owner, string $id, string $name): bool
    {
        $stmt = $this->pdo->prepare('UPDATE folders SET name = ? WHERE id = ? AND owner_id = ? AND deleted_at IS NULL');
        $stmt->execute([$name, $id, $owner]);
        // MySQL counts a rename to the same name as no change.
        return $stmt->rowCount() > 0 || $this->find($owner, $id) !== null;
    }

    /**
     * @param list<string> $ids
     */
    public function setParent(int $owner, array $ids, ?string $parentId): void
    {
        $this->inChunks($ids, fn (string $marks, array $chunk) => $this->pdo
            ->prepare("UPDATE folders SET parent_id = ? WHERE owner_id = ? AND id IN ($marks)")
            ->execute([$parentId, $owner, ...$chunk]));
    }

    /**
     * Moves the folders to the bin with everything inside them (subfolders and notes), all with the same timestamp.
     * Items that are already in the bin keep their own time.
     *
     * @param list<string> $ids
     */
    public function delete(int $owner, array $ids, ?string $at = null): void
    {
        $at ??= Database::now($this->pdo);
        $graph = FolderGraph::fromParents($this->parents($owner));
        $all = [];
        foreach ($ids as $id) {
            if ($graph->has($id)) {
                $all[$id] = true;
                foreach ($graph->descendants($id) as $descendant) {
                    $all[$descendant] = true;
                }
            }
        }
        $all = array_map('strval', array_keys($all));
        $this->inChunks($all, function (string $marks, array $chunk) use ($owner, $at): void {
            $this->pdo->prepare("UPDATE folders SET deleted_at = ? WHERE owner_id = ? AND deleted_at IS NULL AND id IN ($marks)")
                ->execute([$at, $owner, ...$chunk]);
            $this->pdo->prepare("UPDATE notes SET deleted_at = ? WHERE owner_id = ? AND deleted_at IS NULL AND folder_id IN ($marks)")
                ->execute([$at, $owner, ...$chunk]);
        });
    }

    /**
     * The binned folders that are top-level in the bin: no parent, or a parent that was binned at another time
     * (or is alive). Most recently deleted first.
     *
     * @return list<array<string, mixed>>
     */
    public function binned(int $owner): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT f.id, f.parent_id, f.name, f.deleted_at FROM folders f LEFT JOIN folders p ON p.id = f.parent_id '
            . 'WHERE f.owner_id = ? AND f.deleted_at IS NOT NULL '
            . 'AND (p.id IS NULL OR p.deleted_at IS NULL OR p.deleted_at <> f.deleted_at) '
            . 'ORDER BY f.deleted_at DESC, f.name, f.created_at'
        );
        $stmt->execute([$owner]);
        return array_values($stmt->fetchAll());
    }

    /**
     * Removes every binned folder of the owner for good, leaf folders first: MySQL stops foreign key cascades after
     * 15 levels, so a deep chain can't go in one statement. Binned notes must be removed before.
     *
     * @return int the number of folders removed
     */
    public function purgeBinned(int $owner): int
    {
        $leaves = $this->pdo->prepare(
            'DELETE f FROM folders f WHERE f.owner_id = ? AND f.deleted_at IS NOT NULL AND NOT EXISTS '
            . '(SELECT 1 FROM (SELECT parent_id FROM folders WHERE owner_id = ?) c WHERE c.parent_id = f.id)'
        );
        $removed = 0;
        for ($round = 0; $round <= FolderGraph::MAX_DEPTH; $round++) {
            $leaves->execute([$owner, $owner]);
            if ($leaves->rowCount() === 0) {
                break;
            }
            $removed += $leaves->rowCount();
        }
        return $removed;
    }

    /** @return array<string, mixed>|null a binned folder, top-level in the bin or not */
    public function findBinned(int $owner, string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, parent_id, name, deleted_at FROM folders WHERE id = ? AND owner_id = ? AND deleted_at IS NOT NULL');
        $stmt->execute([$id, $owner]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string, ?string> folder id => parent id of the folders binned at exactly this time */
    public function binnedParents(int $owner, string $deletedAt): array
    {
        $stmt = $this->pdo->prepare('SELECT id, parent_id FROM folders WHERE owner_id = ? AND deleted_at = ?');
        $stmt->execute([$owner, $deletedAt]);
        $parents = [];
        foreach ($stmt->fetchAll() as $row) {
            $parents[$row['id']] = $row['parent_id'];
        }
        return $parents;
    }

    /**
     * Takes the folders out of the bin.
     *
     * @param list<string> $ids
     */
    public function restore(int $owner, array $ids, string $deletedAt): void
    {
        $this->inChunks($ids, fn (string $marks, array $chunk) => $this->pdo
            ->prepare("UPDATE folders SET deleted_at = NULL WHERE owner_id = ? AND deleted_at = ? AND id IN ($marks)")
            ->execute([$owner, $deletedAt, ...$chunk]));
    }
}
