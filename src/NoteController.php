<?php

declare(strict_types=1);

namespace Notebook;

use PDO;

final class NoteController
{
    public function __construct(private PDO $pdo, private FolderRepository $folders, private NoteRepository $notes, private UserRepository $users)
    {
    }

    public function register(Router $router, ApiGuard $guard): void
    {
        $router->add('*', '/api/notes/', $guard->route(['POST' => $this->create(...)]));
        $router->add('*', '/api/notes/{id}/', $guard->route([
            'GET' => $this->show(...),
            'PUT' => $this->save(...),
            'DELETE' => $this->delete(...),
        ]));
    }

    private function create(Request $request, int $owner): Response
    {
        $data = ApiGuard::body($request);
        $folderId = Input::uuid($data, 'folder');
        $type = array_key_exists('type', $data) ? DocumentTypes::check($data['type']) : DocumentTypes::MARKDOWN;
        if ($folderId !== null && $this->folders->find($owner, $folderId) === null) {
            throw new NotFound();
        }
        $id = $this->notes->create($owner, $folderId, $type);
        return Response::json(Presenter::note($this->own($owner, $id)), 201);
    }

    private function show(Request $request, int $owner, array $params): Response
    {
        return Response::json(Presenter::note($this->own($owner, $params['id'])));
    }

    private function save(Request $request, int $owner, array $params): Response
    {
        $note = $this->own($owner, $params['id']);
        $data = ApiGuard::body($request);
        $title = Input::text($data, 'title', Input::MAX_NAME_LENGTH);
        $body = Input::text($data, 'body');
        if (array_key_exists('type', $data) && DocumentTypes::check($data['type']) !== $note['type']) {
            throw new ValidationFailed('the type of a document cannot be changed');
        }
        DocumentTypes::checkBody($note['type'], $body);
        $force = !empty($data['force']);
        if (!$force && ($data['updated_at'] ?? null) !== Presenter::timestamp($note['updated_at'])) {
            return Response::json(['error' => 'note changed on the server', 'current' => Presenter::note($note)], 409);
        }
        $this->notes->save($note['id'], $title === '' ? 'Untitled' : $title, $body);
        return Response::json(Presenter::note($this->own($owner, $note['id'])));
    }

    private function delete(Request $request, int $owner, array $params): Response
    {
        $note = $this->own($owner, $params['id']);
        Database::transaction($this->pdo, function () use ($owner, $note): void {
            $this->users->lock($owner);
            $this->notes->delete($owner, [$note['id']]);
        });
        return new Response(204);
    }

    /** @return array<string, mixed> */
    private function own(int $owner, string $id): array
    {
        return $this->notes->find($owner, strtolower($id)) ?? throw new NotFound();
    }
}
