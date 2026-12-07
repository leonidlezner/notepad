<?php

declare(strict_types=1);

namespace Notebook;

use PDO;

/** At most LIMIT link preview requests per user and minute (table link_preview_hits, migration 008). */
final class LinkPreviewLimiter
{
    public const LIMIT = 30;

    public function __construct(private PDO $pdo)
    {
    }

    /** Counts the request and answers whether it is allowed. The request is recorded first, so parallel requests cannot all slip under the limit. */
    public function allow(int $owner): bool
    {
        $this->pdo->prepare('DELETE FROM link_preview_hits WHERE user_id = ? AND hit_at < NOW(6) - INTERVAL 1 MINUTE')->execute([$owner]);
        $this->pdo->prepare('INSERT INTO link_preview_hits (user_id) VALUES (?)')->execute([$owner]);
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM link_preview_hits WHERE user_id = ?');
        $count->execute([$owner]);
        return (int) $count->fetchColumn() <= self::LIMIT;
    }
}
