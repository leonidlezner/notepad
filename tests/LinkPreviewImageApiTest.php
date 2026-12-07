<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\App;
use Notebook\LinkPreview\PageFetcher;
use Notebook\Response;

/**
 * GET /api/link-preview/image/<uuid>/ (ADR 0015, image part): the stored JPEG of the signed-in owner. Login (401), then
 * method (405, only GET), then the lookup: a missing id, an invalid id and another user's image all give the same 404
 * JSON. The 200 is cacheable privately for a year (it overrides the global no-store); every other response is no-store.
 * The transport here throws: the route must never fetch anything.
 */
final class LinkPreviewImageApiTest extends ApiTestCase
{
    private const JPEG = "\xFF\xD8\xFF\xE0jpeg-bytes-for-alice\xFF\xD9";

    protected function setUp(): void
    {
        parent::setUp();
        $fetcher = new PageFetcher(
            resolver: static fn (string $host): array => throw new \LogicException('no DNS in this test'),
            transport: static fn (string $url, array $options): never => throw new \LogicException("no request in this test: $url"),
        );
        $this->app = new App($this->pdo, $GLOBALS['NOTEBOOK_TEST_DB_CONFIG'], $fetcher);
    }

    private function storeImage(int $owner, string $data = self::JPEG): string
    {
        $id = $this->uuid4();
        $this->pdo->prepare("INSERT INTO link_preview_images (id, owner_id, mime, data, created_at) VALUES (?, ?, 'image/jpeg', ?, NOW(6))")
            ->execute([$id, $owner, $data]);
        return $id;
    }

    private function path(string $id): string
    {
        return "/api/link-preview/image/$id/";
    }

    public function testOwnerGetsTheJpegWithCacheAndNosniffHeaders(): void
    {
        $id = $this->storeImage($this->aliceId);

        $response = $this->api('GET', $this->path($id));

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(self::JPEG, $response->body());
        $this->assertSame('image/jpeg', $response->header('Content-Type'));
        $this->assertSame('nosniff', $response->header('X-Content-Type-Options'));
        $cache = (string) $response->header('Cache-Control');
        $this->assertStringContainsString('private', $cache);
        $this->assertStringContainsString('max-age=31536000', $cache);
        $this->assertStringContainsString('immutable', $cache);
        $this->assertStringNotContainsString('no-store', $cache, 'the image route overrides the global no-store');
    }

    public function testSecurityHeadersStillApplyToTheImage(): void
    {
        $id = $this->storeImage($this->aliceId);

        $response = $this->api('GET', $this->path($id));

        $this->assertSame('DENY', $response->header('X-Frame-Options'));
        $this->assertStringContainsString("img-src 'self' data:", (string) $response->header('Content-Security-Policy'));
    }

    public function testAnonymousRequestIsUnauthorizedJson(): void
    {
        $response = $this->api('GET', $this->path($this->uuid4()), null, null);

        $this->assertSame(401, $response->status(), $response->body());
        $this->assertIsString($response->decoded()['error'] ?? null);
        $this->assertSame('no-store', $response->header('Cache-Control'));
    }

    public function testOnlyGetIsAllowed(): void
    {
        $id = $this->uuid4();

        foreach (['POST', 'PUT', 'DELETE', 'PATCH'] as $method) {
            $response = $this->api($method, $this->path($id));

            $this->assertSame(405, $response->status(), $method);
            $this->assertIsString($response->decoded()['error'] ?? null, $method);
            $this->assertSame('GET', $response->header('Allow'), $method);
        }
    }

    public function testMissingImageIsNotFoundJson(): void
    {
        $response = $this->api('GET', $this->path($this->uuid4()));

        $this->assertSame(404, $response->status(), $response->body());
        $this->assertIsString($response->decoded()['error'] ?? null);
        $this->assertSame('application/json', $response->header('Content-Type'));
        $this->assertSame('no-store', $response->header('Cache-Control'));
    }

    /** @return iterable<string, array{0: string}> */
    public static function invalidIds(): iterable
    {
        yield 'not a uuid' => ['not-a-uuid'];
        yield 'too short' => ['3f2c9a1e-7b4d-4e8a-9c2b'];
        yield 'sql injection' => ["1'%20OR%20'1'='1"];
        yield 'path traversal' => ['..%2F..%2Fetc%2Fpasswd'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidIds')]
    public function testInvalidIdIsNotFoundJson(string $id): void
    {
        $response = $this->api('GET', "/api/link-preview/image/$id/");

        $this->assertSame(404, $response->status(), $response->body());
        $this->assertIsString($response->decoded()['error'] ?? null);
    }

    public function testAnotherUsersImageIsNotFoundExactlyLikeAMissingOne(): void
    {
        $aliceImage = $this->storeImage($this->aliceId);
        $this->loginAs('bob');

        $other = $this->api('GET', $this->path($aliceImage), null, 'bob');
        $missing = $this->api('GET', $this->path($this->uuid4()), null, 'bob');

        $this->assertSame(404, $other->status(), $other->body());
        $this->assertSame($missing->status(), $other->status());
        $this->assertSame($missing->body(), $other->body(), 'the same body, so ids cannot be probed');
        $this->assertStringNotContainsString("\xFF\xD8", $other->body());
    }

    public function testOtherApiRoutesStayNoStore(): void
    {
        $id = $this->storeImage($this->aliceId);
        $this->api('GET', $this->path($id));

        $this->assertSame('no-store', $this->api('GET', '/api/tree/')->header('Cache-Control'));
    }
}
