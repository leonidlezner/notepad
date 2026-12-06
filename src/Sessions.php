<?php

declare(strict_types=1);

namespace Notebook;

use PDO;

/** Database-backed sessions. The cookie holds a random value; only its SHA-256 is stored. */
final class Sessions
{
    public const COOKIE = 'session';
    /** Over HTTPS the cookie gets the __Host- prefix: the browser then only accepts it as Secure, for the whole site, without a Domain. */
    public const HOST_COOKIE = '__Host-session';
    /** A logged-in session ends this long after login even if it is in constant use. */
    public const ABSOLUTE_DAYS = 30;
    private const IDLE_DAYS = 14;
    /** Sessions created with "Keep me logged in". */
    public const REMEMBER_IDLE_DAYS = 30;
    public const REMEMBER_ABSOLUTE_DAYS = 90;
    /** Anonymous sessions only carry the login form's CSRF token, so they expire much sooner. */
    public const ANONYMOUS_IDLE_MINUTES = 60;
    /** Upper bound for anonymous rows, so unauthenticated requests can't grow the table without limit. */
    public const MAX_ANONYMOUS = 10000;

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
            'SELECT * FROM sessions WHERE id = ? AND ' . self::liveCondition()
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
    public function create(?int $userId, bool $remember = false): array
    {
        $this->pdo->exec('DELETE FROM sessions WHERE NOT (' . self::liveCondition() . ')');
        if ($userId === null) {
            $this->enforceAnonymousCap();
        }
        $cookie = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(32));
        $this->pdo->prepare('INSERT INTO sessions (id, user_id, csrf_token, remember) VALUES (?, ?, ?, ?)')
            ->execute([hash('sha256', $cookie), $userId, $csrf, $remember && $userId !== null ? 1 : 0]);
        return [$cookie, $this->find($cookie) ?? []];
    }

    private static function liveCondition(): string
    {
        return '((user_id IS NOT NULL AND remember = 0 AND last_seen > NOW(6) - INTERVAL ' . self::IDLE_DAYS . ' DAY'
            . ' AND created_at > NOW(6) - INTERVAL ' . self::ABSOLUTE_DAYS . ' DAY)'
            . ' OR (user_id IS NOT NULL AND remember = 1 AND last_seen > NOW(6) - INTERVAL ' . self::REMEMBER_IDLE_DAYS . ' DAY'
            . ' AND created_at > NOW(6) - INTERVAL ' . self::REMEMBER_ABSOLUTE_DAYS . ' DAY)'
            . ' OR (user_id IS NULL AND last_seen > NOW(6) - INTERVAL ' . self::ANONYMOUS_IDLE_MINUTES . ' MINUTE))';
    }

    /** Makes room for one more anonymous session by dropping the oldest ones. */
    private function enforceAnonymousCap(): void
    {
        $statement = $this->pdo->query('SELECT COUNT(*) FROM sessions WHERE user_id IS NULL');
        $count = $statement === false ? 0 : (int) $statement->fetchColumn();
        $excess = $count - self::MAX_ANONYMOUS + 1;
        if ($excess > 0) {
            $this->pdo->exec('DELETE FROM sessions WHERE user_id IS NULL ORDER BY last_seen ASC LIMIT ' . $excess);
        }
    }

    public function destroy(?string $cookie): void
    {
        if ($cookie !== null) {
            $this->pdo->prepare('DELETE FROM sessions WHERE id = ?')->execute([hash('sha256', $cookie)]);
        }
    }

    public static function cookieHeader(string $value, bool $secure, bool $clear = false, bool $remember = false): string
    {
        $header = ($secure ? self::HOST_COOKIE : self::COOKIE) . '=' . $value . '; Path=/; HttpOnly; SameSite=Lax';
        if ($clear) {
            $header .= '; Max-Age=0';
        } elseif ($remember) {
            $header .= '; Max-Age=' . self::REMEMBER_ABSOLUTE_DAYS * 86400;
        }
        return $secure ? $header . '; Secure' : $header;
    }
}
