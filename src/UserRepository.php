<?php

declare(strict_types=1);

namespace Notebook;

use InvalidArgumentException;
use PDO;
use PDOException;

final class UserRepository
{
    /**
     * Fixed hash, made from a random password that was thrown away, with the same algorithm and cost as real hashes, that unknown usernames are checked against.
     * It must be a constant: a hash made per request would make unknown users slower than known ones.
     * Regenerate it (and keep the cost in sync) when the hashing algorithm or its options change.
     */
    public const DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$3fe96DrtQRThek7aeddDoQ$lAeuMV3pmv7xcGe/UFI/PQKLWktXL21elCITk4LE6mY';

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
        $hash = $user['password_hash'] ?? self::DUMMY_HASH;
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

    /**
     * Takes the user's lock for the rest of the transaction. Operations that read the folder tree to check a rule
     * (cycles, depth) and then write must hold it, otherwise two concurrent requests can both pass the check.
     */
    public function lock(int $id): void
    {
        $this->pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$id]);
    }

    /**
     * Runs `$work` in a transaction that holds the user's lock, for rules that read the folder tree and then write.
     * Transactions do not nest.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function locked(int $owner, callable $work): mixed
    {
        return Database::transaction($this->pdo, function () use ($owner, $work): mixed {
            $this->lock($owner);
            return $work();
        });
    }

    public function delete(int $id): void
    {
        // Remove folders leaf first: MySQL stops foreign key cascades after 15 levels, so a deep tree can't go in one go.
        $leaves = $this->pdo->prepare(
            'DELETE f FROM folders f WHERE f.owner_id = ? AND NOT EXISTS '
            . '(SELECT 1 FROM (SELECT parent_id FROM folders WHERE owner_id = ?) c WHERE c.parent_id = f.id)'
        );
        for ($round = 0; $round <= FolderGraph::MAX_DEPTH; $round++) {
            $leaves->execute([$id, $id]);
            if ($leaves->rowCount() === 0) {
                break;
            }
        }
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
}
