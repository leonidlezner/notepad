<?php

declare(strict_types=1);

namespace Notebook\Tests;

final class ConflictApiTest extends ApiTestCase
{
    public function testSaveRejectsStaleVersion(): void
    {
        $note = $this->insertNote('Orig');
        $stale = $this->loadNote($note)['updated_at'];
        $this->changeNoteElsewhere($note);

        $response = $this->api('PUT', "/api/notes/$note/", ['title' => 'Mine', 'body' => 'Mine', 'updated_at' => $stale]);

        $this->assertSame(409, $response->status());
        $this->assertSame('Changed elsewhere', $response->decoded()['current']['title']);
        $this->assertSame('Changed elsewhere', $this->noteRow($note)['title']);
    }

    public function testStaleSaveLeavesUpdatedAtAlone(): void
    {
        $note = $this->insertNote('Orig');
        $stale = $this->loadNote($note)['updated_at'];
        $this->changeNoteElsewhere($note);
        $before = $this->noteRow($note)['updated_at'];

        $this->api('PUT', "/api/notes/$note/", ['title' => 'Mine', 'body' => 'Mine', 'updated_at' => $stale]);

        $this->assertSame($before, $this->noteRow($note)['updated_at']);
    }

    public function testValidationRunsBeforeConflictCheck(): void
    {
        $note = $this->insertNote('Orig');
        $stale = $this->loadNote($note)['updated_at'];
        $this->changeNoteElsewhere($note);

        $response = $this->api('PUT', "/api/notes/$note/", ['title' => 5, 'body' => '', 'updated_at' => $stale]);

        $this->assertSame(400, $response->status());
    }

    public function testSaveWithForceOverwrites(): void
    {
        $note = $this->insertNote('Orig');

        $response = $this->api('PUT', "/api/notes/$note/", [
            'title' => 'Mine',
            'body' => 'Mine',
            'updated_at' => 'stale',
            'force' => true,
        ]);

        $this->assertSame(200, $response->status());
        $this->assertSame('Mine', $this->noteRow($note)['title']);
    }

    public function testForceSaveStillSetsNewUpdatedAt(): void
    {
        $note = $this->insertNote('Orig', null, null, '', null, '2020-01-01 00:00:00.000000');

        $response = $this->api('PUT', "/api/notes/$note/", [
            'title' => 'Mine',
            'body' => 'Mine',
            'updated_at' => 'stale',
            'force' => true,
        ]);

        $this->assertSame(200, $response->status());
        $this->assertGreaterThan(
            new \DateTimeImmutable('2020-01-01 00:00:00'),
            new \DateTimeImmutable((string) $this->noteRow($note)['updated_at']),
        );
    }

    private function changeNoteElsewhere(string $note): void
    {
        $this->pdo->prepare(
            'UPDATE notes SET title = ?, body = ?, updated_at = NOW(6) + INTERVAL 1 SECOND WHERE id = ?'
        )->execute(['Changed elsewhere', 'x', $note]);
    }
}
