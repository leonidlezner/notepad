<?php

declare(strict_types=1);

namespace Notebook\Tests;

final class RateLimitTest extends AppTestCase
{
    private const LOCKED = 'Too many failed attempts';

    private function failTimes(\Notebook\App $app, ?string $cookie, string $user, int $times, array $server = []): ?string
    {
        if ($cookie === null) {
            [, $cookie] = $this->loginPage($app, null);
        }
        for ($i = 0; $i < $times; $i++) {
            $response = $this->attemptLogin($app, $cookie, $user, 'wrong-pass', null, $server);
            $this->assertSame(200, $response->status(), 'failure ' . ($i + 1) . ' should re-render the form');
        }
        return $cookie;
    }

    public function testFiveFailuresLockOutCorrectPassword(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->failTimes($app, null, 'alice', 5);

        $response = $this->attemptLogin($app, $cookie, 'alice', 'secret-pass');

        $this->assertSame(429, $response->status());
        $this->assertStringContainsString(self::LOCKED, $response->body());
        $this->assertNull($response->header('Location'));
        $this->assertNull($this->sessionRow((string) $cookie)['user_id']);
    }

    public function testLockedAttemptWithWrongPasswordAlsoReturns429(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->failTimes($app, null, 'alice', 5);

        $response = $this->attemptLogin($app, $cookie, 'alice', 'wrong-pass');

        $this->assertSame(429, $response->status());
        $this->assertStringContainsString(self::LOCKED, $response->body());
    }

    public function testFourFailuresDoNotLockOut(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->failTimes($app, null, 'alice', 4);

        $response = $this->attemptLogin($app, $cookie, 'alice', 'secret-pass');

        $this->assertSame(302, $response->status());
    }

    public function testFailuresAreStoredInLoginAttempts(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');

        $this->attemptLogin($app, null, 'ALICE', 'wrong-pass');

        $stmt = $this->pdo->prepare('SELECT username, ip FROM login_attempts');
        $stmt->execute();
        $rows = $stmt->fetchAll();
        $this->assertCount(1, $rows);
        $this->assertSame('alice', $rows[0]['username']);
        $this->assertSame(self::REMOTE_IP, $rows[0]['ip']);
    }

    public function testSuccessfulLoginClearsAttempts(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->failTimes($app, null, 'alice', 4);

        $success = $this->attemptLogin($app, $cookie, 'alice', 'secret-pass');
        $this->assertSame(302, $success->status());
        $cookie = $this->cookieFrom($success) ?? $cookie;
        $this->failTimes($app, $cookie, 'alice', 4);

        $response = $this->attemptLogin($app, $cookie, 'alice', 'secret-pass');
        $this->assertSame(302, $response->status(), 'attempts before a successful login must not count');
    }

    public function testOtherUsernameIsNotAffected(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $this->createUser('bob', 'bob-pass');
        $cookie = $this->failTimes($app, null, 'alice', 5);

        $response = $this->attemptLogin($app, $cookie, 'bob', 'bob-pass');

        $this->assertSame(302, $response->status());
    }

    public function testOtherIpIsNotAffected(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->failTimes($app, null, 'alice', 5);

        $response = $this->attemptLogin($app, $cookie, 'alice', 'secret-pass', null, ['REMOTE_ADDR' => '198.51.100.7']);

        $this->assertSame(302, $response->status());
    }

    public function testAttemptsOlderThan15MinutesDoNotCount(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->failTimes($app, null, 'alice', 5);
        $this->pdo->exec('UPDATE login_attempts SET attempted_at = NOW(6) - INTERVAL 16 MINUTE');

        $response = $this->attemptLogin($app, $cookie, 'alice', 'secret-pass');

        $this->assertSame(302, $response->status());
    }
}
