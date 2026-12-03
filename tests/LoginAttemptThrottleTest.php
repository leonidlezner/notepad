<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\App;
use Notebook\Request;
use Notebook\Response;

/**
 * Login throttling: attempts are recorded before the credentials are checked, keyed by (lowercased username, client ip),
 * with a per-IP limit across all usernames, and rows older than 15 minutes are pruned.
 */
final class LoginAttemptThrottleTest extends AppTestCase
{
    private const LOCKED = 'Too many failed attempts';
    private const FORM = ['Content-Type' => 'application/x-www-form-urlencoded'];

    /** Posts a login form with extra headers (e.g. X-Forwarded-For) on a fresh csrf session. */
    private function postWithHeaders(App $app, string $username, string $password, array $headers, array $server = []): Response
    {
        [, $cookie, $csrf] = $this->loginPage($app, null);
        return $app->handle($this->buildRequest(
            'POST',
            '/accounts/login/',
            $headers + self::FORM,
            http_build_query(['username' => $username, 'password' => $password, 'csrf_token' => $csrf]),
            ['session' => $cookie],
            $server,
        ));
    }

    private function attemptRowCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn();
    }

    private function insertAttempts(int $count, string $username, string $ip, string $interval): void
    {
        $stmt = $this->pdo->prepare("INSERT INTO login_attempts (username, ip, attempted_at) VALUES (?, ?, NOW(6) - INTERVAL $interval)");
        for ($i = 0; $i < $count; $i++) {
            $stmt->execute([$username, $ip]);
        }
    }

    public function testEveryAttemptIsRecordedEvenWhenLocked(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = null;
        for ($i = 0; $i < 7; $i++) {
            $cookie = $this->cookieFrom($this->attemptLogin($app, $cookie, 'alice', 'wrong-pass')) ?? $cookie;
        }

        $this->assertSame(7, $this->attemptRowCount(), 'attempts rejected by the limit must still be recorded');
    }

    public function testPruningDeletesRowsOlderThan15Minutes(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $this->insertAttempts(3, 'carol', self::REMOTE_IP, '20 MINUTE');

        $this->attemptLogin($app, null, 'alice', 'wrong-pass');

        $old = (int) $this->pdo->query('SELECT COUNT(*) FROM login_attempts WHERE attempted_at < NOW(6) - INTERVAL 15 MINUTE')->fetchColumn();
        $this->assertSame(0, $old, 'rows older than 15 minutes must be pruned when an attempt is recorded');
        $this->assertSame(1, $this->attemptRowCount());
    }

    public function testPerIpLimitBlocksCorrectCredentialsFromTheTwentyFirstAttempt(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        for ($i = 1; $i <= 20; $i++) {
            $this->assertSame(200, $this->attemptLogin($app, null, "ghost$i", 'wrong-pass')->status(), "attempt $i should be evaluated");
        }

        $response = $this->attemptLogin($app, null, 'alice', 'secret-pass');

        $this->assertSame(429, $response->status());
        $this->assertStringContainsString(self::LOCKED, $response->body());
    }

    public function testPerIpLimitDoesNotAffectAnotherIp(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        for ($i = 1; $i <= 21; $i++) {
            $this->attemptLogin($app, null, "ghost$i", 'wrong-pass');
        }

        $response = $this->attemptLogin($app, null, 'alice', 'secret-pass', null, ['REMOTE_ADDR' => '198.51.100.7']);

        $this->assertSame(302, $response->status());
    }

    public function testPerIpLimitIgnoresAttemptsOlderThan15Minutes(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $this->insertAttempts(25, 'ghost', self::REMOTE_IP, '16 MINUTE');

        $response = $this->attemptLogin($app, null, 'alice', 'secret-pass');

        $this->assertSame(302, $response->status());
    }

    public function testSpoofedForwardedForDoesNotSplitTheLimitWithoutTrustedProxy(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        for ($i = 1; $i <= 5; $i++) {
            $this->postWithHeaders($app, 'alice', 'wrong-pass', ['X-Forwarded-For' => "10.0.0.$i"]);
        }

        $response = $this->postWithHeaders($app, 'alice', 'secret-pass', ['X-Forwarded-For' => '10.0.0.99']);

        $this->assertSame(429, $response->status(), 'a rotating X-Forwarded-For must not reset the limit');
    }

    public function testTrustedProxyUsesLastForwardedForEntryAsClientIp(): void
    {
        $app = $this->makeAppWith(['trust_proxy' => '1']);
        $this->createUser('alice', 'secret-pass');
        for ($i = 0; $i < 5; $i++) {
            $this->postWithHeaders($app, 'alice', 'wrong-pass', ['X-Forwarded-For' => '10.9.9.9, 198.51.100.10']);
        }

        $sameLast = $this->postWithHeaders($app, 'alice', 'secret-pass', ['X-Forwarded-For' => '10.1.1.1, 198.51.100.10']);
        $otherLast = $this->postWithHeaders($app, 'alice', 'secret-pass', ['X-Forwarded-For' => '10.9.9.9, 198.51.100.20']);

        $this->assertSame(429, $sameLast->status(), 'same last X-Forwarded-For entry must share the limit');
        $this->assertSame(302, $otherLast->status(), 'a different last X-Forwarded-For entry is a separate client');
    }

    public function testParallelAttemptsCannotExceedFailureLimit(): void
    {
        $this->createUser('alice', 'secret-pass');
        $app = $this->makeApp();
        [, $cookie, $csrf] = $this->loginPage($app, null);
        $worker = realpath(__DIR__ . '/Support/login_worker.php');
        $config = $GLOBALS['NOTEBOOK_TEST_DB_CONFIG'];

        $processes = [];
        for ($i = 0; $i < 12; $i++) {
            $spec = tempnam(sys_get_temp_dir(), 'login');
            file_put_contents($spec, json_encode([
                'config' => $config,
                'username' => 'alice',
                'cookie' => $cookie,
                'csrf' => $csrf,
            ], JSON_THROW_ON_ERROR));
            $pipes = [];
            $handle = proc_open([PHP_BINARY, $worker, $spec], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($handle, 'login worker must start');
            $processes[] = [$handle, $pipes, $spec];
        }

        $statuses = [];
        foreach ($processes as [$handle, $pipes, $spec]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($handle);
            unlink($spec);
            $decoded = json_decode((string) $out, true);
            $statuses[] = is_array($decoded) ? $decoded['status'] : 'no output: ' . $err;
        }

        $accepted = count(array_filter($statuses, fn ($status) => $status === 200));
        $limited = count(array_filter($statuses, fn ($status) => $status === 429));
        $this->assertSame(12, $accepted + $limited, 'every parallel attempt must be 200 or 429, got: ' . implode(', ', array_map('strval', $statuses)));
        $this->assertLessThanOrEqual(5, $accepted, 'at most 5 parallel wrong-password attempts may be evaluated');
        $this->assertSame(12, $this->attemptRowCount(), 'every attempt must leave one login_attempts row');
    }
}
