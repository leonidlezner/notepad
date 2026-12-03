<?php

declare(strict_types=1);

namespace Notebook;

use PDO;

/** Data access for folders and notes. Every query is scoped to the owner. */
final class Tree
{
    public const MAX_DEPTH = 64;

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Takes the owner's lock for the rest of the transaction. Operations that read the folder tree to check a rule
     * (cycles, depth) and then write must hold it, otherwise two concurrent requests can both pass the check.
     */
    public function lockOwner(int $ownerId): void
    {
        $this->pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$ownerId]);
    }

    /** @return list<array<string, mixed>> */
    public function folders(int $ownerId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, parent_id, name FROM folders WHERE owner_id = ? ORDER BY name, created_at');
        $stmt->execute([$ownerId]);
        return $stmt->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public function notes(int $ownerId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, folder_id, title FROM notes WHERE owner_id = ? ORDER BY title, created_at');
        $stmt->execute([$ownerId]);
        return $stmt->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function folder(int $ownerId, string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, parent_id, name FROM folders WHERE id = ? AND owner_id = ?');
        $stmt->execute([$id, $ownerId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public function note(int $ownerId, string $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, folder_id, title, body, updated_at FROM notes WHERE id = ? AND owner_id = ?'
        );
        $stmt->execute([$id, $ownerId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** Depth of a folder: a top-level folder has depth 1. Walks the ancestors and stops on cycles. */
    public function depth(int $ownerId, ?string $folderId): int
    {
        $depth = 0;
        $seen = [];
        while ($folderId !== null && !isset($seen[$folderId])) {
            $seen[$folderId] = true;
            $depth++;
            $folder = $this->folder($ownerId, $folderId);
            $folderId = $folder['parent_id'] ?? null;
        }
        return $depth;
    }

    public function createFolder(int $ownerId, ?string $parentId, string $name): string
    {
        $id = Uuid::v4();
        $this->pdo->prepare('INSERT INTO folders (id, owner_id, parent_id, name) VALUES (?, ?, ?, ?)')
            ->execute([$id, $ownerId, $parentId, $name]);
        return $id;
    }

    public function renameFolder(string $id, string $name): void
    {
        $this->pdo->prepare('UPDATE folders SET name = ? WHERE id = ?')->execute([$name, $id]);
    }

    public function deleteFolder(string $id): void
    {
        $this->pdo->prepare('DELETE FROM folders WHERE id = ?')->execute([$id]);
    }

    public function createNote(int $ownerId, ?string $folderId): string
    {
        $id = Uuid::v4();
        $this->pdo->prepare("INSERT INTO notes (id, owner_id, folder_id, title, body, created_at, updated_at) VALUES (?, ?, ?, 'Untitled', '', NOW(6), NOW(6))")
            ->execute([$id, $ownerId, $folderId]);
        return $id;
    }

    /** Saves title and body and moves updated_at strictly forward, so a save is always visible to the conflict check. */
    public function saveNote(string $id, string $title, string $body): void
    {
        $this->pdo->prepare(
            'UPDATE notes SET title = ?, body = ?, updated_at = GREATEST(NOW(6), updated_at + INTERVAL 1 MICROSECOND) WHERE id = ?'
        )->execute([$title, $body, $id]);
    }

    public function deleteNote(string $id): void
    {
        $this->pdo->prepare('DELETE FROM notes WHERE id = ?')->execute([$id]);
    }

    /**
     * Counts of subfolders and notes below a folder (the folder itself is not counted).
     *
     * @return array{0: int, 1: int}
     */
    public function contentCounts(int $ownerId, string $folderId): array
    {
        $children = [];
        foreach ($this->folders($ownerId) as $folder) {
            $children[$folder['parent_id'] ?? ''][] = $folder['id'];
        }
        $ids = [$folderId];
        $seen = [$folderId => true];
        for ($i = 0; $i < count($ids); $i++) {
            foreach ($children[$ids[$i]] ?? [] as $child) {
                if (!isset($seen[$child])) {
                    $seen[$child] = true;
                    $ids[] = $child;
                }
            }
        }
        $notes = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM notes WHERE owner_id = ? AND folder_id IN ($marks)");
            $stmt->execute([$ownerId, ...$chunk]);
            $notes += (int) $stmt->fetchColumn();
        }
        return [count($ids) - 1, $notes];
    }

    /**
     * The owner's notes among the given ids, as id => folder_id.
     *
     * @param list<string> $ids
     * @return array<string, ?string>
     */
    public function notesById(int $ownerId, array $ids): array
    {
        $found = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo->prepare("SELECT id, folder_id FROM notes WHERE owner_id = ? AND id IN ($marks)");
            $stmt->execute([$ownerId, ...$chunk]);
            foreach ($stmt->fetchAll() as $row) {
                $found[$row['id']] = $row['folder_id'];
            }
        }
        return $found;
    }

    /** @param list<string> $ids */
    public function setFolderParent(int $ownerId, array $ids, ?string $parentId): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $this->pdo->prepare("UPDATE folders SET parent_id = ? WHERE owner_id = ? AND id IN ($marks)")
                ->execute([$parentId, $ownerId, ...$chunk]);
        }
    }

    /** Moves notes without touching updated_at: a move is not an edit. @param list<string> $ids */
    public function setNoteFolder(int $ownerId, array $ids, ?string $folderId): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $this->pdo->prepare("UPDATE notes SET folder_id = ? WHERE owner_id = ? AND id IN ($marks)")
                ->execute([$folderId, $ownerId, ...$chunk]);
        }
    }

    /** @param list<string> $ids */
    public function deleteNotes(int $ownerId, array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $this->pdo->prepare("DELETE FROM notes WHERE owner_id = ? AND id IN ($marks)")->execute([$ownerId, ...$chunk]);
        }
    }

    /** Folders go with their subfolders and notes (foreign keys cascade). @param list<string> $ids */
    public function deleteFolders(int $ownerId, array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $this->pdo->prepare("DELETE FROM folders WHERE owner_id = ? AND id IN ($marks)")->execute([$ownerId, ...$chunk]);
        }
    }
}
