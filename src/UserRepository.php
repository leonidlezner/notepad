<?php

declare(strict_types=1);

namespace Notebook;

use InvalidArgumentException;
use PDO;
use PDOException;

final class UserRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /** @return array<string, mixed> */
    public function create(string $username, string $password): array
    {
        $username = Username::normalize($username)
            ?? throw new InvalidArgumentException('The username must be 1 to 150 characters long, valid text without control or invisible characters.');
        if ($password === '') {
            throw new InvalidArgumentException('The password must not be empty.');
        }
        $exists = $this->pdo->prepare('SELECT 1 FROM users WHERE LOWER(username) = LOWER(?)');
        $exists->execute([$username]);
        if ($exists->fetchColumn() !== false) {
            throw new InvalidArgumentException('That username is already taken.');
        }
        try {
            $this->pdo->prepare('INSERT INTO users (username, password_hash) VALUES (?, ?)')
                ->execute([$username, $this->hash($password)]);
        } catch (PDOException $error) {
            if (($error->errorInfo[1] ?? null) === 1062) {
                throw new InvalidArgumentException('That username is already taken.', 0, $error);
            }
            throw $error;
        }
        return ['id' => (int) $this->pdo->lastInsertId(), 'username' => $username];
    }

    /** @return array<string, mixed>|null */
    public function findByUsername(string $username): ?array
    {
        $username = Username::normalize($username);
        if ($username === null) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE username = ?');
        $stmt->execute([$username]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public function verify(string $username, string $password): ?array
    {
        $user = $this->findByUsername($username);
        // Always run a hash check so unknown users cost about the same as wrong passwords.
        $hash = $user['password_hash'] ?? $this->dummyHash();
        if (!password_verify($password, $hash) || $user === null) {
            return null;
        }
        if (password_needs_rehash($hash, $this->algorithm())) {
            $this->pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([$this->hash($password), $user['id']]);
        }
        return $user;
    }

    public function setPassword(int $id, string $password): void
    {
        if ($password === '') {
            throw new InvalidArgumentException('The password must not be empty.');
        }
        $this->pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$this->hash($password), $id]);
        $this->pdo->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$id]);
    }

    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    }

    private function algorithm(): string
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    private function hash(string $password): string
    {
        return password_hash($password, $this->algorithm());
    }

    private function dummyHash(): string
    {
        static $hash = null;
        return $hash ??= $this->hash('dummy-password');
    }
}
