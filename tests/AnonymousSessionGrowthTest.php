<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Sessions;

/**
 * Anonymous sessions (created by GET /accounts/login/) must not grow the table without limit:
 * they expire after 60 idle minutes, are purged on create(), and are capped at MAX_ANONYMOUS.
 */
final class AnonymousSessionGrowthTest extends AppTestCase
{
    public function testRetentionConstants(): void
    {
        $this->assertSame(60, Sessions::ANONYMOUS_IDLE_MINUTES);
        $this->assertSame(10000, Sessions::MAX_ANONYMOUS);
    }

    public function testAnonymousSessionIdleOverSixtyMinutesIsMissing(): void
    {
        $app = $this->makeApp();
        $cookie = $this->cookieFrom($app->handle($this->get('/accounts/login/')));
        $this->assertNotNull($cookie);
        $this->expireSession($cookie, '61 MINUTE');

        $this->assertNull((new Sessions($this->pdo))->find($cookie));
    }

    public function testAnonymousSessionIdleFiftyNineMinutesIsStillFound(): void
    {
        $app = $this->makeApp();
        $cookie = $this->cookieFrom($app->handle($this->get('/accounts/login/')));
        $this->assertNotNull($cookie);
        $this->expireSession($cookie, '59 MINUTE');

        $this->assertNotNull((new Sessions($this->pdo))->find($cookie));
    }

    public function testLoggedInSessionIdleTwoHoursIsStillValid(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->login($app, 'alice', 'secret-pass');
        $this->expireSession($cookie, '2 HOUR');

        $this->assertSame(200, $app->handle($this->get('/', $cookie))->status());
    }

    public function testCreatePurgesAnonymousSessionsIdleOverSixtyMinutes(): void
    {
        $app = $this->makeApp();
        $cookie = $this->cookieFrom($app->handle($this->get('/accounts/login/')));
        $this->assertNotNull($cookie);
        $this->expireSession($cookie, '61 MINUTE');

        (new Sessions($this->pdo))->create(null);

        $this->assertNull($this->sessionRow($cookie), 'idle anonymous row must be really deleted');
    }

    public function testCreateNeverDeletesLoggedInSessions(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $recent = $this->login($app, 'alice', 'secret-pass');
        $this->expireSession($recent, '2 HOUR');
        $thirteenDays = $this->login($app, 'alice', 'secret-pass');
        $this->expireSession($thirteenDays, '13 DAY');

        (new Sessions($this->pdo))->create(null);

        $this->assertNotNull($this->sessionRow($recent), 'logged-in session idle 2 hours must survive create()');
        $this->assertNotNull($this->sessionRow($thirteenDays), 'logged-in session idle 13 days must survive create()');
    }

    public function testCapRemovesOldestAnonymousRowsWhenTableIsFull(): void
    {
        $this->fillAnonymous(Sessions::MAX_ANONYMOUS);
        // Make one fresh row the oldest; it must be the one evicted.
        $this->pdo->exec("UPDATE sessions SET last_seen = NOW(6) - INTERVAL 30 MINUTE ORDER BY created_at LIMIT 1");
        $oldest = (string) $this->pdo->query(
            "SELECT id FROM sessions WHERE user_id IS NULL ORDER BY last_seen ASC LIMIT 1"
        )->fetchColumn();

        [$cookie] = (new Sessions($this->pdo))->create(null);

        $this->assertSame(Sessions::MAX_ANONYMOUS, $this->countAnonymous(), 'anonymous rows must not exceed MAX_ANONYMOUS');
        $this->assertNull($this->rowById($oldest), 'oldest anonymous row must be evicted');
        $this->assertNotNull($this->sessionRow($cookie), 'newest session must survive the cap');
    }

    public function testCapDoesNotTouchLoggedInSessions(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $loggedIn = $this->login($app, 'alice', 'secret-pass');
        $this->fillAnonymous(Sessions::MAX_ANONYMOUS);

        (new Sessions($this->pdo))->create(null);

        $this->assertNotNull($this->sessionRow($loggedIn), 'logged-in session must not be removed by the cap');
        $this->assertSame(Sessions::MAX_ANONYMOUS, $this->countAnonymous());
    }

    public function testGetLoginWithExpiredAnonymousCookieIssuesFreshSessionAndCsrf(): void
    {
        $app = $this->makeApp();
        [, $oldCookie, $oldCsrf] = $this->loginPage($app, null);
        $this->expireSession($oldCookie, '61 MINUTE');

        [, $newCookie, $newCsrf] = $this->loginPage($app, $oldCookie);

        $this->assertNotSame($oldCookie, $newCookie);
        $this->assertNotSame($oldCsrf, $newCsrf);
    }

    public function testPostLoginWithExpiredAnonymousSessionIsForbidden(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        [, $cookie, $csrf] = $this->loginPage($app, null);
        $this->expireSession($cookie, '61 MINUTE');

        $response = $app->handle($this->postForm('/accounts/login/', [
            'username' => 'alice',
            'password' => 'secret-pass',
            'csrf_token' => $csrf,
        ], $cookie));

        $this->assertSame(403, $response->status());
    }

    public function testSuccessfulLoginSessionStaysValidAfterTwoHoursIdle(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->login($app, 'alice', 'secret-pass');
        $this->expireSession($cookie, '2 HOUR');

        $this->assertSame(200, $app->handle($this->get('/', $cookie))->status());
    }

    public function testRepeatedLoginPageGetsWithValidCookieDoNotCreateRows(): void
    {
        $app = $this->makeApp();
        [, $cookie] = $this->loginPage($app, null);
        $before = $this->countAllSessions();

        for ($i = 0; $i < 3; $i++) {
            $response = $app->handle($this->get('/accounts/login/', $cookie));
            $this->assertSame(200, $response->status());
            $this->assertNull($this->cookieFrom($response), 'valid cookie must not be replaced');
        }

        $this->assertSame($before, $this->countAllSessions());
        $this->assertSame(1, $this->countAllSessions());
    }

    /** Bulk-inserts $count fresh anonymous session rows with random 64-hex ids. */
    private function fillAnonymous(int $count): void
    {
        $this->pdo->exec(
            "INSERT INTO sessions (id, user_id, csrf_token, created_at, last_seen)
             SELECT SHA2(CONCAT(UUID(), n.i), 256), NULL, SHA2(CONCAT(UUID(), n.i, 'csrf'), 256), NOW(6), NOW(6)
             FROM (
                WITH RECURSIVE seq AS (SELECT 0 AS v UNION ALL SELECT v + 1 FROM seq WHERE v < 99)
                SELECT a.v * 100 + b.v AS i FROM seq a CROSS JOIN seq b
             ) n
             WHERE n.i < $count"
        );
    }

    private function countAnonymous(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM sessions WHERE user_id IS NULL')->fetchColumn();
    }

    private function countAllSessions(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn();
    }

    /** @return array<string, mixed>|null */
    private function rowById(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sessions WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }
}
