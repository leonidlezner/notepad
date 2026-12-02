<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\App;
use Notebook\Request;
use Notebook\Response;

/**
 * Base class for JSON API tests.
 *
 * - 'alice' is created and logged in before each test; 'bob' is created but not logged in
 *   (call loginAs('bob') to use a second session).
 * - api() sends a JSON request with the session cookie and its X-CSRF-Token.
 * - insertFolder()/insertNote() write rows straight into the database (owner, parent,
 *   timestamps), so tests can set up any state without going through the API.
 */
abstract class ApiTestCase extends AppTestCase
{
    protected const PASSWORD = 'secret-pass';
    protected const UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';
    protected const ISO_TIMESTAMP = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}\+00:00$/';

    protected App $app;
    protected int $aliceId;
    protected int $bobId;

    /** @var array<string, string> session cookie value by username */
    private array $cookies = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = $this->makeApp();
        $this->aliceId = $this->createUser('alice', self::PASSWORD)['id'];
        $this->bobId = $this->createUser('bob', self::PASSWORD)['id'];
        $this->loginAs('alice');
    }

    protected function tearDown(): void
    {
        unset($this->app);
        parent::tearDown();
    }

    /** Logs a user in through the real login form and remembers the session cookie. */
    protected function loginAs(string $username): string
    {
        $cookie = $this->login($this->app, $username, self::PASSWORD);
        $this->cookies[$username] = $cookie;
        return $cookie;
    }

    /**
     * Sends a JSON API request as $user (null = anonymous, no cookie, no CSRF header).
     * An array is sent as JSON; null sends '{}' for POST/PUT/PATCH and an empty body otherwise.
     *
     * @param array<string, mixed>|null $data
     */
    protected function api(string $method, string $path, ?array $data = null, ?string $user = 'alice'): Response
    {
        $method = strtoupper($method);
        $body = match (true) {
            $data === null => in_array($method, ['POST', 'PUT', 'PATCH'], true) ? '{}' : '',
            $data === [] => '{}',
            default => (string) json_encode($data),
        };
        $csrf = $user === null ? null : $this->csrfOf($user);
        return $this->rawApi($method, $path, $body, $user, $csrf);
    }

    /**
     * Sends a request with an exact body and CSRF header (null = header omitted).
     * Used for malformed JSON and for CSRF tests.
     */
    protected function rawApi(string $method, string $path, string $body, ?string $user = 'alice', ?string $csrf = null): Response
    {
        $headers = ['Content-Type' => 'application/json'];
        if ($csrf !== null) {
            $headers['X-CSRF-Token'] = $csrf;
        }
        $cookie = $user === null ? null : $this->cookieOf($user);
        $request = new Request(strtoupper($method), $path, $headers, $body, [], $this->cookieArray($cookie), $this->server([]));
        return $this->app->handle($request);
    }

    protected function csrfOf(string $user): string
    {
        return $this->csrfFor($this->cookieOf($user));
    }

    protected function cookieOf(string $user): string
    {
        if (!isset($this->cookies[$user])) {
            throw new \LogicException("$user is not logged in; call loginAs() first");
        }
        return $this->cookies[$user];
    }

    /** GETs a note as alice, asserts 200 and returns the decoded body (for its updated_at). @return array<string, mixed> */
    protected function loadNote(string $note): array
    {
        $response = $this->api('GET', "/api/notes/$note/");
        $this->assertSame(200, $response->status(), $response->body());
        return $response->decoded();
    }

    /** Asserts a JSON error body such as {"error": "not found"} with the given status. */
    protected function assertJsonError(Response $response, int $status, string $error): void
    {
        $this->assertSame($status, $response->status(), $response->body());
        $this->assertSame(['error' => $error], $response->decoded());
    }

    protected function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** Inserts a folder directly. Timestamps are optional ('Y-m-d H:i:s.u'); default NOW(6). */
    protected function insertFolder(string $name, ?string $parentId = null, ?int $ownerId = null, ?string $createdAt = null): string
    {
        $id = $this->uuid4();
        $this->pdo->prepare(
            'INSERT INTO folders (id, owner_id, parent_id, name, created_at) VALUES (?, ?, ?, ?, COALESCE(?, NOW(6)))'
        )->execute([$id, $ownerId ?? $this->aliceId, $parentId, $name, $createdAt]);
        return $id;
    }

    /** Inserts a note directly. Timestamps are optional ('Y-m-d H:i:s.u'); default NOW(6). */
    protected function insertNote(
        string $title = 'Untitled',
        ?string $folderId = null,
        ?int $ownerId = null,
        string $body = '',
        ?string $createdAt = null,
        ?string $updatedAt = null,
    ): string {
        $id = $this->uuid4();
        $this->pdo->prepare(
            'INSERT INTO notes (id, owner_id, folder_id, title, body, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, COALESCE(?, NOW(6)), COALESCE(?, NOW(6)))'
        )->execute([$id, $ownerId ?? $this->aliceId, $folderId, $title, $body, $createdAt, $updatedAt]);
        return $id;
    }

    /** Builds a chain of $length nested folders for alice and returns their ids, top first. */
    protected function insertFolderChain(int $length, ?int $ownerId = null): array
    {
        $ids = [];
        $parent = null;
        for ($i = 0; $i < $length; $i++) {
            $parent = $this->insertFolder("Level$i", $parent, $ownerId);
            $ids[] = $parent;
        }
        return $ids;
    }

    /** @return array<string, mixed>|null */
    protected function folderRow(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM folders WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    protected function noteRow(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM notes WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    protected function folderCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM folders')->fetchColumn();
    }

    protected function noteCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM notes')->fetchColumn();
    }
}
