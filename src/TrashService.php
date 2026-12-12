<?php

declare(strict_types=1);

namespace Notebook;

use PDO;

/** Moving items to the bin, restoring them and emptying it, coordinating the repositories under the user's lock. */
final class TrashService
{
    public function __construct(
        private FolderRepository $folders,
        private NoteRepository $notes,
        private UserRepository $users,
        private PDO $pdo,
    ) {
    }

    /**
     * Moves the items to the bin, all or nothing, with one timestamp. A folder takes everything inside it along.
     * Items that are selected inside another selected folder are not acted on separately.
     *
     * @param list<string> $folderIds
     * @param list<string> $noteIds
     * @return array{folders: int, notes: int} the selected top-level folders and notes that were binned
     * @throws NotFound when any item is missing, binned already or not the owner's; nothing is binned then
     */
    public function bin(int $owner, array $folderIds, array $noteIds): array
    {
        return $this->users->locked($owner, function () use ($owner, $folderIds, $noteIds): array {
            $graph = FolderGraph::fromParents($this->folders->parents($owner));
            $selection = BulkSelection::resolve($graph, $this->notes->byIds($owner, $noteIds), $folderIds, $noteIds);
            $at = Database::now($this->pdo);
            $this->notes->delete($owner, array_keys($selection->notes), $at);
            $this->folders->delete($owner, $selection->folders, $at);
            return ['folders' => count($selection->folders), 'notes' => count($selection->notes)];
        });
    }

    /**
     * Restores a top-level bin entry with everything binned together with it.
     *
     * @param 'note'|'folder' $type
     * @return array{folders: int, notes: int} how much came back
     * @throws NotFound when the entry is not in the bin, not top-level, missing or not the owner's
     */
    public function restore(int $owner, string $type, string $id): array
    {
        return $this->users->locked($owner, fn (): array => $type === 'note' ? $this->restoreNote($owner, $id) : $this->restoreFolder($owner, $id));
    }

    /**
     * Removes everything in the bin for good.
     *
     * @return array{folders: int, notes: int} how many rows were removed
     */
    public function empty(int $owner): array
    {
        return $this->users->locked($owner, function () use ($owner): array {
            $notes = $this->notes->purgeBinned($owner);
            return ['folders' => $this->folders->purgeBinned($owner), 'notes' => $notes];
        });
    }

    /** @return array{folders: int, notes: int} */
    private function restoreNote(int $owner, string $id): array
    {
        $note = $this->notes->findBinned($owner, $id);
        if ($note === null || !Trash::isTopLevel($this->notes->binned($owner), $id)) {
            throw new NotFound();
        }
        $live = FolderGraph::fromParents($this->folders->parents($owner));
        $this->notes->restore($owner, $id, Trash::restoreFolderOfNote($note['folder_id'], $live));
        return ['folders' => 0, 'notes' => 1];
    }

    /** @return array{folders: int, notes: int} */
    private function restoreFolder(int $owner, string $id): array
    {
        $folder = $this->folders->findBinned($owner, $id);
        if ($folder === null || !Trash::isTopLevel($this->folders->binned($owner), $id)) {
            throw new NotFound();
        }
        $deletedAt = $folder['deleted_at'];
        $subtree = FolderGraph::fromParents($this->folders->binnedParents($owner, $deletedAt));
        $ids = Trash::subtreeIds($subtree, $id);

        $live = FolderGraph::fromParents($this->folders->parents($owner));
        $parent = Trash::restoreParent($folder['parent_id'], $live, $subtree, $id);
        if ($parent !== $folder['parent_id']) {
            $this->folders->setParent($owner, [$id], $parent);
        }
        $this->folders->restore($owner, $ids, $deletedAt);
        return ['folders' => count($ids), 'notes' => $this->notes->restoreInFolders($owner, $ids, $deletedAt)];
    }
}
