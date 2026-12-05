<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PDO;

/**
 * Fixture users without the cost of hashing a password per test: the hash of each password is computed once per
 * PHP process with the same algorithm and default cost the app uses, so logging in with it works unchanged.
 * Tests of the hashing itself create their users through UserRepository.
 */
final class TestUsers
{
    /** @var array<string, string> */
    private static array $hashes = [];

    public static function hash(string $password): string
    {
        return self::$hashes[$password] ??= password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
    }

    /** @return int the new user's id */
    public static function insert(PDO $pdo, string $username, string $password): int
    {
        $pdo->prepare('INSERT INTO users (username, password_hash) VALUES (?, ?)')->execute([$username, self::hash($password)]);
        return (int) $pdo->lastInsertId();
    }
}
