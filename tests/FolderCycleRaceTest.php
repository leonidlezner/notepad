<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PDO;

/**
 * Folder moves and folder creation are serialized per user by a row lock on users.id,
 * taken inside the transaction before the tree is read. Without it, two concurrent moves
 * (A into B, B into A) both pass the cycle check on their own snapshots and both commit.
 *
 * Requests run in separate PHP processes (tests/Support/request_worker.php), so they really
 * compete for MySQL locks. The test process holds the lock on its own connection.
 */
final class FolderCycleRaceTest extends ApiTestCase
{
    private const WORKER = __DIR__ . '/Support/request_worker.php';
    private const ROUNDS = 5;

    /** @var list<array{proc: ?resource, out: string, err: string}> */
    private array $workers = [];

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        // Release the lock first, so a failing test cannot leave the users row locked.
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        foreach (array_keys($this->workers) as $index) {
            $this->discardWorker($index);
        }
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
        $this->workers = [];
        $this->tempFiles = [];
        parent::tearDown();
    }

    // ---------- Blocking ----------

    public function testMoveWaitsForAnotherRequestHoldingTheUsersLock(): void
    {
        $x = $this->insertFolder('X');
        $y = $this->insertFolder('Y');
        $this->holdUserLock($this->aliceId);

        $index = $this->startRequest('POST', '/api/move/', ['items' => [['type' => 'folder', 'id' => $x]], 'target' => $y], 'alice');
        usleep(1500000);

        $this->assertTrue($this->workerRunning($index), 'move finished while alice\'s lock was held: it does not wait for the per-user lock');
        $this->assertNull($this->folderRow($x)['parent_id'], 'database must be unchanged while the lock is held');

        $this->pdo->commit();
        $result = $this->waitForWorker($index, 5);
        $this->assertNotNull($result, 'move did not finish after the lock was released');
        $this->assertSame(200, $result['status'], $result['body'] . $result['stderr']);
        $this->assertSame($y, $this->folderRow($x)['parent_id'], 'move must be applied after the lock is released');
    }

    public function testCreateFolderWaitsForAnotherRequestHoldingTheUsersLock(): void
    {
        $this->holdUserLock($this->aliceId);

        $index = $this->startRequest('POST', '/api/folders/', ['name' => 'Waiting'], 'alice');
        usleep(1500000);

        $this->assertTrue($this->workerRunning($index), 'folder creation finished while alice\'s lock was held: it does not wait for the per-user lock');
        $this->assertSame(0, $this->folderCount(), 'database must be unchanged while the lock is held');

        $this->pdo->commit();
        $result = $this->waitForWorker($index, 5);
        $this->assertNotNull($result, 'folder creation did not finish after the lock was released');
        $this->assertSame(201, $result['status'], $result['body'] . $result['stderr']);
        $this->assertSame(1, $this->folderCount());
    }

    public function testAnotherUsersRequestIsNotBlockedByAlicesLock(): void
    {
        $this->loginAs('bob');
        $this->holdUserLock($this->aliceId);

        $index = $this->startRequest('POST', '/api/folders/', ['name' => 'Bobs'], 'bob');
        $result = $this->waitForWorker($index, 3);

        $this->assertNotNull($result, 'bob\'s request waited for alice\'s lock: the lock must be per user');
        $this->assertSame(201, $result['status'], $result['body'] . $result['stderr']);
        $this->pdo->rollBack();
    }

    // ---------- Race ----------

    public function testConcurrentOppositeMovesNeverCreateACycle(): void
    {
        for ($round = 1; $round <= self::ROUNDS; $round++) {
            $this->clearFolders();
            $x = $this->insertFolder("X$round");
            $y = $this->insertFolder("Y$round");

            $first = $this->startRequest('POST', '/api/move/', ['items' => [['type' => 'folder', 'id' => $x]], 'target' => $y], 'alice');
            $second = $this->startRequest('POST', '/api/move/', ['items' => [['type' => 'folder', 'id' => $y]], 'target' => $x], 'alice');
            $a = $this->waitForWorker($first, 15);
            $b = $this->waitForWorker($second, 15);

            $this->assertNotNull($a, "round $round: first move did not finish");
            $this->assertNotNull($b, "round $round: second move did not finish");
            $statuses = [$a['status'], $b['status']];
            sort($statuses);
            $this->assertSame([200, 400], $statuses, "round $round: exactly one move must win and one must be refused ({$a['body']} / {$b['body']})");
            $this->assertNoFolderCycle("round $round");
        }
    }

    // ---------- Helpers ----------

    /** Takes the per-user lock on the test connection and keeps the transaction open. */
    private function holdUserLock(int $userId): void
    {
        $this->pdo->beginTransaction();
        $stmt = $this->pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
        $stmt->execute([$userId]);
        $stmt->fetchAll();
    }

    /** Starts one API request in a separate PHP process. Returns the worker index. */
    private function startRequest(string $method, string $path, array $data, string $user): int
    {
        $spec = [
            'config' => $GLOBALS['NOTEBOOK_TEST_DB_CONFIG'],
            'method' => $method,
            'path' => $path,
            'body' => (string) json_encode($data),
            'cookie' => $this->cookieOf($user),
            'csrf' => $this->csrfOf($user),
        ];
        $specFile = $this->tempFile((string) json_encode($spec));
        $out = $this->tempFile('');
        $err = $this->tempFile('');
        $proc = proc_open(
            [PHP_BINARY, self::WORKER, $specFile],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']],
            $pipes,
        );
        $this->assertIsResource($proc, 'could not start the request worker');
        $this->workers[] = ['proc' => $proc, 'out' => $out, 'err' => $err];
        return array_key_last($this->workers);
    }

    private function workerRunning(int $index): bool
    {
        $proc = $this->workers[$index]['proc'];
        return $proc !== null && proc_get_status($proc)['running'];
    }

    /**
     * Waits for a worker to exit. Returns its status and body, or null if it is still running after $seconds.
     *
     * @return array{status: ?int, body: string, stderr: string}|null
     */
    private function waitForWorker(int $index, float $seconds): ?array
    {
        $deadline = microtime(true) + $seconds;
        while ($this->workerRunning($index)) {
            if (microtime(true) >= $deadline) {
                return null;
            }
            usleep(50000);
        }
        $worker = $this->workers[$index];
        if ($worker['proc'] !== null) {
            proc_close($worker['proc']);
            $this->workers[$index]['proc'] = null;
        }
        $decoded = json_decode((string) file_get_contents($worker['out']), true);
        return [
            'status' => is_array($decoded) ? $decoded['status'] : null,
            'body' => is_array($decoded) ? $decoded['body'] : '',
            'stderr' => (string) file_get_contents($worker['err']),
        ];
    }

    /** Kills a worker that is still running (after a failed assertion) and releases its handle. */
    private function discardWorker(int $index): void
    {
        $proc = $this->workers[$index]['proc'];
        if ($proc === null) {
            return;
        }
        if (proc_get_status($proc)['running']) {
            proc_terminate($proc, 9);
        }
        proc_close($proc);
        $this->workers[$index]['proc'] = null;
    }

    private function tempFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'folder-race-');
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;
        return $path;
    }

    /** Empties the folder and note tables with FK checks off, because a cycle would break cascading deletes. */
    private function clearFolders(): void
    {
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            $this->pdo->exec('DELETE FROM notes');
            $this->pdo->exec('DELETE FROM folders');
        } finally {
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /** Walks the parent chain of every folder; a chain longer than the folder count is a cycle. */
    private function assertNoFolderCycle(string $message): void
    {
        $parents = $this->pdo->query('SELECT id, parent_id FROM folders')->fetchAll(PDO::FETCH_KEY_PAIR);
        $limit = count($parents);
        foreach (array_keys($parents) as $id) {
            $current = $id;
            $steps = 0;
            while ($current !== null) {
                if (++$steps > $limit) {
                    $this->fail("$message: folder $id is part of a folder cycle");
                }
                $current = $parents[$current] ?? null;
            }
        }
        $this->addToAssertionCount(1);
    }
}
