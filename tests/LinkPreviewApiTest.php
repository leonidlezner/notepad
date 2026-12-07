<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\App;
use Notebook\LinkPreview\PageFetcher;
use Notebook\Response;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * POST /api/link-preview/ {"url": ...} (docs/issues/feed-document.md, ADR 0015): login, CSRF, method, validation, then
 * the fetch of the page and, when it has a title and an image URL, of the image. The App gets a PageFetcher built from an
 * injected resolver and transport (new App($pdo, $config, $fetcher)), so no test opens a socket. The transport answers per
 * URL: $answers[url] when set, else $answer (the page). A failed fetch is 200 with empty strings, never an error.
 */
final class LinkPreviewApiTest extends ApiTestCase
{
    private const PATH = '/api/link-preview/';
    private const PAGE = '<html><head><title>Plain title</title><meta property="og:title" content="Social &amp; title">'
        . '<meta property="og:description" content="About it"><meta property="og:site_name" content="Example News"></head></html>';
    private const PAGE_WITH_IMAGE = '<html><head><meta property="og:title" content="Social &amp; title">'
        . '<meta property="og:description" content="About it"><meta property="og:site_name" content="Example News">'
        . '<meta property="og:image" content="https://example.com/pic.png"></head></html>';
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';
    private const TWO_MEGABYTES = 2 * 1024 * 1024;

    /** @var list<array{0: string, 1: array<string, mixed>}> every transport call: [url, options] */
    private array $calls = [];

    /** @var null|array{status: int, headers: array<string, string>, body: string} canned answer for URLs without an entry in $answers; null = network failure */
    private ?array $answer = null;

    /** @var array<string, null|array{status: int, headers: array<string, string>, body: string}> canned answers per URL */
    private array $answers = [];

    /** @var list<string> addresses the resolver returns for every host */
    private array $addresses = ['93.184.216.34'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->answer = ['status' => 200, 'headers' => ['content-type' => 'text/html; charset=utf-8'], 'body' => self::PAGE];
        $this->app = $this->appWithFetcher();
    }

    private function appWithFetcher(): App
    {
        $fetcher = new PageFetcher(
            resolver: fn (string $host): array => $this->addresses,
            transport: function (string $url, array $options): ?array {
                $this->calls[] = [$url, $options];
                return array_key_exists($url, $this->answers) ? $this->answers[$url] : $this->answer;
            },
        );
        return new App($this->pdo, $GLOBALS['NOTEBOOK_TEST_DB_CONFIG'], $fetcher);
    }

    /** @return list<string> the URLs the transport was asked for */
    private function requested(): array
    {
        return array_column($this->calls, 0);
    }

    private function png(): string
    {
        $image = imagecreatetruecolor(300, 200);
        imagefill($image, 0, 0, imagecolorallocate($image, 0, 128, 255));
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function image(string $bytes, string $type = 'image/png'): array
    {
        return ['status' => 200, 'headers' => ['content-type' => $type], 'body' => $bytes];
    }

    /** @param array<string, mixed> $body */
    private function preview(array $body, ?string $user = 'alice'): Response
    {
        return $this->api('POST', self::PATH, $body, $user);
    }

    private function allEmpty(): array
    {
        return ['title' => '', 'description' => '', 'site' => '', 'image' => ''];
    }

    private function insertImage(int $owner, int $days, string $data = 'JPEGBYTES'): string
    {
        $id = $this->uuid4();
        $this->pdo->prepare("INSERT INTO link_preview_images (id, owner_id, mime, data, created_at) VALUES (?, ?, 'image/jpeg', ?, NOW(6) - INTERVAL $days DAY)")
            ->execute([$id, $owner, $data]);
        return $id;
    }

    private function imageRowCount(int $owner): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM link_preview_images WHERE owner_id = ?');
        $stmt->execute([$owner]);
        return (int) $stmt->fetchColumn();
    }

    public function testAnonymousRequestIsUnauthorized(): void
    {
        $response = $this->preview(['url' => 'https://example.com/'], null);

        $this->assertSame(401, $response->status(), $response->body());
        $this->assertIsString($response->decoded()['error'] ?? null);
        $this->assertSame([], $this->requested());
    }

    public function testMissingCsrfTokenIsForbidden(): void
    {
        $response = $this->rawApi('POST', self::PATH, '{"url":"https://example.com/"}', 'alice', null);

        $this->assertSame(403, $response->status(), $response->body());
        $this->assertSame([], $this->requested());
    }

    public function testOnlyPostIsAllowed(): void
    {
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $response = $this->api($method, self::PATH, ['url' => 'https://example.com/']);

            $this->assertSame(405, $response->status(), $method);
            $this->assertIsString($response->decoded()['error'] ?? null, $method);
        }
        $this->assertSame([], $this->requested());
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function invalidBodies(): iterable
    {
        yield 'no url' => [[]];
        yield 'url not a string' => [['url' => 42]];
        yield 'url is a list' => [['url' => ['https://example.com/']]];
        yield 'too long' => [['url' => 'https://example.com/' . str_repeat('a', 2049)]];
        yield 'relative' => [['url' => '/path/only']];
        yield 'no scheme' => [['url' => 'example.com/page']];
        yield 'ftp' => [['url' => 'ftp://example.com/file']];
        yield 'file' => [['url' => 'file:///etc/passwd']];
        yield 'mailto' => [['url' => 'mailto:someone@example.com']];
        yield 'javascript' => [['url' => 'javascript:alert(1)']];
        yield 'credentials' => [['url' => 'https://user:secret@example.com/']];
        yield 'percent-encoded host' => [['url' => 'http://%61.example.com/']];
        yield 'unicode host' => [['url' => 'http://ä.example.com/']];
        yield 'odd port' => [['url' => 'https://example.com:8443/']];
        yield 'empty string' => [['url' => '']];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('invalidBodies')]
    public function testInvalidUrlIsBadRequestAndNothingIsFetched(array $body): void
    {
        $response = $this->preview($body);

        $this->assertSame(400, $response->status(), $response->body());
        $this->assertIsString($response->decoded()['error'] ?? null);
        $this->assertSame([], $this->requested(), 'validation happens before any fetch');
    }

    public function testDefaultPortsAreAccepted(): void
    {
        $this->assertSame(200, $this->preview(['url' => 'http://example.com:80/a'])->status());
        $this->assertSame(200, $this->preview(['url' => 'https://example.com:443/b'])->status());
    }

    public function testMaximumLengthIsAccepted(): void
    {
        $url = 'https://example.com/' . str_repeat('a', 2048 - strlen('https://example.com/'));

        $response = $this->preview(['url' => $url]);

        $this->assertSame(200, $response->status(), $response->body());
    }

    public function testAnswerHasTitleDescriptionSiteAndImageAsPlainText(): void
    {
        $response = $this->preview(['url' => 'https://example.com/a']);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['title' => 'Social & title', 'description' => 'About it', 'site' => 'Example News', 'image' => ''], $response->decoded());
        $this->assertSame(['https://example.com/a'], $this->requested());
    }

    public function testFailedFetchAnswersOkWithEmptyStrings(): void
    {
        $this->answer = null;

        $response = $this->preview(['url' => 'https://example.com/a']);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame($this->allEmpty(), $response->decoded());
    }

    public function testNonHtmlAnswersOkWithEmptyStrings(): void
    {
        $this->answer = ['status' => 200, 'headers' => ['content-type' => 'application/pdf'], 'body' => '%PDF'];

        $response = $this->preview(['url' => 'https://example.com/doc.pdf']);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame($this->allEmpty(), $response->decoded());
    }

    public function testPrivateAddressAnswersOkWithoutRequesting(): void
    {
        $this->addresses = ['10.0.0.5'];

        $response = $this->preview(['url' => 'https://intranet.example.com/']);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame($this->allEmpty(), $response->decoded());
        $this->assertSame([], $this->requested());
    }

    public function testPageWithOnlyATitleElementAnswersAllEmpty(): void
    {
        $this->answer = ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<html><head><title>Plain only</title></head></html>'];

        $response = $this->preview(['url' => 'https://example.com/plain']);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame($this->allEmpty(), $response->decoded());
    }

    public function testPageWithoutTitleAnswersAllEmptyEvenWithAnImage(): void
    {
        $this->answer = ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<meta property="og:image" content="https://example.com/pic.png">'];

        $response = $this->preview(['url' => 'https://example.com/notitle']);

        $this->assertSame($this->allEmpty(), $response->decoded());
        $this->assertSame(['https://example.com/notitle'], $this->requested(), 'no image is downloaded for a page without a title');
    }

    public function testImageIsDownloadedProcessedStoredAndAnsweredById(): void
    {
        $this->answer = ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => self::PAGE_WITH_IMAGE];
        $this->answers['https://example.com/pic.png'] = $this->image($this->png());

        $response = $this->preview(['url' => 'https://example.com/a']);

        $this->assertSame(200, $response->status(), $response->body());
        $decoded = $response->decoded();
        $this->assertSame(['title', 'description', 'site', 'image'], array_keys($decoded));
        $this->assertSame('Social & title', $decoded['title']);
        $this->assertMatchesRegularExpression(self::UUID, $decoded['image']);
        $this->assertSame(['https://example.com/a', 'https://example.com/pic.png'], $this->requested());

        $stmt = $this->pdo->prepare('SELECT owner_id, mime, data FROM link_preview_images WHERE id = ?');
        $stmt->execute([$decoded['image']]);
        $row = $stmt->fetch();
        $this->assertNotFalse($row, 'the image is stored');
        $this->assertSame($this->aliceId, (int) $row['owner_id']);
        $this->assertSame('image/jpeg', $row['mime']);
        $this->assertSame("\xFF\xD8\xFF", substr((string) $row['data'], 0, 3), 'stored as a JPEG');
    }

    public function testRelativeImageUrlIsResolvedAgainstThePage(): void
    {
        $this->answer = ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<meta property="og:title" content="T"><meta property="og:image" content="/img/p.png">'];
        $this->answers['https://example.com/img/p.png'] = $this->image($this->png());

        $response = $this->preview(['url' => 'https://example.com/a']);

        $this->assertSame('https://example.com/img/p.png', $this->requested()[1] ?? null);
        $this->assertMatchesRegularExpression(self::UUID, $response->decoded()['image']);
    }

    public function testImageRequestGetsTheSizeLimitAndAtMostSixSeconds(): void
    {
        $this->answer = ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => self::PAGE_WITH_IMAGE];
        $this->answers['https://example.com/pic.png'] = $this->image($this->png());

        $this->preview(['url' => 'https://example.com/a']);

        $this->assertCount(2, $this->calls);
        $this->assertSame(self::TWO_MEGABYTES, $this->calls[1][1]['maxBytes']);
        $this->assertGreaterThan(0.0, $this->calls[1][1]['timeout']);
        $this->assertLessThanOrEqual(6.0, $this->calls[1][1]['timeout'], 'the page and the image share one 6 s deadline');
    }

    public function testNonHttpImageUrlIsNotRequested(): void
    {
        $this->answer = ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<meta property="og:title" content="T"><meta property="og:image" content="javascript:alert(1)">'];

        $response = $this->preview(['url' => 'https://example.com/a']);

        $this->assertSame(['https://example.com/a'], $this->requested());
        $this->assertSame('', $response->decoded()['image']);
    }

    public function testFailedImageDownloadKeepsTheTextAndGivesEmptyImage(): void
    {
        $this->answer = ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => self::PAGE_WITH_IMAGE];
        $this->answers['https://example.com/pic.png'] = ['status' => 404, 'headers' => [], 'body' => ''];

        $response = $this->preview(['url' => 'https://example.com/a']);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['title' => 'Social & title', 'description' => 'About it', 'site' => 'Example News', 'image' => ''], $response->decoded());
    }

    public function testImageOfAWrongTypeGivesEmptyImage(): void
    {
        $this->answer = ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => self::PAGE_WITH_IMAGE];
        $this->answers['https://example.com/pic.png'] = $this->image('<svg xmlns="http://www.w3.org/2000/svg"></svg>', 'image/svg+xml');

        $response = $this->preview(['url' => 'https://example.com/a']);

        $this->assertSame('', $response->decoded()['image']);
        $this->assertSame('Social & title', $response->decoded()['title']);
    }

    public function testCorruptImageGivesEmptyImage(): void
    {
        $this->answer = ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => self::PAGE_WITH_IMAGE];
        $this->answers['https://example.com/pic.png'] = $this->image("\x89PNG\r\n\x1a\nnot really a png");

        $response = $this->preview(['url' => 'https://example.com/a']);

        $this->assertSame('', $response->decoded()['image']);
    }

    public function testImageOverTwoMegabytesGivesEmptyImage(): void
    {
        $this->answer = ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => self::PAGE_WITH_IMAGE];
        $this->answers['https://example.com/pic.png'] = $this->image($this->png() . str_repeat("\0", self::TWO_MEGABYTES));

        $response = $this->preview(['url' => 'https://example.com/a']);

        $this->assertSame('', $response->decoded()['image']);
    }

    public function testFullImageQuotaGivesEmptyImageButKeepsTheCard(): void
    {
        for ($i = 0; $i < 500; $i++) {
            $this->insertImage($this->aliceId, 0);
        }
        $this->answer = ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => self::PAGE_WITH_IMAGE];
        $this->answers['https://example.com/pic.png'] = $this->image($this->png());

        $response = $this->preview(['url' => 'https://example.com/a']);

        $this->assertSame('', $response->decoded()['image']);
        $this->assertSame('Social & title', $response->decoded()['title']);
    }

    public function testOldUnusedImagesOfTheUserAreDeletedOnItsNextRequest(): void
    {
        $aliceOld = $this->insertImage($this->aliceId, 8);
        $bobOld = $this->insertImage($this->bobId, 8);

        $response = $this->preview(['url' => 'https://example.com/a']);

        $this->assertSame(200, $response->status(), $response->body());
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM link_preview_images WHERE id = ?');
        $stmt->execute([$aliceOld]);
        $this->assertSame(0, (int) $stmt->fetchColumn(), 'alice\'s old unused image is deleted');
        $stmt->execute([$bobOld]);
        $this->assertSame(1, (int) $stmt->fetchColumn(), 'bob\'s image is not touched');
    }

    public function testOldImagesStillReferencedByANoteAreKept(): void
    {
        $old = $this->insertImage($this->aliceId, 30);
        $body = json_encode(['type' => 'feed', 'version' => 1, 'entries' => [['id' => 'e', 'text' => 'x', 'created_at' => '2026-01-01T10:00:00Z', 'preview' => ['image' => $old]]]], JSON_THROW_ON_ERROR);
        $this->insertNote('Ideas', null, $this->aliceId, $body, null, null, 'feed');

        $this->preview(['url' => 'https://example.com/a']);

        $this->assertSame(1, $this->imageRowCount($this->aliceId));
    }

    public function testRateLimitIsPerUserAtThirtyPerMinute(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->assertSame(200, $this->preview(['url' => "https://example.com/$i"])->status(), "request $i");
        }

        $response = $this->preview(['url' => 'https://example.com/31']);

        $this->assertSame(429, $response->status(), $response->body());
        $this->assertIsString($response->decoded()['error'] ?? null);
        $this->assertSame(30, count($this->calls), 'the limited request is not fetched');
    }

    public function testOtherUsersRequestsDoNotCountAgainstTheLimit(): void
    {
        $this->loginAs('bob');
        for ($i = 1; $i <= 30; $i++) {
            $this->preview(['url' => "https://example.com/alice$i"]);
        }

        $response = $this->preview(['url' => 'https://example.com/bob'], 'bob');

        $this->assertSame(200, $response->status(), $response->body());
    }
}
