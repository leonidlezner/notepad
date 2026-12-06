<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * Check order: login (401), CSRF (403), method (405), validation (400), then lookup (404). A malformed body is a 400
 * even when the target is missing, binned or another user's, so the answer does not depend on what exists.
 * The excalidraw body check and the type check need the stored note, so they stay after the lookup.
 */
final class ValidationBeforeLookupApiTest extends ApiTestCase
{
    /** @return array<string, string> label => note id alice cannot reach: missing, binned or another user's */
    private function unreachableNoteIds(): array
    {
        $binned = $this->insertNote('Binned');
        $this->setDeletedAt('notes', [$binned], '2026-01-01 00:00:00.000000');
        return [
            'missing' => $this->uuid4(),
            'binned' => $binned,
            'foreign' => $this->insertNote('Bobs', null, $this->bobId),
        ];
    }

    /** @return array<string, string> */
    private function unreachableFolderIds(): array
    {
        $binned = $this->insertFolder('Binned');
        $this->setDeletedAt('folders', [$binned], '2026-01-01 00:00:00.000000');
        return [
            'missing' => $this->uuid4(),
            'binned' => $binned,
            'foreign' => $this->insertFolder('Bobs', null, $this->bobId),
        ];
    }

    public function testInvalidNoteBodyIsBadRequestEvenWhenTheNoteIsUnreachable(): void
    {
        $bodies = [
            'not json' => '{not json',
            'list' => '[1, 2]',
            'string' => '"text"',
            'title not a string' => '{"title": 5, "body": "x", "updated_at": "x"}',
            'body not a string' => '{"title": "x", "body": null, "updated_at": "x"}',
            'body is an array' => '{"title": "x", "body": ["a"], "updated_at": "x"}',
            'title too long' => json_encode(['title' => str_repeat('x', 256), 'body' => '', 'updated_at' => 'x']),
        ];
        foreach ($this->unreachableNoteIds() as $label => $note) {
            foreach ($bodies as $bodyLabel => $body) {
                $response = $this->rawApi('PUT', "/api/notes/$note/", $body, 'alice', $this->csrfOf('alice'));
                $this->assertSame(400, $response->status(), "$label note, $bodyLabel: " . $response->body());
            }
        }
    }

    public function testValidNoteBodyForUnreachableNoteAnswers404(): void
    {
        foreach ($this->unreachableNoteIds() as $label => $note) {
            $response = $this->api('PUT', "/api/notes/$note/", ['title' => 'x', 'body' => '', 'updated_at' => 'x']);
            $this->assertJsonError($response, 404, 'not found');
            $this->assertSame(404, $response->status(), "$label note");
        }
    }

    public function testTypeMismatchAndBodyCheckForMissingNoteAnswer404(): void
    {
        $note = $this->uuid4();

        $this->assertJsonError(
            $this->api('PUT', "/api/notes/$note/", ['title' => 'x', 'body' => 'not a scene', 'type' => 'excalidraw', 'updated_at' => 'x']),
            404,
            'not found',
        );
        $this->assertJsonError(
            $this->api('PUT', "/api/notes/$note/", ['title' => 'x', 'body' => 'not a scene', 'updated_at' => 'x']),
            404,
            'not found',
        );
    }

    public function testInvalidFolderNameIsBadRequestEvenWhenTheFolderIsUnreachable(): void
    {
        $bodies = [
            'not json' => '{not json',
            'list' => '[1, 2]',
            'name missing' => '{}',
            'name blank' => '{"name": "   "}',
            'name not a string' => '{"name": 5}',
            'name too long' => json_encode(['name' => str_repeat('x', 256)]),
        ];
        foreach ($this->unreachableFolderIds() as $label => $folder) {
            foreach ($bodies as $bodyLabel => $body) {
                $response = $this->rawApi('PATCH', "/api/folders/$folder/", $body, 'alice', $this->csrfOf('alice'));
                $this->assertSame(400, $response->status(), "$label folder, $bodyLabel: " . $response->body());
            }
        }
    }

    public function testValidFolderNameForUnreachableFolderAnswers404(): void
    {
        foreach ($this->unreachableFolderIds() as $label => $folder) {
            $response = $this->api('PATCH', "/api/folders/$folder/", ['name' => 'Renamed']);
            $this->assertJsonError($response, 404, 'not found');
        }
    }

    public function testAuthenticationAndCsrfStillComeBeforeValidation(): void
    {
        $note = $this->uuid4();

        $anonymous = $this->rawApi('PUT', "/api/notes/$note/", '{not json', null, null);
        $this->assertSame(401, $anonymous->status(), $anonymous->body());

        $noCsrf = $this->rawApi('PUT', "/api/notes/$note/", '{not json', 'alice', null);
        $this->assertSame(403, $noCsrf->status(), $noCsrf->body());
    }
}
