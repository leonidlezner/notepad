<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Database;
use Notebook\UserRepository;
use PDOException;

/** UserRepository::lock() takes the owner's row lock, which other connections must wait on. */
final class UserRepositoryLockTest extends DatabaseTestCase
{
    /** A second connection with a short lock wait, so a blocked lock fails fast instead of waiting 50 seconds. */
    private function otherConnection(): \PDO
    {
        $other = Database::connect($GLOBALS['NOTEBOOK_TEST_DB_CONFIG']);
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        return $other;
    }

    public function testLockBlocksAnotherConnectionLockingSameUser(): void
    {
        $alice = (new UserRepository($this->pdo))->create('alice', 'secret-pass')['id'];
        $other = $this->otherConnection();

        $this->pdo->beginTransaction();
        try {
            (new UserRepository($this->pdo))->lock($alice);

            $this->expectException(PDOException::class);
            $other->beginTransaction();
            $other->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$alice]);
        } finally {
            if ($other->inTransaction()) {
                $other->rollBack();
            }
            $this->pdo->rollBack();
        }
    }

    public function testLockDoesNotBlockAnotherUser(): void
    {
        $repo = new UserRepository($this->pdo);
        $alice = $repo->create('alice', 'secret-pass')['id'];
        $bob = $repo->create('bob', 'secret-pass')['id'];
        $other = $this->otherConnection();

        $this->pdo->beginTransaction();
        try {
            $repo->lock($alice);

            $other->beginTransaction();
            $stmt = $other->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
            $stmt->execute([$bob]);
            $this->assertSame((string) $bob, (string) $stmt->fetchColumn());
            $other->rollBack();
        } finally {
            if ($other->inTransaction()) {
                $other->rollBack();
            }
            $this->pdo->rollBack();
        }
    }

    public function testLockReleasedWhenTransactionCommits(): void
    {
        $alice = (new UserRepository($this->pdo))->create('alice', 'secret-pass')['id'];
        $other = $this->otherConnection();

        $this->pdo->beginTransaction();
        (new UserRepository($this->pdo))->lock($alice);
        $this->pdo->commit();

        $other->beginTransaction();
        $stmt = $other->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
        $stmt->execute([$alice]);
        $this->assertSame((string) $alice, (string) $stmt->fetchColumn());
        $other->rollBack();
    }
}
