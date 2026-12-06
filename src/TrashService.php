<?php

declare(strict_types=1);

namespace Notebook;

/** Restoring from the bin and emptying it, coordinating the folder and note repositories under the user's lock. */
final class TrashService
{
    public function __construct(
        private FolderRepository $folders,
        private NoteRepository $notes,
        private UserRepository $users,
    ) {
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
        $this->notes->restoreInFolders($owner, $ids, $deletedAt);
        return ['folders' => count($ids), 'notes' => $this->notes->countInFolders($owner, $ids)];
    }
}
