<?php

declare(strict_types=1);

namespace Notebook;

use PDO;

/** Moving and deleting several items at once, all or nothing. */
final class BulkController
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
        $router->add('*', '/api/move/', $guard->route(['POST' => $this->move(...)]));
        $router->add('*', '/api/delete/', $guard->route(['POST' => $this->delete(...)]));
    }

    private function move(Request $request, int $owner): Response
    {
        $data = ApiGuard::body($request);
        [$folderIds, $noteIds] = Input::items($data);
        if (!array_key_exists('target', $data)) {
            throw new ValidationFailed('target is required');
        }
        $target = Input::uuid($data, 'target');

        [$folderMoves, $noteMoves] = Database::transaction($this->pdo, function () use ($owner, $folderIds, $noteIds, $target): array {
            $this->users->lock($owner);
            $graph = FolderGraph::fromParents($this->folders->parents($owner));
            $selection = BulkSelection::resolve($graph, $this->notes->byIds($owner, $noteIds), $folderIds, $noteIds);
            if ($target !== null && !$graph->has($target)) {
                throw new NotFound();
            }
            $graph->checkMove($selection->selectedFolderIds, $selection->folders, $target);
            $folderMoves = array_values(array_filter($selection->folders, fn (string $id): bool => $graph->parentOf($id) !== $target));
            $noteMoves = array_keys(array_filter($selection->notes, fn (?string $folder): bool => $folder !== $target));
            $this->folders->setParent($owner, $folderMoves, $target);
            $this->notes->setFolder($owner, $noteMoves, $target);
            return [$folderMoves, $noteMoves];
        });
        return Response::json(['moved' => ['folders' => count($folderMoves), 'notes' => count($noteMoves)]]);
    }

    private function delete(Request $request, int $owner): Response
    {
        [$folderIds, $noteIds] = Input::items(ApiGuard::body($request));
        $selection = Database::transaction($this->pdo, function () use ($owner, $folderIds, $noteIds): BulkSelection {
            $this->users->lock($owner);
            $graph = FolderGraph::fromParents($this->folders->parents($owner));
            $selection = BulkSelection::resolve($graph, $this->notes->byIds($owner, $noteIds), $folderIds, $noteIds);
            $this->notes->delete($owner, array_keys($selection->notes));
            foreach ($graph->deletionLevels($selection->folders) as $level) {
                $this->folders->delete($owner, $level);
            }
            return $selection;
        });
        return Response::json(['deleted' => ['folders' => count($selection->folders), 'notes' => count($selection->notes)]]);
    }
}
