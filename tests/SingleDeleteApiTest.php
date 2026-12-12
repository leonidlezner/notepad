<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * DELETE /api/notes/<id>/ and DELETE /api/folders/<id>/ as they are today (before they call TrashService::bin()).
 *
 * Already covered elsewhere, not repeated here: 204 and binning with one timestamp (SoftDeleteApiTest,
 * NoteApiTest::testDeleteNote), a repeat delete of a binned note or folder answers 404 (SoftDeleteApiTest),
 * another user's item answers 404 (OwnershipApiTest), 401 for a note (AuthApiTest), 403 with a wrong token
 * (CsrfApiTest), PUT on a folder answers 405 (FolderApiTest).
 *
 * This class pins what is not covered: uppercase ids, malformed and unknown ids, the 405 for POST on an item,
 * the 401/403 for a folder, and the check order for binned items (login, CSRF, method, then 404).
 */
final class SingleDeleteApiTest extends ApiTestCase
{
    private const BINNED_AT = '2026-01-01 00:00:00.000000';

    public function testDeleteNoteAcceptsUppercaseId(): void
    {
        $note = $this->insertNote('Upper');

        $response = $this->api('DELETE', '/api/notes/' . strtoupper($note) . '/');

        $this->assertSame(204, $response->status(), $response->body());
        $this->assertNoteBinned($note);
    }

    public function testDeleteFolderAcceptsUppercaseId(): void
    {
        $folder = $this->insertFolder('Upper');
        $inside = $this->insertNote('Inside', $folder);

        $response = $this->api('DELETE', '/api/folders/' . strtoupper($folder) . '/');

        $this->assertSame(204, $response->status(), $response->body());
        $this->assertFolderBinned($folder);
        $this->assertNoteBinned($inside);
    }

    public function testMalformedNoteIdIsNotFoundAndChangesNothing(): void
    {
        $note = $this->insertNote('Keep');

        foreach (['not-a-uuid', '11111111-aaaa-4bbb-8ccc-ddddeeeeffffz'] as $bad) {
            $this->assertJsonError($this->api('DELETE', "/api/notes/$bad/"), 404, 'not found');
        }

        $this->assertNoteAlive($note);
    }

    public function testMalformedFolderIdIsNotFoundAndChangesNothing(): void
    {
        $folder = $this->insertFolder('Keep');
        $inside = $this->insertNote('Inside', $folder);

        foreach (['not-a-uuid', '11111111-aaaa-4bbb-8ccc-ddddeeeeffffz'] as $bad) {
            $this->assertJsonError($this->api('DELETE', "/api/folders/$bad/"), 404, 'not found');
        }

        $this->assertFolderAlive($folder);
        $this->assertNoteAlive($inside);
    }

    public function testUnknownValidUuidIsNotFound(): void
    {
        $this->assertJsonError($this->api('DELETE', '/api/notes/' . $this->uuid4() . '/'), 404, 'not found');
        $this->assertJsonError($this->api('DELETE', '/api/folders/' . $this->uuid4() . '/'), 404, 'not found');
    }

    public function testPostOnNoteItemIsMethodNotAllowedAndChangesNothing(): void
    {
        $note = $this->insertNote('Keep');

        $response = $this->api('POST', "/api/notes/$note/", []);

        $this->assertJsonError($response, 405, 'method not allowed');
        $this->assertSame(['DELETE', 'GET', 'PUT'], $this->allowed($response));
        $this->assertNoteAlive($note);
    }

    public function testPostOnFolderItemIsMethodNotAllowedAndChangesNothing(): void
    {
        $folder = $this->insertFolder('Keep');
        $inside = $this->insertNote('Inside', $folder);

        $response = $this->api('POST', "/api/folders/$folder/", []);

        $this->assertJsonError($response, 405, 'method not allowed');
        $this->assertSame(['DELETE', 'GET', 'PATCH'], $this->allowed($response));
        $this->assertFolderAlive($folder);
        $this->assertNoteAlive($inside);
    }

    public function testAnonymousDeleteOfFolderIsUnauthorizedAndChangesNothing(): void
    {
        $folder = $this->insertFolder('Keep');
        $inside = $this->insertNote('Inside', $folder);

        $this->assertJsonError($this->api('DELETE', "/api/folders/$folder/", null, null), 401, 'authentication required');

        $this->assertFolderAlive($folder);
        $this->assertNoteAlive($inside);
    }

    public function testDeleteWithoutCsrfIsForbiddenAndChangesNothing(): void
    {
        $note = $this->insertNote('Keep');
        $folder = $this->insertFolder('Keep');
        $inside = $this->insertNote('Inside', $folder);

        $this->assertJsonError($this->rawApi('DELETE', "/api/notes/$note/", '', 'alice', null), 403, 'CSRF verification failed');
        $this->assertJsonError($this->rawApi('DELETE', "/api/folders/$folder/", '', 'alice', null), 403, 'CSRF verification failed');

        $this->assertNoteAlive($note);
        $this->assertFolderAlive($folder);
        $this->assertNoteAlive($inside);
    }

    public function testCheckOrderForBinnedItemIsLoginThenCsrfThenMethodThenNotFound(): void
    {
        $note = $this->insertNote('Binned');
        $folder = $this->insertFolder('Binned');
        $this->setDeletedAt('notes', [$note], self::BINNED_AT);
        $this->setDeletedAt('folders', [$folder], self::BINNED_AT);

        $this->assertJsonError($this->api('DELETE', "/api/notes/$note/", null, null), 401, 'authentication required');
        $this->assertJsonError($this->rawApi('DELETE', "/api/notes/$note/", '', 'alice', null), 403, 'CSRF verification failed');
        $this->assertSame(405, $this->api('POST', "/api/notes/$note/", [])->status(), 'method is checked before the lookup');
        $this->assertJsonError($this->api('DELETE', "/api/notes/$note/"), 404, 'not found');

        $this->assertJsonError($this->api('DELETE', "/api/folders/$folder/", null, null), 401, 'authentication required');
        $this->assertJsonError($this->rawApi('DELETE', "/api/folders/$folder/", '', 'alice', null), 403, 'CSRF verification failed');
        $this->assertSame(405, $this->api('POST', "/api/folders/$folder/", [])->status(), 'method is checked before the lookup');
        $this->assertJsonError($this->api('DELETE', "/api/folders/$folder/"), 404, 'not found');

        $this->assertSame(self::BINNED_AT, $this->deletedAt('notes', $note), 'a refused request must not change the bin time');
        $this->assertSame(self::BINNED_AT, $this->deletedAt('folders', $folder));
    }

    /** @return list<string> the Allow header split into method names */
    private function allowed(\Notebook\Response $response): array
    {
        $allowed = array_map('trim', explode(',', (string) $response->header('Allow')));
        sort($allowed);
        return $allowed;
    }
}
