<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * PUT /api/notes/<id>/ locks the note row (SELECT ... FOR UPDATE), checks updated_at and updates in one transaction,
 * so a save based on an old version cannot overwrite a newer one. The test holds the note row lock on its own
 * connection while the PUT runs in a separate PHP process, then changes the note and commits.
 */
final class NoteSaveRaceApiTest extends ApiTestCase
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

    public function testSaveWithCurrentVersionWaitsForTheRowLockAndThenSucceeds(): void
    {
        $note = $this->insertNote('Orig');
        $stamp = $this->loadNote($note)['updated_at'];
        $this->holdNoteLock($note);

        $index = $this->startRequest('PUT', "/api/notes/$note/", ['title' => 'Mine', 'body' => 'mine', 'updated_at' => $stamp]);
        usleep(1500000);
        $this->assertTrue($this->workerRunning($index), 'save finished while the note row was locked by another connection');
        $this->assertSame('Orig', $this->noteRow($note)['title']);

        $this->pdo->commit();
        $result = $this->waitForWorker($index, 5);
        $this->assertNotNull($result, 'save did not finish after the lock was released');
        $this->assertSame(200, $result['status'], $result['body'] . $result['stderr']);
        $this->assertSame('Mine', $this->noteRow($note)['title']);
    }

    public function testStaleSaveWaitingForAConcurrentSaveAnswers409AndKeepsTheOtherSave(): void
    {
        $note = $this->insertNote('Orig');
        $stale = $this->loadNote($note)['updated_at'];
        $this->holdNoteLock($note);

        $index = $this->startRequest('PUT', "/api/notes/$note/", ['title' => 'Mine', 'body' => 'mine', 'updated_at' => $stale]);
        usleep(1500000);
        $this->assertTrue($this->workerRunning($index), 'save finished while the note row was locked by another connection');

        // The other save commits first: new title and body, updated_at moved forward.
        $this->pdo->prepare("UPDATE notes SET title = 'Server', body = 'server body', updated_at = NOW(6) + INTERVAL 1 SECOND WHERE id = ?")
            ->execute([$note]);
        $this->pdo->commit();

        $result = $this->waitForWorker($index, 5);
        $this->assertNotNull($result, 'save did not finish after the lock was released');
        $this->assertSame(409, $result['status'], 'a save based on an old updated_at must not win: ' . $result['body'] . $result['stderr']);
        $decoded = json_decode($result['body'], true);
        $this->assertSame('Server', $decoded['current']['title'] ?? null, 'the 409 must carry the server note');
        $this->assertSame('server body', $decoded['current']['body'] ?? null);
        $row = $this->noteRow($note);
        $this->assertSame(['Server', 'server body'], [$row['title'], $row['body']], 'the other save must be stored, not overwritten');
    }

    public function testSaveOfNoteBinnedWhileWaitingAnswers404AndChangesNothing(): void
    {
        $note = $this->insertNote('Orig', null, null, 'orig body');
        $stamp = $this->loadNote($note)['updated_at'];
        $this->holdNoteLock($note);

        $index = $this->startRequest('PUT', "/api/notes/$note/", ['title' => 'Mine', 'body' => 'mine', 'updated_at' => $stamp]);
        usleep(1500000);
        $this->assertTrue($this->workerRunning($index), 'save finished while the note row was locked by another connection');

        // Another request bins the note, then releases the lock.
        $this->pdo->prepare('UPDATE notes SET deleted_at = NOW(6) WHERE id = ?')->execute([$note]);
        $this->pdo->commit();

        $result = $this->waitForWorker($index, 5);
        $this->assertNotNull($result, 'save did not finish after the lock was released');
        $this->assertSame(404, $result['status'], 'a save of a note binned meanwhile must answer 404: ' . $result['body'] . $result['stderr']);
        $row = $this->noteRow($note);
        $this->assertSame(['Orig', 'orig body'], [$row['title'], $row['body']]);
        $this->assertNotNull($row['deleted_at']);
    }

    /** Locks the note row on the test connection and keeps the transaction open. */
    private function holdNoteLock(string $note): void
    {
        $this->pdo->beginTransaction();
        $stmt = $this->pdo->prepare('SELECT id FROM notes WHERE id = ? FOR UPDATE');
        $stmt->execute([$note]);
        $stmt->fetchAll();
    }
}
