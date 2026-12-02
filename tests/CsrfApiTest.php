<?php

declare(strict_types=1);

namespace Notebook\Tests;

final class CsrfApiTest extends ApiTestCase
{
    public function testUnsafeRequestWithoutCsrfHeaderIsForbiddenJson(): void
    {
        $response = $this->rawApi('POST', '/api/folders/', '{"name":"X"}', 'alice', null);

        $this->assertJsonError($response, 403, 'CSRF verification failed');
        $this->assertSame(0, $this->folderCount());
    }

    public function testWrongCsrfTokenIsForbiddenAndChangesNothing(): void
    {
        $folder = $this->insertFolder('F');
        $note = $this->insertNote('N', null, null, 'keep');
        $wrong = str_repeat('0', 64);
        $requests = [
            ['POST', '/api/folders/', '{"name":"X"}'],
            ['PATCH', "/api/folders/$folder/", '{"name":"Y"}'],
            ['DELETE', "/api/folders/$folder/", ''],
            ['POST', '/api/notes/', '{}'],
            ['PUT', "/api/notes/$note/", '{"title":"x","body":"x","updated_at":"x"}'],
            ['DELETE', "/api/notes/$note/", ''],
        ];
        foreach ($requests as [$method, $path, $body]) {
            $response = $this->rawApi($method, $path, $body, 'alice', $wrong);
            $this->assertJsonError($response, 403, 'CSRF verification failed');
        }
        $this->assertSame('F', $this->folderRow($folder)['name']);
        $this->assertSame(['N', 'keep'], [$this->noteRow($note)['title'], $this->noteRow($note)['body']]);
        $this->assertSame(1, $this->folderCount());
        $this->assertSame(1, $this->noteCount());
    }

    public function testCsrfTokenFromAnotherSessionIsForbidden(): void
    {
        $this->loginAs('bob');
        $bobToken = $this->csrfOf('bob');

        $response = $this->rawApi('POST', '/api/folders/', '{"name":"X"}', 'alice', $bobToken);

        $this->assertJsonError($response, 403, 'CSRF verification failed');
        $this->assertSame(0, $this->folderCount());
    }

    public function testCorrectCsrfHeaderIsAccepted(): void
    {
        $response = $this->api('POST', '/api/folders/', ['name' => 'X']);

        $this->assertSame(201, $response->status());
    }

    public function testSafeMethodsDoNotNeedCsrfHeader(): void
    {
        $response = $this->rawApi('GET', '/api/tree/', '', 'alice', null);

        $this->assertSame(200, $response->status());
    }

    public function testAnonymousUnsafeRequestGets401BeforeCsrfCheck(): void
    {
        $response = $this->rawApi('POST', '/api/folders/', '{"name":"X"}', null, null);

        $this->assertJsonError($response, 401, 'authentication required');
        $this->assertSame(0, $this->folderCount());
    }
}
