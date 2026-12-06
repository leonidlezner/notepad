<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Database;
use Notebook\UserRepository;
use LogicException;
use PDOException;
use RuntimeException;

/** UserRepository::locked() runs work in a transaction while holding the owner's lock. */
final class UserRepositoryLockedTest extends DatabaseTestCase
{
    private function otherConnection(): \PDO
    {
        $other = Database::connect($GLOBALS['NOTEBOOK_TEST_DB_CONFIG']);
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        return $other;
    }

    public function testLockedReturnsWhatTheWorkReturns(): void
    {
        $alice = (new UserRepository($this->pdo))->create('alice', 'secret-pass')['id'];

        $result = (new UserRepository($this->pdo))->locked($alice, fn () => 42);

        $this->assertSame(42, $result);
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function testLockedCommitsTheWork(): void
    {
        $alice = (new UserRepository($this->pdo))->create('alice', 'secret-pass')['id'];

        (new UserRepository($this->pdo))->locked($alice, function () use ($alice): void {
            $this->pdo->prepare("INSERT INTO folders (id, owner_id, parent_id, name) VALUES (?, ?, NULL, 'Kept')")
                ->execute(['11111111-1111-4111-8111-111111111111', $alice]);
        });

        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM folders')->fetchColumn());
    }

    public function testExceptionRollsBackTheWorkAndIsRethrown(): void
    {
        $alice = (new UserRepository($this->pdo))->create('alice', 'secret-pass')['id'];

        try {
            (new UserRepository($this->pdo))->locked($alice, function () use ($alice): void {
                $this->pdo->prepare("INSERT INTO folders (id, owner_id, parent_id, name) VALUES (?, ?, NULL, 'Rolled back')")
                    ->execute(['22222222-2222-4222-8222-222222222222', $alice]);
                throw new RuntimeException('boom');
            });
            $this->fail('the exception from the work must be rethrown');
        } catch (RuntimeException $error) {
            $this->assertSame('boom', $error->getMessage());
        }

        $this->assertFalse($this->pdo->inTransaction());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM folders')->fetchColumn());
    }

    public function testLockedBlocksAnotherConnectionLockingTheSameUserUntilWorkFinishes(): void
    {
        $alice = (new UserRepository($this->pdo))->create('alice', 'secret-pass')['id'];
        $other = $this->otherConnection();

        (new UserRepository($this->pdo))->locked($alice, function () use ($other, $alice): void {
            // While the work runs, a second connection cannot take the lock: it times out after 1 second.
            $other->beginTransaction();
            try {
                $other->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$alice]);
                $this->fail('another connection took the user lock while locked() was running');
            } catch (PDOException $error) {
                $this->assertSame(1205, (int) ($error->errorInfo[1] ?? 0), 'expected a lock wait timeout');
            } finally {
                if ($other->inTransaction()) {
                    $other->rollBack();
                }
            }
        });

        // Once locked() has returned, the lock is free again.
        $other->beginTransaction();
        $stmt = $other->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
        $stmt->execute([$alice]);
        $this->assertSame((string) $alice, (string) $stmt->fetchColumn());
        $other->rollBack();
    }

    public function testLockedThrowsWhenATransactionIsAlreadyOpen(): void
    {
        $alice = (new UserRepository($this->pdo))->create('alice', 'secret-pass')['id'];
        $called = false;

        $this->pdo->beginTransaction();
        try {
            $this->expectException(LogicException::class);
            (new UserRepository($this->pdo))->locked($alice, function () use (&$called): void {
                $called = true;
            });
        } finally {
            $this->pdo->rollBack();
        }
        $this->assertFalse($called, 'the work must not run inside an open transaction');
    }
}
