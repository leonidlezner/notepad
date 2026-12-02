<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Response;

/**
 * Shared helpers for the bulk endpoints (POST /api/move/ and POST /api/delete/).
 *
 * - item()/move()/delete() build the request bodies from the contract.
 * - bulkInsertFolders()/bulkInsertNotes() insert many rows with one statement, so large fixtures stay cheap.
 * - statementCount() reads the session 'Questions' counter (SQL statements sent by this connection).
 */
abstract class BulkApiTestCase extends ApiTestCase
{
    protected const MOVE_URL = '/api/move/';
    protected const DELETE_URL = '/api/delete/';
    protected const OLD_TIMESTAMP = '2020-01-01 00:00:00.000000';

    /** Positive control: a valid move must succeed, so a 404 from a missing route cannot satisfy a negative test. */
    protected function assertMoveEndpointLive(): void
    {
        $control = $this->insertNote('Control');
        $response = $this->move([$this->item('note', $control)], null);
        $this->assertSame(200, $response->status(), 'control: POST ' . self::MOVE_URL . ' must exist: ' . $response->body());
    }

    /** Positive control: a valid delete must succeed, so a 404 from a missing route cannot satisfy a negative test. */
    protected function assertDeleteEndpointLive(): void
    {
        $control = $this->insertNote('Control');
        $response = $this->delete([$this->item('note', $control)]);
        $this->assertSame(200, $response->status(), 'control: POST ' . self::DELETE_URL . ' must exist: ' . $response->body());
    }

    /** @return array{type: string, id: string} */
    protected function item(string $type, string $id): array
    {
        return ['type' => $type, 'id' => $id];
    }

    /** @param list<array<string, mixed>> $items */
    protected function move(array $items, ?string $target, ?string $user = 'alice'): Response
    {
        return $this->api('POST', self::MOVE_URL, ['items' => $items, 'target' => $target], $user);
    }

    /** @param list<array<string, mixed>> $items */
    protected function delete(array $items, ?string $user = 'alice'): Response
    {
        return $this->api('POST', self::DELETE_URL, ['items' => $items], $user);
    }

    /**
     * Inserts a chain of $length nested folders for $ownerId in one statement.
     * Returns the ids, top first.
     *
     * @return list<string>
     */
    protected function buildChain(int $length, ?int $ownerId = null): array
    {
        $ids = [];
        $parent = null;
        $rows = [];
        for ($i = 0; $i < $length; $i++) {
            $id = $this->uuid4();
            $rows[] = ['id' => $id, 'parent' => $parent, 'name' => "Level$i"];
            $ids[] = $id;
            $parent = $id;
        }
        $this->bulkInsertFolders($rows, $ownerId);
        return $ids;
    }

    /**
     * @param list<array{id: string, parent: ?string, name: string}> $rows
     */
    protected function bulkInsertFolders(array $rows, ?int $ownerId = null): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            $marks = implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, NOW(6))'));
            $params = [];
            foreach ($chunk as $row) {
                array_push($params, $row['id'], $ownerId ?? $this->aliceId, $row['parent'], $row['name']);
            }
            $this->pdo->prepare("INSERT INTO folders (id, owner_id, parent_id, name, created_at) VALUES $marks")
                ->execute($params);
        }
    }

    /**
     * Inserts $count notes in one statement per 500 rows. Returns their ids.
     *
     * @return list<string>
     */
    protected function bulkInsertNotes(int $count, ?string $folderId = null, ?int $ownerId = null): array
    {
        $ids = [];
        for ($offset = 0; $offset < $count; $offset += 500) {
            $size = min(500, $count - $offset);
            $marks = implode(', ', array_fill(0, $size, '(?, ?, ?, ?, ?, NOW(6), NOW(6))'));
            $params = [];
            for ($i = 0; $i < $size; $i++) {
                $id = $this->uuid4();
                $ids[] = $id;
                array_push($params, $id, $ownerId ?? $this->aliceId, $folderId, 'N' . ($offset + $i), '');
            }
            $this->pdo->prepare(
                "INSERT INTO notes (id, owner_id, folder_id, title, body, created_at, updated_at) VALUES $marks"
            )->execute($params);
        }
        return $ids;
    }

    /** Number of SQL statements this connection has sent so far (the SHOW itself is not counted by callers). */
    protected function statementCount(): int
    {
        $row = $this->pdo->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(\PDO::FETCH_NUM);
        return (int) $row[1];
    }

    /** @return array<string, ?string> folder id => parent id, for every folder in the database */
    protected function folderParents(): array
    {
        return $this->pdo->query('SELECT id, parent_id FROM folders ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    /** @return array<string, ?string> note id => folder id, for every note in the database */
    protected function noteFolders(): array
    {
        return $this->pdo->query('SELECT id, folder_id FROM notes ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR);
    }
}
