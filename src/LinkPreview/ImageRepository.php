<?php

declare(strict_types=1);

namespace Notebook\LinkPreview;

use Notebook\Uuid;
use PDO;

/** Processed preview images, scoped to their owner (table link_preview_images, migration 009). */
final class ImageRepository
{
    public const QUOTA = 500;
    public const QUOTA_BYTES = 50 * 1024 * 1024;

    public function __construct(private PDO $pdo)
    {
    }

    /** The new image id, or null when the owner is at the quota (500 images or 50 MB). */
    public function store(int $owner, string $mime, string $data): ?string
    {
        $usage = $this->pdo->prepare('SELECT COUNT(*), COALESCE(SUM(LENGTH(data)), 0) FROM link_preview_images WHERE owner_id = ?');
        $usage->execute([$owner]);
        [$count, $bytes] = array_map('intval', (array) $usage->fetch(PDO::FETCH_NUM));
        if ($count >= self::QUOTA || $bytes + strlen($data) > self::QUOTA_BYTES) {
            return null;
        }
        $id = Uuid::v4();
        $this->pdo->prepare('INSERT INTO link_preview_images (id, owner_id, mime, data) VALUES (?, ?, ?, ?)')
            ->execute([$id, $owner, $mime, $data]);
        return $id;
    }

    /** @return array{mime: string, data: string}|null */
    public function find(int $owner, string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT mime, data FROM link_preview_images WHERE owner_id = ? AND id = ?');
        $stmt->execute([$owner, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? ['mime' => (string) $row['mime'], 'data' => (string) $row['data']] : null;
    }

    /** Deletes the owner's images older than $olderThanDays days that no note body of the owner (binned ones too) mentions. */
    public function deleteUnused(int $owner, int $olderThanDays = 7): int
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM link_preview_images WHERE owner_id = ? AND created_at < NOW(6) - INTERVAL ? DAY '
            . 'AND NOT EXISTS (SELECT 1 FROM notes n WHERE n.owner_id = link_preview_images.owner_id AND n.type = \'feed\' AND LOCATE(link_preview_images.id, n.body) > 0)'
        );
        $stmt->bindValue(1, $owner, PDO::PARAM_INT);
        $stmt->bindValue(2, $olderThanDays, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount();
    }
}
