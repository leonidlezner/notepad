<?php

declare(strict_types=1);

namespace Notebook;

/** The bin's routes; the restore and empty rules are in TrashService and Trash. */
final class BinController
{
    public function __construct(
        private FolderRepository $folders,
        private NoteRepository $notes,
        private TrashService $trash,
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
        return Response::json(['deleted' => $this->trash->empty($owner)]);
    }

    /**
     * @param array<string, string> $params
     */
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

        return Response::json(['restored' => $this->trash->restore($owner, $type, $id)]);
    }
}
