<?php

declare(strict_types=1);

namespace Notebook\Tests\LinkPreview;

use Notebook\LinkPreview\ImageRepository;
use Notebook\Tests\DatabaseTestCase;
use Notebook\Tests\TestUsers;

/**
 * ImageRepository (table link_preview_images, migrations/009_link_preview_images.sql, ADR 0015 image part):
 * owner-scoped storage of processed preview images, a quota of 500 per owner, and cleanup of images that are older
 * than N days (7 by default) and referenced by no note body of the owner (live or binned).
 */
final class ImageRepositoryTest extends DatabaseTestCase
{
    private const JPEG = "\xFF\xD8\xFF\xE0fake-jpeg-bytes\xFF\xD9";

    private function repository(): ImageRepository
    {
        return new ImageRepository($this->pdo);
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** Inserts an image $days days old (0 = now) and returns its id. */
    private function image(int $owner, int $days = 0, string $data = self::JPEG): string
    {
        $id = $this->uuid();
        $age = $days === 0 ? 'NOW(6)' : "NOW(6) - INTERVAL $days DAY";
        $this->pdo->prepare("INSERT INTO link_preview_images (id, owner_id, mime, data, created_at) VALUES (?, ?, 'image/jpeg', ?, $age)")
            ->execute([$id, $owner, $data]);
        return $id;
    }

    /** Inserts a feed note whose body mentions the image id (as a feed entry's preview does). */
    private function noteReferencing(int $owner, string $imageId, ?string $deletedAt = null): void
    {
        $body = json_encode(['type' => 'feed', 'version' => 1, 'entries' => [[
            'id' => 'e1', 'text' => 'Read https://example.org/a', 'created_at' => '2026-01-01T10:00:00Z',
            'preview' => ['url' => 'https://example.org/a', 'title' => 'T', 'description' => '', 'site' => 'example.org', 'image' => $imageId],
        ]]], JSON_THROW_ON_ERROR);
        $this->pdo->prepare('INSERT INTO notes (id, owner_id, folder_id, title, body, type, created_at, updated_at, deleted_at)
            VALUES (?, ?, NULL, ?, ?, ?, NOW(6), NOW(6), ?)')
            ->execute([$this->uuid(), $owner, 'Ideas', $body, 'feed', $deletedAt]);
    }

    private function exists(string $id): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM link_preview_images WHERE id = ?');
        $stmt->execute([$id]);
        return (int) $stmt->fetchColumn() === 1;
    }

    private function alice(): int
    {
        return TestUsers::insert($this->pdo, 'alice', 'pw');
    }

    private function bob(): int
    {
        return TestUsers::insert($this->pdo, 'bob', 'pw');
    }

    public function testStoreReturnsAUuidAndFindReturnsTheMimeAndData(): void
    {
        $owner = $this->alice();

        $id = $this->repository()->store($owner, 'image/jpeg', self::JPEG);

        $this->assertIsString($id);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id);
        $this->assertSame(['mime' => 'image/jpeg', 'data' => self::JPEG], $this->repository()->find($owner, $id));
    }

    public function testFindIsNullForAnotherOwner(): void
    {
        $alice = $this->alice();
        $bob = $this->bob();
        $id = $this->repository()->store($alice, 'image/jpeg', self::JPEG);

        $this->assertNull($this->repository()->find($bob, $id));
    }

    public function testFindIsNullForMissingAndInvalidIds(): void
    {
        $alice = $this->alice();

        $this->assertNull($this->repository()->find($alice, $this->uuid()));
        $this->assertNull($this->repository()->find($alice, 'not-a-uuid'));
        $this->assertNull($this->repository()->find($alice, ''));
    }

    public function testStoreRefusesWhenTheOwnerHasFiveHundredImages(): void
    {
        $alice = $this->alice();
        for ($i = 0; $i < 500; $i++) {
            $this->image($alice);
        }

        $this->assertNull($this->repository()->store($alice, 'image/jpeg', self::JPEG));
    }

    public function testStoreAllowsTheFiveHundredthImage(): void
    {
        $alice = $this->alice();
        for ($i = 0; $i < 499; $i++) {
            $this->image($alice);
        }

        $this->assertIsString($this->repository()->store($alice, 'image/jpeg', self::JPEG));
    }

    public function testQuotaIsPerOwner(): void
    {
        $alice = $this->alice();
        $bob = $this->bob();
        for ($i = 0; $i < 500; $i++) {
            $this->image($alice);
        }

        $this->assertIsString($this->repository()->store($bob, 'image/jpeg', self::JPEG));
    }

    public function testCleanupDeletesOldUnreferencedImages(): void
    {
        $alice = $this->alice();
        $old = $this->image($alice, 8);

        $deleted = $this->repository()->deleteUnused($alice);

        $this->assertSame(1, $deleted);
        $this->assertFalse($this->exists($old));
    }

    public function testCleanupReturnsTheCount(): void
    {
        $alice = $this->alice();
        $this->image($alice, 9);
        $this->image($alice, 10);
        $this->image($alice, 30);

        $this->assertSame(3, $this->repository()->deleteUnused($alice));
    }

    public function testCleanupKeepsImagesYoungerThanSevenDays(): void
    {
        $alice = $this->alice();
        $young = $this->image($alice, 6);
        $fresh = $this->image($alice);

        $this->assertSame(0, $this->repository()->deleteUnused($alice));
        $this->assertTrue($this->exists($young));
        $this->assertTrue($this->exists($fresh));
    }

    public function testCleanupKeepsOldImagesReferencedByALiveNote(): void
    {
        $alice = $this->alice();
        $old = $this->image($alice, 30);
        $this->noteReferencing($alice, $old);

        $this->assertSame(0, $this->repository()->deleteUnused($alice));
        $this->assertTrue($this->exists($old));
    }

    public function testCleanupKeepsOldImagesReferencedByABinnedNote(): void
    {
        $alice = $this->alice();
        $old = $this->image($alice, 30);
        $this->noteReferencing($alice, $old, '2026-02-01 10:00:00.000000');

        $this->assertSame(0, $this->repository()->deleteUnused($alice));
        $this->assertTrue($this->exists($old));
    }

    public function testCleanupIgnoresReferencesFromAnotherOwner(): void
    {
        $alice = $this->alice();
        $bob = $this->bob();
        $old = $this->image($alice, 30);
        $this->noteReferencing($bob, $old);

        $this->assertSame(1, $this->repository()->deleteUnused($alice));
        $this->assertFalse($this->exists($old), 'only the owner\'s own notes protect an image');
    }

    public function testCleanupNeverTouchesAnotherOwnersImages(): void
    {
        $alice = $this->alice();
        $bob = $this->bob();
        $bobsOld = $this->image($bob, 30);

        $this->repository()->deleteUnused($alice);

        $this->assertTrue($this->exists($bobsOld));
    }

    public function testCleanupAgeCanBeChanged(): void
    {
        $alice = $this->alice();
        $twoDays = $this->image($alice, 2);

        $this->assertSame(0, $this->repository()->deleteUnused($alice));
        $this->assertSame(1, $this->repository()->deleteUnused($alice, 1));
        $this->assertFalse($this->exists($twoDays));
    }

    public function testStoreRefusesAnImageThatWouldExceedTheByteQuota(): void
    {
        $owner = $this->alice();

        $this->assertNull($this->repository()->store($owner, 'image/jpeg', str_repeat('a', 51 * 1024 * 1024)));
    }
}
