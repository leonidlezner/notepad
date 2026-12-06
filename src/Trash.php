<?php

declare(strict_types=1);

namespace Notebook;

/** The bin's restore rules, as pure functions on folder graphs (see docs/adr/0010-soft-delete.md). */
final class Trash
{
    /**
     * Where a restored top-level binned folder goes: back under its original parent when that is still a live folder
     * and the restored subtree still fits the depth limit, otherwise to the top level (null).
     *
     * @param FolderGraph $live the live folders
     * @param FolderGraph $subtree the folders binned together with `$root`, root included
     */
    public static function restoreParent(?string $originalParent, FolderGraph $live, FolderGraph $subtree, string $root): ?string
    {
        if ($originalParent === null || !$live->has($originalParent)) {
            return null;
        }
        return $live->depth($originalParent) + $subtree->subtreeHeight($root) <= FolderGraph::MAX_DEPTH ? $originalParent : null;
    }

    /** A restored note goes back into its folder when that is live, otherwise to the top level (null). */
    public static function restoreFolderOfNote(?string $originalFolder, FolderGraph $live): ?string
    {
        return $originalFolder !== null && $live->has($originalFolder) ? $originalFolder : null;
    }

    /**
     * The folder and every folder binned with it: the root first, then its descendants.
     *
     * @return list<string>
     */
    public static function subtreeIds(FolderGraph $subtree, string $root): array
    {
        return [$root, ...$subtree->descendants($root)];
    }

    /**
     * Whether `$id` is one of the top-level bin entries (only those can be restored).
     *
     * @param list<array<string, mixed>> $topLevelRows rows with an `id`, as the repositories' `binned()` returns them
     */
    public static function isTopLevel(array $topLevelRows, string $id): bool
    {
        foreach ($topLevelRows as $row) {
            if ($row['id'] === $id) {
                return true;
            }
        }
        return false;
    }
}
