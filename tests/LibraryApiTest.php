<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\UserRepository;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The per-user Excalidraw library (docs/adr/0013-excalidraw-bundle.md): GET and PUT /api/library/ store the
 * library file's items as one JSON object per user (table user_libraries, migration 006).
 */
final class LibraryApiTest extends ApiTestCase
{
    private const ITEM = ['id' => 'item-1', 'status' => 'published', 'created' => 1, 'elements' => [['id' => 'r1', 'type' => 'rectangle']]];

    /** @param array<string, mixed> $body */
    private function putLibrary(array $body, ?string $user = 'alice'): \Notebook\Response
    {
        return $this->api('PUT', '/api/library/', $body, $user);
    }

    /** Validation failures answer 400 with a JSON error message (the wording is the controller's, not pinned here). */
    private function assertValidationError(\Notebook\Response $response): void
    {
        $this->assertSame(400, $response->status(), $response->body());
        $this->assertIsString($response->decoded()['error'] ?? null, $response->body());
    }

    /** The items the server returns for $user through GET (the storage format is not part of the contract). @return list<mixed> */
    private function libraryItemsOf(string $user = 'alice'): array
    {
        return $this->api('GET', '/api/library/', null, $user)->decoded()['libraryItems'];
    }

    public function testUserWithoutLibraryGetsEmptyList(): void
    {
        $response = $this->api('GET', '/api/library/');

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['libraryItems' => []], $response->decoded());
    }

    public function testPutStoresItemsAndReturnsThemInTheSameShape(): void
    {
        $response = $this->putLibrary(['libraryItems' => [self::ITEM]]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['libraryItems' => [self::ITEM]], $response->decoded());
        $this->assertSame([self::ITEM], $this->libraryItemsOf());
    }

    public function testGetReturnsWhatWasStored(): void
    {
        $this->putLibrary(['libraryItems' => [self::ITEM]]);

        $response = $this->api('GET', '/api/library/');

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['libraryItems' => [self::ITEM]], $response->decoded());
    }

    public function testPutReplacesThePreviousLibrary(): void
    {
        $this->putLibrary(['libraryItems' => [self::ITEM, ['id' => 'item-2', 'elements' => []]]]);

        $response = $this->putLibrary(['libraryItems' => [['id' => 'only', 'elements' => []]]]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['libraryItems' => [['id' => 'only', 'elements' => []]]], $this->api('GET', '/api/library/')->decoded());
    }

    public function testEmptyLibraryCanBeStored(): void
    {
        $this->putLibrary(['libraryItems' => [self::ITEM]]);

        $response = $this->putLibrary(['libraryItems' => []]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['libraryItems' => []], $this->api('GET', '/api/library/')->decoded());
    }

    public function testUnicodeIsKeptAsStored(): void
    {
        $item = ['id' => 'uni', 'name' => 'Grüße 日本語 ✓ 🙂', 'elements' => [['id' => 't', 'type' => 'text', 'text' => 'Größe']]];

        $response = $this->putLibrary(['libraryItems' => [$item]]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['libraryItems' => [$item]], $this->api('GET', '/api/library/')->decoded());
        $stored = (string) $this->pdo->query('SELECT body FROM user_libraries')->fetchColumn();
        $this->assertStringContainsString('Grüße 日本語 ✓ 🙂', $stored);
    }

    public function testLibraryOfAnotherUserIsNotVisibleOrChanged(): void
    {
        $this->putLibrary(['libraryItems' => [self::ITEM]], 'alice');
        $this->loginAs('bob');

        $bobsView = $this->api('GET', '/api/library/', null, 'bob');
        $this->assertSame(['libraryItems' => []], $bobsView->decoded(), 'bob sees no library of alice');

        $this->putLibrary(['libraryItems' => [['id' => 'bobs', 'elements' => []]]], 'bob');

        $this->assertSame(['libraryItems' => [self::ITEM]], $this->api('GET', '/api/library/', null, 'alice')->decoded());
        $this->assertSame(['libraryItems' => [['id' => 'bobs', 'elements' => []]]], $this->api('GET', '/api/library/', null, 'bob')->decoded());
    }

    public function testAnonymousRequestsGet401(): void
    {
        $get = $this->api('GET', '/api/library/', null, null);
        $put = $this->rawApi('PUT', '/api/library/', '{"libraryItems":[]}', null, null);

        $this->assertJsonError($get, 401, 'authentication required');
        $this->assertJsonError($put, 401, 'authentication required');
        $this->assertSame([], $this->libraryItemsOf());
    }

    public function testPutWithoutCsrfIsForbiddenAndChangesNothing(): void
    {
        $response = $this->rawApi('PUT', '/api/library/', '{"libraryItems":[]}', 'alice', null);

        $this->assertJsonError($response, 403, 'CSRF verification failed');
        $this->assertSame([], $this->libraryItemsOf());
    }

    public function testOtherMethodsGet405WithAllowHeader(): void
    {
        foreach (['POST', 'DELETE', 'PATCH'] as $method) {
            $response = $this->api($method, '/api/library/');
            $this->assertJsonError($response, 405, 'method not allowed');
            $this->assertSame('GET, PUT', $response->header('Allow'), $method);
        }
    }

    public function testMethodIsCheckedBeforeValidation(): void
    {
        $response = $this->rawApi('POST', '/api/library/', '{not json', 'alice', $this->csrfOf('alice'));

        $this->assertJsonError($response, 405, 'method not allowed');
    }

    public function testCsrfIsCheckedBeforeValidation(): void
    {
        $response = $this->rawApi('PUT', '/api/library/', '{not json', 'alice', null);

        $this->assertJsonError($response, 403, 'CSRF verification failed');
    }

    public function testAuthenticationIsCheckedBeforeValidation(): void
    {
        $response = $this->rawApi('PUT', '/api/library/', '{not json', null, null);

        $this->assertJsonError($response, 401, 'authentication required');
    }

    /** @return array<string, array{0: string}> */
    public static function badBodies(): array
    {
        return [
            'invalid JSON' => ['{not json'],
            'JSON list' => ['[]'],
            'JSON string' => ['"library"'],
            'JSON number' => ['42'],
            'JSON null' => ['null'],
            'missing libraryItems' => ['{}'],
            'libraryItems not a list' => ['{"libraryItems":"x"}'],
            'libraryItems an object' => ['{"libraryItems":{"id":"x","elements":[]}}'],
            'item not an object' => ['{"libraryItems":["x"]}'],
            'item a number' => ['{"libraryItems":[5]}'],
            'item null' => ['{"libraryItems":[null]}'],
            'item without id' => ['{"libraryItems":[{"elements":[]}]}'],
            'item with numeric id' => ['{"libraryItems":[{"id":5,"elements":[]}]}'],
            'item without elements' => ['{"libraryItems":[{"id":"x"}]}'],
            'item with elements as string' => ['{"libraryItems":[{"id":"x","elements":"rect"}]}'],
        ];
    }

    #[DataProvider('badBodies')]
    public function testInvalidBodyIsBadRequestAndChangesNothing(string $body): void
    {
        $this->putLibrary(['libraryItems' => [self::ITEM]]);

        $response = $this->rawApi('PUT', '/api/library/', $body, 'alice', $this->csrfOf('alice'));

        $this->assertValidationError($response);
        $this->assertSame([self::ITEM], $this->libraryItemsOf(), 'the previous library is kept');
    }

    public function testMoreThan5000ItemsIsBadRequest(): void
    {
        $items = [];
        for ($i = 0; $i <= 5000; $i++) {
            $items[] = ['id' => "i$i", 'elements' => []];
        }

        $response = $this->putLibrary(['libraryItems' => $items]);

        $this->assertValidationError($response);
        $this->assertSame([], $this->libraryItemsOf());
    }

    public function testExactly5000ItemsIsAccepted(): void
    {
        $items = [];
        for ($i = 0; $i < 5000; $i++) {
            $items[] = ['id' => "i$i", 'elements' => []];
        }

        $response = $this->putLibrary(['libraryItems' => $items]);

        $this->assertSame(200, $response->status(), substr($response->body(), 0, 300));
        $this->assertCount(5000, $response->decoded()['libraryItems']);
    }

    public function testDeletingTheUserRemovesTheirLibraryOnly(): void
    {
        $this->putLibrary(['libraryItems' => [self::ITEM]], 'alice');
        $bob = (new UserRepository($this->pdo))->create('bob2', 'secret-pass')['id'];
        $this->pdo->prepare('INSERT INTO user_libraries (user_id, body, updated_at) VALUES (?, ?, NOW(6))')
            ->execute([$bob, '{"libraryItems":[]}']);

        (new UserRepository($this->pdo))->delete($this->aliceId);

        $count = fn (int $user): int => (int) $this->pdo->query("SELECT COUNT(*) FROM user_libraries WHERE user_id = $user")->fetchColumn();
        $this->assertSame(0, $count($this->aliceId));
        $this->assertSame(1, $count($bob));
    }
}
