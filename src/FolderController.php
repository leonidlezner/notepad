<?php

declare(strict_types=1);

namespace Notebook;

final class FolderController
{
    public function __construct(
        private FolderRepository $folders,
        private NoteRepository $notes,
        private UserRepository $users,
    ) {
    }

    public function register(Router $router, ApiGuard $guard): void
    {
        $router->add('*', '/api/folders/', $guard->route(['POST' => $this->create(...)]));
        $router->add('*', '/api/folders/{id}/', $guard->route([
            'GET' => $this->show(...),
            'PATCH' => $this->rename(...),
            'DELETE' => $this->delete(...),
        ]));
    }

    private function create(Request $request, int $owner): Response
    {
        $data = ApiGuard::body($request);
        $name = Input::text($data, 'name', Input::MAX_NAME_LENGTH);
        if ($name === '') {
            throw new ValidationFailed('name is required');
        }
        $parentId = Input::uuid($data, 'parent');
        $id = $this->users->locked($owner, function () use ($owner, $parentId, $name): string {
            if ($parentId !== null && $this->folders->find($owner, $parentId) === null) {
                throw new NotFound();
            }
            $graph = FolderGraph::fromParents($this->folders->parents($owner));
            if ($graph->depth($parentId) + 1 > FolderGraph::MAX_DEPTH) {
                throw new ValidationFailed('folders can be nested at most ' . FolderGraph::MAX_DEPTH . ' levels deep');
            }
            return $this->folders->create($owner, $parentId, $name);
        });
        return Response::json(Presenter::folder($this->own($owner, $id)), 201);
    }

    /**
     * @param array<string, string> $params
     */
    private function show(Request $request, int $owner, array $params): Response
    {
        return $this->withCounts($owner, $this->own($owner, $params['id']));
    }

    /**
     * @param array<string, string> $params
     */
    private function rename(Request $request, int $owner, array $params): Response
    {
        $name = Input::text(ApiGuard::body($request), 'name', Input::MAX_NAME_LENGTH);
        if ($name === '') {
            throw new ValidationFailed('name is required');
        }
        $id = strtolower($params['id']);
        if (!$this->folders->rename($owner, $id, $name)) {
            throw new NotFound();
        }
        return $this->withCounts($owner, $this->own($owner, $id));
    }

    /**
     * @param array<string, string> $params
     */
    private function delete(Request $request, int $owner, array $params): Response
    {
        $folder = $this->own($owner, $params['id']);
        $this->users->locked($owner, function () use ($owner, $folder): void {
            $this->folders->delete($owner, [$folder['id']]);
        });
        return new Response(204);
    }

    /** @return array<string, mixed> */
    private function own(int $owner, string $id): array
    {
        return $this->folders->find($owner, strtolower($id)) ?? throw new NotFound();
    }

    /**
     * The folder plus how much is inside it (for the delete confirmation).
     *
     * @param array<string, mixed> $folder
     */
    private function withCounts(int $owner, array $folder): Response
    {
        $graph = FolderGraph::fromParents($this->folders->parents($owner));
        $descendants = $graph->descendants($folder['id']);
        $notes = $this->notes->countInFolders($owner, [$folder['id'], ...$descendants]);
        return Response::json(Presenter::folder($folder) + ['folder_count' => count($descendants), 'note_count' => $notes]);
    }
}
