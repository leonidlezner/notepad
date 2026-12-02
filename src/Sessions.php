<?php

declare(strict_types=1);

namespace Notebook;

use PDO;

/** Database-backed sessions. The cookie holds a random value; only its SHA-256 is stored. */
final class Sessions
{
    public const COOKIE = 'session';
    private const IDLE_DAYS = 14;

    public function __construct(private PDO $pdo)
    {
    }

    /** @return array<string, mixed>|null the session row, or null when the cookie is missing, unknown or expired */
    public function find(?string $cookie): ?array
    {
        if ($cookie === null || !preg_match('/^[0-9a-f]{64}$/', $cookie)) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT * FROM sessions WHERE id = ? AND last_seen > NOW(6) - INTERVAL ' . self::IDLE_DAYS . ' DAY'
        );
        $stmt->execute([hash('sha256', $cookie)]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $this->pdo->prepare('UPDATE sessions SET last_seen = NOW(6) WHERE id = ?')->execute([$row['id']]);
        return $row;
    }

    /** @return array{0: string, 1: array<string, mixed>} cookie value and session row */
    public function create(?int $userId): array
    {
        $this->pdo->exec('DELETE FROM sessions WHERE last_seen <= NOW(6) - INTERVAL ' . self::IDLE_DAYS . ' DAY');
        $cookie = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(32));
        $this->pdo->prepare('INSERT INTO sessions (id, user_id, csrf_token) VALUES (?, ?, ?)')
            ->execute([hash('sha256', $cookie), $userId, $csrf]);
        return [$cookie, $this->find($cookie) ?? []];
    }

    public function destroy(?string $cookie): void
    {
        if ($cookie !== null) {
            $this->pdo->prepare('DELETE FROM sessions WHERE id = ?')->execute([hash('sha256', $cookie)]);
        }
    }

    public static function cookieHeader(string $value, bool $secure, bool $clear = false): string
    {
        $header = self::COOKIE . '=' . $value . '; Path=/; HttpOnly; SameSite=Lax';
        if ($clear) {
            $header .= '; Max-Age=0';
        }
        return $secure ? $header . '; Secure' : $header;
    }
}
