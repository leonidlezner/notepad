<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * Deleting folders nested deeper than MySQL's 15-level cascade limit (error 3008).
 * DELETE /api/folders/{id}/ and POST /api/delete/ must remove the whole subtree and its notes.
 */
final class DeepDeleteApiTest extends BulkApiTestCase
{
    private const DELETE_STATEMENT_BUDGET = 150;

    /**
     * Alice owns a chain of $length folders with notes at the top, the middle and the deepest level.
     * Bob owns a small chain with a note, and alice has an unrelated folder with a note.
     *
     * @return array{chain: list<string>, notes: array{top: string, middle: string, deepest: string}, bobChain: list<string>, bobNote: string, other: string, otherNote: string}
     */
    private function deepFixture(int $length): array
    {
        $chain = $this->buildChain($length);
        $middle = intdiv($length, 2);
        $notes = [
            'top' => $this->insertNote('Top', $chain[0]),
            'middle' => $this->insertNote('Middle', $chain[$middle]),
            'deepest' => $this->insertNote('Deepest', $chain[$length - 1]),
        ];
        $bobChain = $this->buildChain(3, $this->bobId);
        $bobNote = $this->insertNote('Bob', $bobChain[2], $this->bobId);
        $other = $this->insertFolder('Unrelated');
        $otherNote = $this->insertNote('Unrelated note', $other);

        return compact('chain', 'notes', 'bobChain', 'bobNote', 'other', 'otherNote');
    }

    /** Asserts that nothing of the given fixture below (and including) the top folder is left, and the others are untouched. */
    private function assertWholeChainGone(array $fixture): void
    {
        foreach ($fixture['chain'] as $folder) {
            $this->assertNull($this->folderRow($folder), "folder $folder should be gone");
        }
        foreach ($fixture['notes'] as $label => $note) {
            $this->assertNull($this->noteRow($note), "$label note should be gone");
        }
        $this->assertNotNull($this->folderRow($fixture['other']), 'unrelated folder must stay');
        $this->assertNotNull($this->noteRow($fixture['otherNote']), 'unrelated note must stay');
        foreach ($fixture['bobChain'] as $folder) {
            $this->assertNotNull($this->folderRow($folder), 'bob\'s folders must stay');
        }
        $this->assertNotNull($this->noteRow($fixture['bobNote']), 'bob\'s note must stay');
    }

    public function testDeleteFolderEndpointRemovesFortyDeepChainAndItsNotes(): void
    {
        $fixture = $this->deepFixture(40);

        $response = $this->api('DELETE', '/api/folders/' . $fixture['chain'][0] . '/');

        $this->assertSame(204, $response->status(), $response->body());
        $this->assertWholeChainGone($fixture);
    }

    public function testDeleteFolderEndpointRemovesSixtyFourDeepChainAndItsNotes(): void
    {
        $fixture = $this->deepFixture(64);

        $response = $this->api('DELETE', '/api/folders/' . $fixture['chain'][0] . '/');

        $this->assertSame(204, $response->status(), $response->body());
        $this->assertWholeChainGone($fixture);
    }

    public function testBulkDeleteOfTopFolderOf40DeepChainReturnsCountsAndRemovesChain(): void
    {
        $fixture = $this->deepFixture(40);

        $response = $this->delete([$this->item('folder', $fixture['chain'][0])]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['deleted' => ['folders' => 1, 'notes' => 0]], $response->decoded());
        $this->assertWholeChainGone($fixture);
    }

    public function testBulkDeleteOfTopFolderOf64DeepChainReturnsCountsAndRemovesChain(): void
    {
        $fixture = $this->deepFixture(64);

        $response = $this->delete([$this->item('folder', $fixture['chain'][0])]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(['deleted' => ['folders' => 1, 'notes' => 0]], $response->decoded());
        $this->assertWholeChainGone($fixture);
    }

    public function testDeleteMiddleFolderOfFortyDeepChainKeepsAncestors(): void
    {
        $fixture = $this->deepFixture(40);
        $middle = $fixture['chain'][20];

        $response = $this->api('DELETE', "/api/folders/$middle/");

        $this->assertSame(204, $response->status(), $response->body());
        for ($i = 0; $i < 20; $i++) {
            $this->assertNotNull($this->folderRow($fixture['chain'][$i]), "ancestor $i must stay");
        }
        for ($i = 20; $i < 40; $i++) {
            $this->assertNull($this->folderRow($fixture['chain'][$i]), "folder $i below the deleted one must be gone");
        }
        $this->assertNotNull($this->noteRow($fixture['notes']['top']), 'note above the deleted folder must stay');
        $this->assertNull($this->noteRow($fixture['notes']['middle']), 'note in the deleted folder must be gone');
        $this->assertNull($this->noteRow($fixture['notes']['deepest']), 'note below the deleted folder must be gone');
    }

    public function testDeleteFolderOf64DeepChainStaysWithinStatementBudget(): void
    {
        $fixture = $this->deepFixture(64);
        $before = $this->statementCount();

        $response = $this->api('DELETE', '/api/folders/' . $fixture['chain'][0] . '/');

        // The trailing SHOW is counted by the server but not by this assertion; subtract it.
        $statements = $this->statementCount() - $before - 1;
        $this->assertSame(204, $response->status(), $response->body());
        $this->assertLessThanOrEqual(
            self::DELETE_STATEMENT_BUDGET,
            $statements,
            "deleting a 64-deep chain sent $statements statements"
        );
    }

    public function testBobCannotDeleteAliceDeepChain(): void
    {
        $fixture = $this->deepFixture(40);
        $this->loginAs('bob');

        $response = $this->api('DELETE', '/api/folders/' . $fixture['chain'][0] . '/', null, 'bob');

        $this->assertJsonError($response, 404, 'not found');
        $this->assertNotNull($this->folderRow($fixture['chain'][0]));
        $this->assertNotNull($this->noteRow($fixture['notes']['deepest']));
    }

    public function testBulkDeleteOfAliceDeepChainAsBobIsNotFoundAndDeletesNothing(): void
    {
        $fixture = $this->deepFixture(40);
        $this->loginAs('bob');

        $response = $this->delete([$this->item('folder', $fixture['chain'][0])], 'bob');

        $this->assertJsonError($response, 404, 'not found');
        $this->assertNotNull($this->folderRow($fixture['chain'][0]));
        $this->assertNotNull($this->noteRow($fixture['notes']['deepest']));
    }
}
