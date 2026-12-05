<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * Body validation by stored type. Excalidraw bodies must be '' or a JSON object with "type": "excalidraw";
 * markdown bodies stay free text.
 */
final class ExcalidrawBodyApiTest extends ApiTestCase
{
    private const VALID = '{"type":"excalidraw","version":2,"elements":[],"appState":{},"files":{}}';

    /** PUTs a body to a board owned by alice and returns the response (updated_at is always current). */
    private function saveBoard(string $body, ?string $note = null): \Notebook\Response
    {
        $note ??= $this->insertNote('Board', null, null, '', null, null, 'excalidraw');
        $stamp = $this->loadNote($note)['updated_at'];
        return $this->rawApi(
            'PUT',
            "/api/notes/$note/",
            (string) json_encode(['title' => 'Board', 'body' => $body, 'updated_at' => $stamp]),
            'alice',
            $this->csrfOf('alice'),
        );
    }

    public function testEmptyBodyIsAccepted(): void
    {
        $note = $this->insertNote('Board', null, null, '', null, null, 'excalidraw');
        $stamp = $this->loadNote($note)['updated_at'];

        $response = $this->api('PUT', "/api/notes/$note/", ['title' => 'Board', 'body' => '', 'updated_at' => $stamp]);

        $this->assertSame(200, $response->status(), $response->body());
    }

    public function testValidSceneIsStoredVerbatim(): void
    {
        $response = $this->saveBoard(self::VALID);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(self::VALID, $this->noteRow($response->decoded()['id'])['body']);
    }

    public function testSceneWithUnicodeTextIsStoredVerbatim(): void
    {
        $scene = json_encode([
            'type' => 'excalidraw',
            'version' => 2,
            'source' => 'https://excalidraw.com',
            'elements' => [['id' => 'txt-1', 'type' => 'text', 'text' => 'Grüße 日本語 ✓ 🙂', 'originalText' => 'Grüße 日本語 ✓ 🙂']],
            'appState' => ['viewBackgroundColor' => '#ffffff', 'gridSize' => null],
            'files' => [],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $response = $this->saveBoard($scene);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame($scene, $this->noteRow($response->decoded()['id'])['body']);
    }

    public function testInvalidJsonBodyIsBadRequest(): void
    {
        $note = $this->insertNote('Board', null, null, '', null, null, 'excalidraw');

        $response = $this->saveBoard('{not json', $note);

        $this->assertSame(400, $response->status(), $response->body());
        $this->assertSame('', $this->noteRow($note)['body']);
    }

    public function testNonObjectJsonIsBadRequest(): void
    {
        foreach (['[]', '["excalidraw"]', '"excalidraw"', '42', 'true', 'null'] as $bad) {
            $response = $this->saveBoard($bad);
            $this->assertSame(400, $response->status(), $bad);
        }
    }

    public function testWrongOrMissingTypeIsBadRequest(): void
    {
        foreach (['{}', '{"elements":[]}', '{"type":"other"}', '{"type":5}', '{"type":["excalidraw"]}'] as $bad) {
            $response = $this->saveBoard($bad);
            $this->assertSame(400, $response->status(), $bad);
        }
    }

    public function testRejectedBodyKeepsPreviousBody(): void
    {
        $note = $this->insertNote('Board', null, null, self::VALID, null, null, 'excalidraw');
        $stamp = $this->loadNote($note)['updated_at'];

        $response = $this->rawApi(
            'PUT',
            "/api/notes/$note/",
            (string) json_encode(['title' => 'Board', 'body' => '{"type":"other"}', 'updated_at' => $stamp]),
            'alice',
            $this->csrfOf('alice'),
        );

        $this->assertSame(400, $response->status());
        $this->assertSame(self::VALID, $this->noteRow($note)['body']);
    }

    public function testMarkdownBodyIsNotValidatedAsScene(): void
    {
        $note = $this->insertNote('Text', null, null, '');
        $stamp = $this->loadNote($note)['updated_at'];

        $response = $this->api('PUT', "/api/notes/$note/", ['title' => 'Text', 'body' => '{not json', 'updated_at' => $stamp]);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame('{not json', $this->noteRow($note)['body']);
    }
}
