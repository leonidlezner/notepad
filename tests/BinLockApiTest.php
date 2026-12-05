<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * Soft delete and restore take the per-user lock (UserRepository::lock) before they read the tree.
 * As in FolderCycleRaceTest, the request runs in a separate PHP process while this test holds the lock.
 */
final class BinLockApiTest extends ApiTestCase
{
    private const WORKER = __DIR__ . '/Support/request_worker.php';

    /** @var list<array{proc: ?resource, out: string, err: string}> */
    private array $workers = [];

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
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

    public function testBulkDeleteWaitsForAnotherRequestHoldingTheUsersLock(): void
    {
        $note = $this->insertNote('Waiting');
        $this->holdUserLock($this->aliceId);

        $index = $this->startRequest('POST', '/api/delete/', ['items' => [['type' => 'note', 'id' => $note]]]);
        usleep(1500000);

        $this->assertTrue($this->workerRunning($index), 'delete finished while alice\'s lock was held: it does not wait for the per-user lock');
        $this->assertNoteAlive($note, 'database must be unchanged while the lock is held');

        $this->pdo->commit();
        $result = $this->waitForWorker($index, 5);
        $this->assertNotNull($result, 'delete did not finish after the lock was released');
        $this->assertSame(200, $result['status'], $result['body'] . $result['stderr']);
        $this->assertNoteBinned($note);
    }

    public function testSingleNoteDeleteWaitsForAnotherRequestHoldingTheUsersLock(): void
    {
        $note = $this->insertNote('Waiting');
        $this->holdUserLock($this->aliceId);

        $index = $this->startRequest('DELETE', "/api/notes/$note/", []);
        usleep(1500000);

        $this->assertTrue($this->workerRunning($index), 'note delete finished while alice\'s lock was held: it does not wait for the per-user lock');
        $this->assertNoteAlive($note, 'database must be unchanged while the lock is held');

        $this->pdo->commit();
        $result = $this->waitForWorker($index, 5);
        $this->assertNotNull($result, 'note delete did not finish after the lock was released');
        $this->assertSame(204, $result['status'], $result['body'] . $result['stderr']);
        $this->assertNoteBinned($note);
    }

    public function testRestoreWaitsForAnotherRequestHoldingTheUsersLock(): void
    {
        $note = $this->insertNote('Binned');
        $this->assertSame(204, $this->api('DELETE', "/api/notes/$note/")->status());
        $this->holdUserLock($this->aliceId);

        $index = $this->startRequest('POST', '/api/bin/restore/', ['type' => 'note', 'id' => $note]);
        usleep(1500000);

        $this->assertTrue($this->workerRunning($index), 'restore finished while alice\'s lock was held: it does not wait for the per-user lock');
        $this->assertNoteBinned($note, 'database must be unchanged while the lock is held');

        $this->pdo->commit();
        $result = $this->waitForWorker($index, 5);
        $this->assertNotNull($result, 'restore did not finish after the lock was released');
        $this->assertSame(200, $result['status'], $result['body'] . $result['stderr']);
        $this->assertNoteAlive($note);
    }

    public function testEmptyBinWaitsForAnotherRequestHoldingTheUsersLock(): void
    {
        $note = $this->insertNote('Binned');
        $this->assertSame(204, $this->api('DELETE', "/api/notes/$note/")->status());
        $this->holdUserLock($this->aliceId);

        $index = $this->startRequest('DELETE', '/api/bin/', []);
        usleep(1500000);

        $this->assertTrue($this->workerRunning($index), 'empty bin finished while alice\'s lock was held: it does not wait for the per-user lock');
        $this->assertNoteBinned($note, 'database must be unchanged while the lock is held');

        $this->pdo->commit();
        $result = $this->waitForWorker($index, 5);
        $this->assertNotNull($result, 'empty bin did not finish after the lock was released');
        $this->assertSame(200, $result['status'], $result['body'] . $result['stderr']);
        $this->assertNull($this->noteRow($note), 'the binned note must be gone');
    }

    /** Takes the per-user lock on the test connection and keeps the transaction open. */
    private function holdUserLock(int $userId): void
    {
        $this->pdo->beginTransaction();
        $stmt = $this->pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
        $stmt->execute([$userId]);
        $stmt->fetchAll();
    }

    /** Starts one API request as alice in a separate PHP process. Returns the worker index. */
    private function startRequest(string $method, string $path, array $data): int
    {
        $spec = [
            'config' => $GLOBALS['NOTEBOOK_TEST_DB_CONFIG'],
            'method' => $method,
            'path' => $path,
            'body' => (string) json_encode($data),
            'cookie' => $this->cookieOf('alice'),
            'csrf' => $this->csrfOf('alice'),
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

    /** @return array{status: ?int, body: string, stderr: string}|null null while still running after $seconds */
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
        $path = tempnam(sys_get_temp_dir(), 'bin-lock-');
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;
        return $path;
    }
}
