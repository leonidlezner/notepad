<?php

declare(strict_types=1);

namespace Notebook\Tests;

use InvalidArgumentException;
use Notebook\UserRepository;

final class UserRepositoryTest extends DatabaseTestCase
{
    private function repo(): UserRepository
    {
        return new UserRepository($this->pdo);
    }

    private function preferredAlgo(): string|int
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    public function testCreateReturnsIdAndUsername(): void
    {
        $user = $this->repo()->create('alice', 'secret-pass');

        $this->assertIsInt($user['id']);
        $this->assertSame('alice', $user['username']);
    }

    public function testCreateTrimsUsername(): void
    {
        $user = $this->repo()->create('  bob  ', 'secret-pass');

        $this->assertSame('bob', $user['username']);
        $this->assertSame('bob', $this->repo()->findByUsername('bob')['username']);
    }

    public function testCreateStoresPasswordHashNotPlaintext(): void
    {
        $user = $this->repo()->create('alice', 'secret-pass');

        $hash = (string) $this->pdo->query("SELECT password_hash FROM users WHERE id = {$user['id']}")->fetchColumn();
        $this->assertNotSame('secret-pass', $hash);
        $this->assertTrue(password_verify('secret-pass', $hash));
        $this->assertSame($this->preferredAlgo(), password_get_info($hash)['algo']);
    }

    public function testCreateRejectsDuplicateUsernameCaseInsensitively(): void
    {
        $this->repo()->create('alice', 'secret-pass');

        $this->expectException(InvalidArgumentException::class);
        $this->repo()->create('ALICE', 'other-pass');
    }

    public function testCreateRejectsEmptyOrBlankUsername(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->repo()->create('   ', 'secret-pass');
    }

    public function testCreateRejectsUsernameLongerThan150Characters(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->repo()->create(str_repeat('a', 151), 'secret-pass');
    }

    public function testCreateAccepts150CharacterUsername(): void
    {
        $user = $this->repo()->create(str_repeat('a', 150), 'secret-pass');

        $this->assertSame(150, strlen($user['username']));
    }

    public function testCreateRejectsEmptyPassword(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->repo()->create('alice', '');
    }

    public function testFindByUsernameReturnsRowOrNull(): void
    {
        $created = $this->repo()->create('alice', 'secret-pass');

        $this->assertSame($created['id'], $this->repo()->findByUsername('alice')['id']);
        $this->assertNull($this->repo()->findByUsername('nobody'));
    }

    public function testFindReturnsRowOrNull(): void
    {
        $created = $this->repo()->create('alice', 'secret-pass');

        $this->assertSame('alice', $this->repo()->find((int) $created['id'])['username']);
        $this->assertNull($this->repo()->find(999999));
    }

    public function testVerifyReturnsUserForCorrectPassword(): void
    {
        $created = $this->repo()->create('alice', 'secret-pass');

        $user = $this->repo()->verify('alice', 'secret-pass');

        $this->assertNotNull($user);
        $this->assertSame($created['id'], $user['id']);
    }

    public function testVerifyReturnsNullForWrongPassword(): void
    {
        $this->repo()->create('alice', 'secret-pass');

        $this->assertNull($this->repo()->verify('alice', 'wrong-pass'));
    }

    public function testVerifyReturnsNullForUnknownUser(): void
    {
        $this->assertNull($this->repo()->verify('nobody', 'secret-pass'));
    }

    public function testVerifyMatchesUsernameCaseInsensitively(): void
    {
        $this->repo()->create('alice', 'secret-pass');

        $this->assertNotNull($this->repo()->verify('ALICE', 'secret-pass'));
    }

    public function testVerifyRehashesWhenHashIsOutdated(): void
    {
        $this->pdo->prepare('INSERT INTO users (username, password_hash) VALUES (?, ?)')
            ->execute(['alice', password_hash('secret-pass', PASSWORD_BCRYPT, ['cost' => 4])]);
        $id = (int) $this->pdo->lastInsertId();

        $this->assertNotNull($this->repo()->verify('alice', 'secret-pass'));

        $hash = (string) $this->pdo->query("SELECT password_hash FROM users WHERE id = $id")->fetchColumn();
        $this->assertFalse(password_needs_rehash($hash, $this->preferredAlgo()));
        $this->assertTrue(password_verify('secret-pass', $hash));
    }

    public function testSetPasswordChangesPasswordAndDeletesSessions(): void
    {
        $user = $this->repo()->create('alice', 'old-pass');
        $this->pdo->prepare(
            'INSERT INTO sessions (id, user_id, csrf_token, created_at, last_seen) VALUES (?, ?, ?, NOW(6), NOW(6))'
        )->execute([str_repeat('a', 64), $user['id'], str_repeat('b', 64)]);

        $this->repo()->setPassword((int) $user['id'], 'new-pass');

        $this->assertNull($this->repo()->verify('alice', 'old-pass'));
        $this->assertNotNull($this->repo()->verify('alice', 'new-pass'));
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn();
        $this->assertSame(0, $count);
    }

    /** @return iterable<string, array{string}> */
    public static function ruleBreakingUsernameProvider(): iterable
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
    }

    /** @return iterable<string, array{string}> */
    public static function validUnicodeUsernameProvider(): iterable
    {
        yield 'zoe with diaeresis' => ['Zoë'];
        yield 'unal with umlaut' => ['Ünal'];
        yield 'inner space' => ['Anna Maria'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ruleBreakingUsernameProvider')]
    public function testCreateRejectsRuleBreakingUsername(string $username): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->repo()->create($username, 'secret-pass');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ruleBreakingUsernameProvider')]
    public function testVerifyReturnsNullForRuleBreakingUsernameEvenWithLookalikeUser(string $username): void
    {
        $this->repo()->create('alice', 'secret-pass');

        $this->assertNull($this->repo()->verify($username, 'secret-pass'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('validUnicodeUsernameProvider')]
    public function testCreateAcceptsValidUnicodeUsernameAndVerifies(string $username): void
    {
        $user = $this->repo()->create($username, 'secret-pass');

        $this->assertSame($username, $user['username']);
        $this->assertNotNull($this->repo()->verify($username, 'secret-pass'));
    }

    public function testDeleteRemovesUser(): void
    {
        $user = $this->repo()->create('alice', 'secret-pass');

        $this->repo()->delete((int) $user['id']);

        $this->assertNull($this->repo()->find((int) $user['id']));
    }
}
