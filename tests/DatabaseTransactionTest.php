<?php

declare(strict_types=1);

namespace Notebook\Tests;

use LogicException;
use Notebook\Database;
use RuntimeException;

final class DatabaseTransactionTest extends DatabaseTestCase
{
    private function userCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }

    private function insertUser(string $name): void
    {
        $this->pdo->prepare('INSERT INTO users (username, password_hash) VALUES (?, ?)')->execute([$name, 'x']);
    }

    public function testCommitsWhenCallbackSucceedsAndReturnsItsResult(): void
    {
        $result = Database::transaction($this->pdo, function () {
            $this->insertUser('alice');
            return 'done';
        });

        $this->assertSame('done', $result);
        $this->assertSame(1, $this->userCount());
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function testRollsBackAndRethrowsSameExceptionWhenCallbackThrows(): void
    {
        $error = new RuntimeException('boom');

        try {
            Database::transaction($this->pdo, function () use ($error): void {
                $this->insertUser('alice');
                throw $error;
            });
            $this->fail('expected the exception to be rethrown');
        } catch (RuntimeException $caught) {
            $this->assertSame($error, $caught);
        }

        $this->assertSame(0, $this->userCount());
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function testRollsBackOnErrorsThatAreNotExceptions(): void
    {
        try {
            Database::transaction($this->pdo, function (): void {
                $this->insertUser('alice');
                throw new \Error('fatal-ish');
            });
            $this->fail('expected the error to be rethrown');
        } catch (\Error $caught) {
            $this->assertSame('fatal-ish', $caught->getMessage());
        }

        $this->assertSame(0, $this->userCount());
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function testThrowsLogicExceptionWhenTransactionAlreadyOpenAndDoesNotTouchIt(): void
    {
        $this->pdo->beginTransaction();
        $this->insertUser('outer');
        $ran = false;

        try {
            Database::transaction($this->pdo, function () use (&$ran): void {
                $ran = true;
            });
            $this->fail('expected LogicException for nested transaction');
        } catch (LogicException) {
            $this->assertFalse($ran, 'callback must not run inside an open transaction');
        }

        $this->assertTrue($this->pdo->inTransaction(), 'outer transaction must stay open');
        $this->pdo->rollBack();
        $this->assertSame(0, $this->userCount());
    }
}
