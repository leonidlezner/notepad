<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\App;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Login with usernames that break the username rule (control, format, unassigned,
 * private-use or invalid UTF-8 characters). MySQL's utf8mb4_0900_ai_ci collation ignores
 * many of these, so such names must never reach the lookalike account.
 */
final class UsernameRuleTest extends AppTestCase
{
    private const PASSWORD = 'secret-pass';
    private const LOCKED = 'Too many failed attempts';
    private const WRONG = 'Please enter a correct username and password.';

    /** @return iterable<string, array{string}> */
    public static function invalidUsernameProvider(): iterable
    {
        yield 'control chars padded to 150' => ['alice' . str_repeat("\x01", 150)];
        yield 'control chars padded to 1000' => ['alice' . str_repeat("\x01", 1000)];
        yield 'control char inside' => ["al\x01ice"];
        yield 'zero width space suffix' => ["alice\u{200B}"];
        yield 'byte order mark suffix' => ["alice\u{FEFF}"];
        yield 'delete char inside' => ["ali\x7fce"];
        yield '151 normal characters' => [str_repeat('a', 151)];
        yield 'invalid utf-8 bytes' => ["alice\xff"];
        yield 'leading nul byte' => ["\x00alice"];
        yield 'only whitespace' => ['   '];
        yield 'empty' => [''];
    }

    private function loginAttemptCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn();
    }

    private function failTimes(App $app, string $cookie, string $username, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $response = $this->attemptLogin($app, $cookie, $username, 'wrong-pass');
            $this->assertSame(200, $response->status(), 'failure ' . ($i + 1) . ' should re-render the form');
        }
    }

    #[DataProvider('invalidUsernameProvider')]
    public function testRuleBreakingUsernameDoesNotLogInEvenWithLookalikePassword(string $username): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', self::PASSWORD);
        [, $cookie, $csrf] = $this->loginPage($app, null);
        $before = $this->loginAttemptCount();

        $response = $app->handle($this->postForm('/accounts/login/', [
            'username' => $username,
            'password' => self::PASSWORD,
            'csrf_token' => $csrf,
        ], $cookie));

        $this->assertSame(200, $response->status(), 'must be a failed login, not a server error');
        $this->assertStringContainsString(self::WRONG, $response->body());
        $this->assertNull($response->header('Location'));
        $this->assertNull($this->sessionRow($cookie)['user_id'], 'no session may be bound to a user');
        $this->assertSame($before + 1, $this->loginAttemptCount(), 'the failed attempt must be recorded');
    }

    #[DataProvider('invalidUsernameProvider')]
    public function testRuleBreakingUsernameLocksOutAfterFiveFailures(string $username): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', self::PASSWORD);
        [, $cookie] = $this->loginPage($app, null);

        $this->failTimes($app, $cookie, $username, 5);
        $response = $this->attemptLogin($app, $cookie, $username, self::PASSWORD);

        $this->assertSame(429, $response->status());
        $this->assertStringContainsString(self::LOCKED, $response->body());
        $this->assertNull($this->sessionRow($cookie)['user_id']);
    }

    public function testLookalikeAccountIsNotLockedOrAffectedByInvalidNames(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', self::PASSWORD);
        [, $cookie] = $this->loginPage($app, null);

        $this->failTimes($app, $cookie, "alice\u{200B}", 5);
        $response = $this->attemptLogin($app, $cookie, 'alice', self::PASSWORD);

        $this->assertSame(302, $response->status(), 'the real alice account must still be able to log in');
    }

    public function testTrimmedAndCaseVariantsShareRateLimitWithCanonicalName(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', self::PASSWORD);
        [, $cookie] = $this->loginPage($app, null);

        $this->failTimes($app, $cookie, 'alice', 4);
        $this->failTimes($app, $cookie, ' ALICE ', 1);
        $response = $this->attemptLogin($app, $cookie, 'alice', self::PASSWORD);

        $this->assertSame(429, $response->status());
    }

    public function testValidNonAsciiUsernameLogsIn(): void
    {
        $app = $this->makeApp();
        $this->createUser('Zoë', self::PASSWORD);

        $response = $this->attemptLogin($app, null, 'Zoë', self::PASSWORD);

        $this->assertSame(302, $response->status());
    }

    public function testValidUsernameWithInnerSpaceLogsIn(): void
    {
        $app = $this->makeApp();
        $this->createUser('Anna Maria', self::PASSWORD);

        $response = $this->attemptLogin($app, null, 'Anna Maria', self::PASSWORD);

        $this->assertSame(302, $response->status());
    }
}
