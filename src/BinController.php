<?php

declare(strict_types=1);

namespace Notebook;

use PDO;

/** The bin: listing binned items, reading a binned note and restoring an item. */
final class BinController
{
    public function __construct(
        private PDO $pdo,
        private FolderRepository $folders,
        private NoteRepository $notes,
        private UserRepository $users,
    ) {
    }

    public function register(Router $router, ApiGuard $guard): void
    {
        $router->add('*', '/api/bin/', $guard->route(['GET' => $this->list(...), 'DELETE' => $this->empty(...)]));
        $router->add('*', '/api/bin/notes/{id}/', $guard->route(['GET' => $this->showNote(...)]));
        $router->add('*', '/api/bin/restore/', $guard->route(['POST' => $this->restore(...)]));
    }

    private function list(Request $request, int $owner): Response
    {
        return Response::json([
            'folders' => array_map(Presenter::binFolder(...), $this->folders->binned($owner)),
            'notes' => array_map(Presenter::binNoteSummary(...), $this->notes->binned($owner)),
        ]);
    }

    private function empty(Request $request, int $owner): Response
    {
        $deleted = Database::transaction($this->pdo, function () use ($owner): array {
            $this->users->lock($owner);
            $notes = $this->notes->purgeBinned($owner);
            return ['folders' => $this->folders->purgeBinned($owner), 'notes' => $notes];
        });
        return Response::json(['deleted' => $deleted]);
    }

    private function showNote(Request $request, int $owner, array $params): Response
    {
        $note = $this->notes->findBinned($owner, strtolower($params['id'])) ?? throw new NotFound();
        return Response::json(Presenter::binNote($note));
    }

    private function restore(Request $request, int $owner): Response
    {
        $data = ApiGuard::body($request);
        $type = $data['type'] ?? null;
        if (!in_array($type, ['note', 'folder'], true)) {
            throw new ValidationFailed('type must be note or folder');
        }
        $id = Input::uuid($data, 'id') ?? throw new ValidationFailed('id is required');

        $restored = Database::transaction($this->pdo, function () use ($owner, $type, $id): array {
            $this->users->lock($owner);
            return $type === 'note' ? $this->restoreNote($owner, $id) : $this->restoreFolder($owner, $id);
        });
        return Response::json(['restored' => $restored]);
    }

    /** @return array{folders: int, notes: int} */
    private function restoreNote(int $owner, string $id): array
    {
        $note = $this->notes->findBinned($owner, $id);
        if ($note === null || !$this->isTopLevel($this->notes->binned($owner), $id)) {
            throw new NotFound();
        }
        $folder = $note['folder_id'] !== null ? $this->folders->find($owner, $note['folder_id']) : null;
        $this->notes->restore($owner, $id, $folder['id'] ?? null);
        return ['folders' => 0, 'notes' => 1];
    }

    /** @return array{folders: int, notes: int} */
    private function restoreFolder(int $owner, string $id): array
    {
        $folder = $this->folders->findBinned($owner, $id);
        if ($folder === null || !$this->isTopLevel($this->folders->binned($owner), $id)) {
            throw new NotFound();
        }
        $deletedAt = $folder['deleted_at'];
        $binned = FolderGraph::fromParents($this->folders->binnedParents($owner, $deletedAt));
        $ids = [$id, ...$binned->descendants($id)];

        $live = FolderGraph::fromParents($this->folders->parents($owner));
        $parent = $folder['parent_id'];
        if ($parent !== null && (!$live->has($parent) || $live->depth($parent) + $binned->subtreeHeight($id) > FolderGraph::MAX_DEPTH)) {
            $parent = null;
        }
        if ($parent !== $folder['parent_id']) {
            $this->folders->setParent($owner, [$id], $parent);
        }
        $this->folders->restore($owner, $ids, $deletedAt);
        $this->notes->restoreInFolders($owner, $ids, $deletedAt);
        $noteCount = $this->notes->countInFolders($owner, $ids);
        return ['folders' => count($ids), 'notes' => $noteCount];
    }

    /** @param list<array<string, mixed>> $topLevel */
    private function isTopLevel(array $topLevel, string $id): bool
    {
        foreach ($topLevel as $row) {
            if ($row['id'] === $id) {
                return true;
            }
        }
        return false;
    }
}
