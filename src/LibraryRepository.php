<?php

declare(strict_types=1);

namespace Notebook;

use PDO;

/** The Excalidraw library (reusable shapes) of a user: one JSON text per user. */
final class LibraryRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /** @return string|null the stored JSON list of library items */
    public function find(int $owner): ?string
    {
        $stmt = $this->pdo->prepare('SELECT body FROM user_libraries WHERE user_id = ?');
        $stmt->execute([$owner]);
        $body = $stmt->fetchColumn();
        return $body === false ? null : (string) $body;
    }

    public function save(int $owner, string $body): void
    {
        $this->pdo->prepare(
            'INSERT INTO user_libraries (user_id, body, updated_at) VALUES (?, ?, NOW(6)) '
            . 'ON DUPLICATE KEY UPDATE body = VALUES(body), updated_at = NOW(6)'
        )->execute([$owner, $body]);
    }
}
