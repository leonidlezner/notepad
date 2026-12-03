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
        $router->add('*', '/api/move/', $this->route(['POST' => $this->move(...)]));
        $router->add('*', '/api/delete/', $this->route(['POST' => $this->bulkDelete(...)]));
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
        $pdo = $this->app->pdo();
        $pdo->beginTransaction();
        try {
            $this->tree->lockOwner($owner);
            if ($parentId !== null) {
                $this->ownFolder($owner, $parentId);
            }
            if ($this->tree->depth($owner, $parentId) + 1 > Tree::MAX_DEPTH) {
                throw new ValidationFailed('folders can be nested at most ' . Tree::MAX_DEPTH . ' levels deep');
            }
            $id = $this->tree->createFolder($owner, $parentId, $name);
            $pdo->commit();
        } catch (\Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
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

    // ---------- Bulk ----------

    private const MAX_BULK_ITEMS = 1000;

    private function move(Request $request, int $owner): Response
    {
        $data = $this->body($request);
        [$folderIds, $noteIds] = $this->items($data);
        if (!array_key_exists('target', $data)) {
            throw new ValidationFailed('target is required');
        }
        $target = self::uuid($data, 'target');

        $pdo = $this->app->pdo();
        $pdo->beginTransaction();
        try {
            $this->tree->lockOwner($owner);
            [$parents, $folders, $notes] = $this->resolve($owner, $folderIds, $noteIds);
            if ($target !== null && !array_key_exists($target, $parents)) {
                throw new NotFound();
            }
            $this->checkMove($parents, $folderIds, $folders, $target);
            $folderMoves = array_values(array_filter($folders, fn (string $id): bool => $parents[$id] !== $target));
            $noteMoves = array_keys(array_filter($notes, fn (?string $folder): bool => $folder !== $target));
            $this->tree->setFolderParent($owner, $folderMoves, $target);
            $this->tree->setNoteFolder($owner, $noteMoves, $target);
            $pdo->commit();
        } catch (\Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
        return Response::json(['moved' => ['folders' => count($folderMoves), 'notes' => count($noteMoves)]]);
    }

    private function bulkDelete(Request $request, int $owner): Response
    {
        [$folderIds, $noteIds] = $this->items($this->body($request));
        $pdo = $this->app->pdo();
        $pdo->beginTransaction();
        try {
            $this->tree->lockOwner($owner);
            [, $folders, $notes] = $this->resolve($owner, $folderIds, $noteIds);
            $this->tree->deleteNotes($owner, array_keys($notes));
            $this->tree->deleteFolders($owner, $folders);
            $pdo->commit();
        } catch (\Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
        return Response::json(['deleted' => ['folders' => count($folders), 'notes' => count($notes)]]);
    }

    /**
     * @param array<string, mixed> $data
     * @return array{0: list<string>, 1: list<string>} folder ids and note ids, without duplicates
     */
    private function items(array $data): array
    {
        $items = $data['items'] ?? null;
        if (!is_array($items) || $items === [] || !array_is_list($items) || count($items) > self::MAX_BULK_ITEMS) {
            throw new ValidationFailed('items must be a list of 1 to ' . self::MAX_BULK_ITEMS . ' entries');
        }
        $folders = [];
        $notes = [];
        foreach ($items as $item) {
            if (!is_array($item) || !in_array($item['type'] ?? null, ['folder', 'note'], true)) {
                throw new ValidationFailed('each item needs a type of folder or note');
            }
            if (!Uuid::isValid($item['id'] ?? null)) {
                throw new ValidationFailed('each item needs a valid id');
            }
            $id = strtolower($item['id']);
            if ($item['type'] === 'folder') {
                $folders[$id] = true;
            } else {
                $notes[$id] = true;
            }
        }
        return [array_keys($folders), array_keys($notes)];
    }

    /**
     * Checks that everything exists and belongs to the owner, and drops items inside another selected folder.
     *
     * @param list<string> $folderIds
     * @param list<string> $noteIds
     * @return array{0: array<string, ?string>, 1: list<string>, 2: array<string, ?string>}
     *         all the owner's folders (id => parent), top-level folder ids, top-level notes (id => folder)
     */
    private function resolve(int $owner, array $folderIds, array $noteIds): array
    {
        $parents = [];
        foreach ($this->tree->folders($owner) as $folder) {
            $parents[$folder['id']] = $folder['parent_id'];
        }
        $notes = $this->tree->notesById($owner, $noteIds);
        foreach ($folderIds as $id) {
            if (!array_key_exists($id, $parents)) {
                throw new NotFound();
            }
        }
        if (count($notes) !== count($noteIds)) {
            throw new NotFound();
        }
        $selected = array_flip($folderIds);
        $insideSelected = function (?string $folderId) use ($parents, $selected): bool {
            $seen = [];
            while ($folderId !== null && !isset($seen[$folderId])) {
                if (isset($selected[$folderId])) {
                    return true;
                }
                $seen[$folderId] = true;
                $folderId = $parents[$folderId] ?? null;
            }
            return false;
        };
        $topFolders = array_values(array_filter($folderIds, fn (string $id): bool => !$insideSelected($parents[$id])));
        $topNotes = array_filter($notes, fn (?string $folder): bool => !$insideSelected($folder));
        return [$parents, $topFolders, $topNotes];
    }

    /**
     * Refuses cycles and too-deep nesting, in memory so the cost does not grow with the tree.
     *
     * @param array<string, ?string> $parents
     * @param list<string> $selectedIds
     * @param list<string> $folders top-level selected folders
     */
    private function checkMove(array $parents, array $selectedIds, array $folders, ?string $target): void
    {
        $selected = array_flip($selectedIds);
        $targetDepth = 0;
        $seen = [];
        for ($current = $target; $current !== null && !isset($seen[$current]); $current = $parents[$current] ?? null) {
            if (isset($selected[$current])) {
                throw new ValidationFailed('a folder cannot be moved into itself or its own subfolder');
            }
            $seen[$current] = true;
            $targetDepth++;
        }
        if ($folders === []) {
            return;
        }
        $children = [];
        foreach ($parents as $id => $parent) {
            $children[$parent ?? ''][] = $id;
        }
        foreach ($folders as $folder) {
            $height = 0;
            $level = [$folder];
            $visited = [];
            while ($level) {
                $height++;
                foreach ($level as $id) {
                    $visited[$id] = true;
                }
                $next = [];
                foreach ($level as $id) {
                    foreach ($children[$id] ?? [] as $child) {
                        if (!isset($visited[$child])) {
                            $next[] = $child;
                        }
                    }
                }
                $level = $next;
            }
            if ($targetDepth + $height > Tree::MAX_DEPTH) {
                throw new ValidationFailed('folders can be nested at most ' . Tree::MAX_DEPTH . ' levels deep');
            }
        }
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
