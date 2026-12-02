<?php

declare(strict_types=1);

namespace Notebook\Tests;

final class AuthApiTest extends ApiTestCase
{
    public function testApiRequiresLogin(): void
    {
        foreach (['/api/tree/', '/api/folders/', '/api/notes/'] as $path) {
            $response = $this->api('GET', $path, null, null);
            $this->assertJsonError($response, 401, 'authentication required');
        }
    }

    public function testAnonymousDetailReadsAreUnauthorized(): void
    {
        $folder = $this->insertFolder('F');
        $note = $this->insertNote('N', null, null, 'secret');

        $this->assertJsonError($this->api('GET', "/api/folders/$folder/", null, null), 401, 'authentication required');
        $this->assertJsonError($this->api('GET', "/api/notes/$note/", null, null), 401, 'authentication required');
    }

    public function testAnonymousWritesAreUnauthorizedAndChangeNothing(): void
    {
        $folder = $this->insertFolder('F');
        $note = $this->insertNote('N', null, null, 'keep');

        $this->assertJsonError($this->api('POST', '/api/folders/', ['name' => 'X'], null), 401, 'authentication required');
        $this->assertJsonError($this->api('POST', '/api/notes/', [], null), 401, 'authentication required');
        $this->assertJsonError($this->api('PATCH', "/api/folders/$folder/", ['name' => 'Y'], null), 401, 'authentication required');
        $this->assertJsonError($this->api('DELETE', "/api/notes/$note/", null, null), 401, 'authentication required');

        $this->assertSame('F', $this->folderRow($folder)['name']);
        $this->assertSame('keep', $this->noteRow($note)['body']);
    }

    public function testExpiredSessionIsUnauthorized(): void
    {
        $this->expireSession($this->cookieOf('alice'));

        $response = $this->api('GET', '/api/tree/');

        $this->assertJsonError($response, 401, 'authentication required');
    }
}
