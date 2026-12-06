<?php

declare(strict_types=1);

namespace Notebook;

/** The folder hierarchy of one user, held in memory so the tree rules need no queries. Safe on cyclic data. */
final class FolderGraph
{
    public const MAX_DEPTH = 64;

    /**
     * @param array<string, ?string> $parents folder id => parent id
     */
    private function __construct(private array $parents)
    {
    }

    /**
     * @param array<string, ?string> $parents folder id => parent id (null at the top level)
     */
    public static function fromParents(array $parents): self
    {
        return new self($parents);
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->parents);
    }

    public function parentOf(string $id): ?string
    {
        return $this->parents[$id] ?? null;
    }

    /** Number of folders from the top level down to this one: a top-level folder has depth 1, null has depth 0. */
    public function depth(?string $id): int
    {
        $depth = 0;
        $seen = [];
        while ($id !== null && $this->has($id) && !isset($seen[$id])) {
            $seen[$id] = true;
            $depth++;
            $id = $this->parents[$id];
        }
        return $depth;
    }

    /** @return list<string> nearest first, without the folder itself */
    public function ancestors(string $id): array
    {
        $ancestors = [];
        $seen = [$id => true];
        $current = $this->parentOf($id);
        while ($current !== null && !isset($seen[$current])) {
            $seen[$current] = true;
            $ancestors[] = $current;
            $current = $this->parentOf($current);
        }
        return $ancestors;
    }

    /** @return list<string> breadth first, without the folder itself */
    public function descendants(string $id): array
    {
        $children = $this->children();
        $found = [];
        $seen = [$id => true];
        $queue = [$id];
        for ($i = 0; $i < count($queue); $i++) {
            foreach ($children[$queue[$i]] ?? [] as $child) {
                if (!isset($seen[$child])) {
                    $seen[$child] = true;
                    $found[] = $child;
                    $queue[] = $child;
                }
            }
        }
        return $found;
    }

    /** Number of levels in the subtree, counting the folder itself: a leaf has height 1. */
    public function subtreeHeight(string $id): int
    {
        $children = $this->children();
        $height = 0;
        $level = [$id];
        $seen = [];
        while ($level) {
            $height++;
            $next = [];
            foreach ($level as $folder) {
                $seen[$folder] = true;
            }
            foreach ($level as $folder) {
                foreach ($children[$folder] ?? [] as $child) {
                    if (!isset($seen[$child])) {
                        $next[] = $child;
                    }
                }
            }
            $level = $next;
        }
        return $height;
    }

    /**
     * The folders to delete for a selection: the given folders and all their descendants, grouped by depth, deepest
     * first. Deleting level by level keeps every foreign key cascade one level deep, because MySQL stops cascading
     * after 15 levels.
     *
     * @param list<string> $folderIds
     * @return list<list<string>>
     */
    public function deletionLevels(array $folderIds): array
    {
        $all = [];
        foreach ($folderIds as $id) {
            if ($this->has($id)) {
                $all[$id] = true;
                foreach ($this->descendants($id) as $descendant) {
                    $all[$descendant] = true;
                }
            }
        }
        $byDepth = [];
        foreach (array_keys($all) as $id) {
            $byDepth[$this->depth((string) $id)][] = (string) $id;
        }
        krsort($byDepth);
        return array_values($byDepth);
    }

    /**
     * True if the folder itself or any of its ancestors is in the list.
     *
     * @param list<string> $selectedFolderIds
     */
    public function isInsideAny(?string $folderId, array $selectedFolderIds): bool
    {
        $selected = array_flip($selectedFolderIds);
        $seen = [];
        while ($folderId !== null && !isset($seen[$folderId])) {
            if (isset($selected[$folderId])) {
                return true;
            }
            $seen[$folderId] = true;
            $folderId = $this->parentOf($folderId);
        }
        return false;
    }

    /**
     * The ids that are not inside another of the given folders; order is kept.
     *
     * @param list<string> $folderIds
     * @return list<string>
     */
    public function topLevel(array $folderIds): array
    {
        return array_values(array_filter(
            $folderIds,
            fn (string $id): bool => !$this->isInsideAny($this->parentOf($id), $folderIds),
        ));
    }

    /**
     * Refuses a move that would create a cycle or nest folders too deeply.
     *
     * @param list<string> $selectedFolderIds every selected folder
     * @param list<string> $topFolders the selected folders that actually move (not inside another selected one)
     * @throws ValidationFailed
     */
    public function checkMove(array $selectedFolderIds, array $topFolders, ?string $target): void
    {
        if ($this->isInsideAny($target, $selectedFolderIds)) {
            throw new ValidationFailed('a folder cannot be moved into itself or its own subfolder');
        }
        $targetDepth = $this->depth($target);
        foreach ($topFolders as $folder) {
            if ($targetDepth + $this->subtreeHeight($folder) > self::MAX_DEPTH) {
                throw new ValidationFailed('folders can be nested at most ' . self::MAX_DEPTH . ' levels deep');
            }
        }
    }

    /** @return array<string, list<string>> parent id ('' for the top level) => child ids */
    private function children(): array
    {
        $children = [];
        foreach ($this->parents as $id => $parent) {
            $children[$parent ?? ''][] = (string) $id;
        }
        return $children;
    }
}
