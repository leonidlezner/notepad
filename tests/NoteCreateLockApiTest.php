<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * Note creation takes the per-user lock (UserRepository::lock) before it checks the folder and inserts, so it cannot
 * land in a folder that is binned at the same moment. As in BinLockApiTest, the request runs in a separate PHP process.
 */
final class NoteCreateLockApiTest extends ApiTestCase
{
    use RequestWorkers;

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->releaseWorkers();
        parent::tearDown();
    }

    public function testCreateWithoutFolderWaitsForAnotherRequestHoldingTheUsersLock(): void
    {
        $this->holdUserLock($this->aliceId);

        $index = $this->startRequest('POST', '/api/notes/', []);
        usleep(1500000);

        $this->assertTrue($this->workerRunning($index), 'note creation finished while alice\'s lock was held: it does not wait for the per-user lock');
        $this->assertSame(0, $this->noteCount(), 'database must be unchanged while the lock is held');

        $this->pdo->commit();
        $result = $this->waitForWorker($index, 5);
        $this->assertNotNull($result, 'note creation did not finish after the lock was released');
        $this->assertSame(201, $result['status'], $result['body'] . $result['stderr']);
        $this->assertSame(1, $this->noteCount());
    }

    public function testCreateInFolderWaitsForAnotherRequestHoldingTheUsersLock(): void
    {
        $folder = $this->insertFolder('Live');
        $this->holdUserLock($this->aliceId);

        $index = $this->startRequest('POST', '/api/notes/', ['folder' => $folder]);
        usleep(1500000);

        $this->assertTrue($this->workerRunning($index), 'note creation finished while alice\'s lock was held: it does not wait for the per-user lock');
        $this->assertSame(0, $this->noteCount(), 'database must be unchanged while the lock is held');

        $this->pdo->commit();
        $result = $this->waitForWorker($index, 5);
        $this->assertNotNull($result, 'note creation did not finish after the lock was released');
        $this->assertSame(201, $result['status'], $result['body'] . $result['stderr']);
        $this->assertSame($folder, $this->pdo->query('SELECT folder_id FROM notes')->fetchColumn());
    }

    /**
     * The folder is binned by another request while the create waits for the lock. The create must answer 404 and
     * must not leave a live note inside the binned folder.
     */
    public function testCreateWaitingWhileFolderIsBinnedAnswers404AndCreatesNothing(): void
    {
        $folder = $this->insertFolder('Doomed');
        $this->holdUserLock($this->aliceId);

        $index = $this->startRequest('POST', '/api/notes/', ['folder' => $folder]);
        usleep(1500000);
        $this->assertTrue($this->workerRunning($index), 'note creation finished while alice\'s lock was held: it does not wait for the per-user lock');

        // The other request bins the folder inside the lock holder's transaction, then releases the lock.
        $this->pdo->prepare('UPDATE folders SET deleted_at = NOW(6) WHERE id = ?')->execute([$folder]);
        $this->pdo->commit();

        $result = $this->waitForWorker($index, 5);
        $this->assertNotNull($result, 'note creation did not finish after the lock was released');
        $this->assertSame(404, $result['status'], 'a create into a folder binned meanwhile must answer 404: ' . $result['body'] . $result['stderr']);
        $this->assertSame(0, $this->noteCount(), 'no note may be created inside a binned folder');
    }

    public function testCreateInAlreadyBinnedFolderAnswers404(): void
    {
        $folder = $this->insertFolder('Binned');
        $this->setDeletedAt('folders', [$folder], '2026-01-01 00:00:00.000000');

        $response = $this->api('POST', '/api/notes/', ['folder' => $folder]);

        $this->assertJsonError($response, 404, 'not found');
        $this->assertSame(0, $this->noteCount());
    }

    /** Takes the per-user lock on the test connection and keeps the transaction open. */
    private function holdUserLock(int $userId): void
    {
        $this->pdo->beginTransaction();
        $stmt = $this->pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
        $stmt->execute([$userId]);
        $stmt->fetchAll();
    }
}
