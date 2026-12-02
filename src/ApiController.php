<?php

declare(strict_types=1);

namespace Notebook;

use RuntimeException;

final class ApiController
{
    private const MAX_LENGTH = 255;

    private Tree $tree;

    public function __construct(private App $app)
    {
        $this->tree = new Tree($app->pdo());
    }

    /**
     * Wraps a handler: authentication and CSRF first, then the method check, then validation errors become 400.
     *
     * @param array<string, callable> $methods HTTP method => handler(Request, int $ownerId, array $params)
     */
    public function route(array $methods): callable
    {
        return function (Request $request, array $params) use ($methods): Response {
            $auth = $this->app->authenticate($request);
            if ($auth instanceof Response) {
                return $auth;
            }
            $handler = $methods[$request->method()] ?? null;
            if ($handler === null) {
                return Response::json(['error' => 'method not allowed'], 405)
                    ->withHeader('Allow', implode(', ', array_keys($methods)));
            }
            try {
                return $handler($request, (int) $auth['user']['id'], $params);
            } catch (ValidationFailed $error) {
                return Response::json(['error' => $error->getMessage()], 400);
            } catch (NotFound) {
                return Response::json(['error' => 'not found'], 404);
            }
        };
    }

    public function register(Router $router): void
    {
        $router->add('*', '/api/tree/', $this->route(['GET' => $this->tree(...)]));
        $router->add('*', '/api/folders/', $this->route(['POST' => $this->createFolder(...)]));
        $router->add('*', '/api/folders/{id}/', $this->route([
            'GET' => $this->showFolder(...),
            'PATCH' => $this->renameFolder(...),
            'DELETE' => $this->deleteFolder(...),
        ]));
        $router->add('*', '/api/notes/', $this->route(['POST' => $this->createNote(...)]));
        $router->add('*', '/api/notes/{id}/', $this->route([
            'GET' => $this->showNote(...),
            'PUT' => $this->saveNote(...),
            'DELETE' => $this->deleteNote(...),
        ]));
    }

    // ---------- Handlers ----------

    private function tree(Request $request, int $owner): Response
    {
        return Response::json([
            'folders' => array_map(self::folderJson(...), $this->tree->folders($owner)),
            'notes' => array_map(self::noteSummaryJson(...), $this->tree->notes($owner)),
        ]);
    }

    private function createFolder(Request $request, int $owner): Response
    {
        $data = $this->body($request);
        $name = self::text($data, 'name', self::MAX_LENGTH);
        if ($name === '') {
            throw new ValidationFailed('name is required');
        }
        $parentId = self::uuid($data, 'parent');
        if ($parentId !== null) {
            $this->ownFolder($owner, $parentId);
        }
        if ($this->tree->depth($owner, $parentId) + 1 > Tree::MAX_DEPTH) {
            throw new ValidationFailed('folders can be nested at most ' . Tree::MAX_DEPTH . ' levels deep');
        }
        $id = $this->tree->createFolder($owner, $parentId, $name);
        return Response::json(self::folderJson($this->ownFolder($owner, $id)), 201);
    }

    private function showFolder(Request $request, int $owner, array $params): Response
    {
        return $this->folderResponse($owner, $this->ownFolder($owner, $params['id']));
    }

    private function renameFolder(Request $request, int $owner, array $params): Response
    {
        $folder = $this->ownFolder($owner, $params['id']);
        $name = self::text($this->body($request), 'name', self::MAX_LENGTH);
        if ($name === '') {
            throw new ValidationFailed('name is required');
        }
        $this->tree->renameFolder($folder['id'], $name);
        return $this->folderResponse($owner, $this->ownFolder($owner, $folder['id']));
    }

    private function deleteFolder(Request $request, int $owner, array $params): Response
    {
        $folder = $this->ownFolder($owner, $params['id']);
        $this->tree->deleteFolder($folder['id']);
        return new Response(204);
    }

    private function createNote(Request $request, int $owner): Response
    {
        $folderId = self::uuid($this->body($request), 'folder');
        if ($folderId !== null) {
            $this->ownFolder($owner, $folderId);
        }
        $id = $this->tree->createNote($owner, $folderId);
        return Response::json(self::noteJson($this->ownNote($owner, $id)), 201);
    }

    private function showNote(Request $request, int $owner, array $params): Response
    {
        return Response::json(self::noteJson($this->ownNote($owner, $params['id'])));
    }

    private function saveNote(Request $request, int $owner, array $params): Response
    {
        $note = $this->ownNote($owner, $params['id']);
        $data = $this->body($request);
        $title = self::text($data, 'title', self::MAX_LENGTH);
        $body = self::text($data, 'body');
        $force = !empty($data['force']);
        if (!$force && ($data['updated_at'] ?? null) !== self::timestamp($note['updated_at'])) {
            return Response::json(['error' => 'note changed on the server', 'current' => self::noteJson($note)], 409);
        }
        $this->tree->saveNote($note['id'], $title === '' ? 'Untitled' : $title, $body);
        return Response::json(self::noteJson($this->ownNote($owner, $note['id'])));
    }

    private function deleteNote(Request $request, int $owner, array $params): Response
    {
        $note = $this->ownNote($owner, $params['id']);
        $this->tree->deleteNote($note['id']);
        return new Response(204);
    }

    // ---------- Helpers ----------

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        if ($request->body() === '') {
            return [];
        }
        return $request->json() ?? throw new ValidationFailed('invalid JSON');
    }

    /** @return array<string, mixed> */
    private function ownFolder(int $owner, string $id): array
    {
        return $this->tree->folder($owner, strtolower($id)) ?? throw new NotFound();
    }

    /** @return array<string, mixed> */
    private function ownNote(int $owner, string $id): array
    {
        return $this->tree->note($owner, strtolower($id)) ?? throw new NotFound();
    }

    private function folderResponse(int $owner, array $folder): Response
    {
        [$folders, $notes] = $this->tree->contentCounts($owner, $folder['id']);
        return Response::json(self::folderJson($folder) + ['folder_count' => $folders, 'note_count' => $notes]);
    }

    /** @param array<string, mixed> $data */
    public static function text(array $data, string $key, ?int $maxLength = null): string
    {
        $value = array_key_exists($key, $data) ? $data[$key] : '';
        if (!is_string($value)) {
            throw new ValidationFailed("$key must be a string");
        }
        if ($maxLength !== null) {
            $value = trim($value);
            if (mb_strlen($value) > $maxLength) {
                throw new ValidationFailed("$key must be at most $maxLength characters");
            }
        }
        return $value;
    }

    /** @param array<string, mixed> $data */
    public static function uuid(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (!Uuid::isValid($value)) {
            throw new ValidationFailed("$key must be a valid id");
        }
        return strtolower($value);
    }

    public static function timestamp(string $dbValue): string
    {
        return str_replace(' ', 'T', $dbValue) . '+00:00';
    }

    /** @return array<string, mixed> */
    public static function folderJson(array $folder): array
    {
        return ['id' => $folder['id'], 'name' => $folder['name'], 'parent' => $folder['parent_id']];
    }

    /** @return array<string, mixed> */
    public static function noteSummaryJson(array $note): array
    {
        return ['id' => $note['id'], 'title' => $note['title'], 'folder' => $note['folder_id']];
    }

    /** @return array<string, mixed> */
    public static function noteJson(array $note): array
    {
        return self::noteSummaryJson($note) + ['body' => $note['body'], 'updated_at' => self::timestamp($note['updated_at'])];
    }
}

final class ValidationFailed extends RuntimeException
{
}

final class NotFound extends RuntimeException
{
}
