<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * The feed document type (ADR 0014): POST /api/notes/ takes type "feed", and a feed body is '' or a JSON object
 * with "type": "feed" and an "entries" list. The server checks only this outer shape.
 */
final class FeedApiTest extends ApiTestCase
{
    private const VALID = '{"type":"feed","version":1,"entries":[{"id":"a","text":"hi","created_at":"2026-01-01T10:00:00Z"}]}';

    /** PUTs a body to a feed owned by alice and returns the response (updated_at is always current). */
    private function saveFeed(string $body, ?string $note = null): \Notebook\Response
    {
        $note ??= $this->insertNote('Ideas', null, null, '', null, null, 'feed');
        $stamp = $this->loadNote($note)['updated_at'];
        return $this->rawApi(
            'PUT',
            "/api/notes/$note/",
            (string) json_encode(['title' => 'Ideas', 'body' => $body, 'updated_at' => $stamp]),
            'alice',
            $this->csrfOf('alice'),
        );
    }

    public function testCreateFeedHasEmptyBody(): void
    {
        $response = $this->api('POST', '/api/notes/', ['type' => 'feed', 'title' => 'Ideas']);

        $this->assertSame(201, $response->status(), $response->body());
        $data = $response->decoded();
        $this->assertSame('feed', $data['type']);
        $this->assertSame('', $data['body']);
        $this->assertSame('feed', $this->noteRow($data['id'])['type']);
    }

    public function testUnknownTypeErrorListsFeed(): void
    {
        $response = $this->api('POST', '/api/notes/', ['type' => 'whiteboard']);

        $this->assertSame(400, $response->status(), $response->body());
        $this->assertStringContainsString('feed', (string) $response->decoded()['error']);
        $this->assertSame(0, $this->noteCount());
    }

    public function testEmptyFeedBodyIsAccepted(): void
    {
        $response = $this->saveFeed('');

        $this->assertSame(200, $response->status(), $response->body());
    }

    public function testValidFeedIsStoredVerbatim(): void
    {
        $response = $this->saveFeed(self::VALID);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame(self::VALID, $this->noteRow($response->decoded()['id'])['body']);
    }

    public function testEmptyEntriesListIsAccepted(): void
    {
        $response = $this->saveFeed('{"type":"feed","version":1,"entries":[]}');

        $this->assertSame(200, $response->status(), $response->body());
    }

    public function testFeedWithMultilineAndUnicodeTextIsStoredVerbatim(): void
    {
        $feed = json_encode([
            'type' => 'feed',
            'version' => 1,
            'entries' => [['id' => 'b', 'text' => "Grüße 日本語 🙂\nsecond line", 'created_at' => '2026-01-01T10:00:00Z']],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $response = $this->saveFeed($feed);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame($feed, $this->noteRow($response->decoded()['id'])['body']);
    }

    public function testInvalidJsonBodyIsBadRequest(): void
    {
        $note = $this->insertNote('Ideas', null, null, '', null, null, 'feed');

        $response = $this->saveFeed('{not json', $note);

        $this->assertSame(400, $response->status(), $response->body());
        $this->assertSame('', $this->noteRow($note)['body']);
    }

    public function testJsonListIsBadRequest(): void
    {
        foreach (['[]', '[{"type":"feed","entries":[]}]', '"feed"', '42', 'null'] as $bad) {
            $response = $this->saveFeed($bad);
            $this->assertSame(400, $response->status(), $bad);
        }
    }

    public function testWrongOrMissingTypeIsBadRequest(): void
    {
        foreach (['{"entries":[]}', '{"type":"excalidraw","entries":[]}', '{"type":"markdown","entries":[]}', '{"type":5,"entries":[]}'] as $bad) {
            $response = $this->saveFeed($bad);
            $this->assertSame(400, $response->status(), $bad);
        }
    }

    public function testMissingEntriesIsBadRequest(): void
    {
        $response = $this->saveFeed('{"type":"feed","version":1}');

        $this->assertSame(400, $response->status(), $response->body());
    }

    public function testEntriesThatAreNotAListAreBadRequest(): void
    {
        foreach (['{"a":"b"}', '"text"', '5', 'null'] as $entries) {
            $response = $this->saveFeed('{"type":"feed","version":1,"entries":' . $entries . '}');
            $this->assertSame(400, $response->status(), $entries);
        }
    }

    public function testRejectedFeedBodyKeepsPreviousBody(): void
    {
        $note = $this->insertNote('Ideas', null, null, self::VALID, null, null, 'feed');

        $response = $this->saveFeed('{"type":"feed","entries":"nope"}', $note);

        $this->assertSame(400, $response->status());
        $this->assertSame(self::VALID, $this->noteRow($note)['body']);
    }

    public function testFeedEntriesWithLinkPreviewsAreStoredAsSent(): void
    {
        $feed = json_encode([
            'type' => 'feed',
            'version' => 1,
            'entries' => [
                [
                    'id' => 'p1',
                    'text' => 'Read [this](https://example.com/a)',
                    'created_at' => '2026-01-01T10:00:00Z',
                    'preview' => [
                        'url' => 'https://example.com/a',
                        'title' => 'Social & <b>title</b>',
                        'description' => 'About it',
                        'site' => 'Example News',
                    ],
                ],
                ['id' => 'p2', 'text' => 'No link', 'created_at' => '2026-01-01T09:00:00Z'],
            ],
        ], JSON_THROW_ON_ERROR);

        $response = $this->saveFeed($feed);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame($feed, $this->noteRow($response->decoded()['id'])['body']);
    }

    public function testChangingMarkdownToFeedIsBadRequest(): void
    {
        $note = $this->insertNote('Text', null, null, 'text');
        $stamp = $this->loadNote($note)['updated_at'];

        $response = $this->api('PUT', "/api/notes/$note/", [
            'type' => 'feed',
            'title' => 'Text',
            'body' => self::VALID,
            'updated_at' => $stamp,
        ]);

        $this->assertSame(400, $response->status(), $response->body());
        $this->assertSame('markdown', $this->noteRow($note)['type']);
    }

    public function testChangingFeedToMarkdownIsBadRequest(): void
    {
        $note = $this->insertNote('Ideas', null, null, self::VALID, null, null, 'feed');
        $stamp = $this->loadNote($note)['updated_at'];

        $response = $this->api('PUT', "/api/notes/$note/", [
            'type' => 'markdown',
            'title' => 'Ideas',
            'body' => 'plain',
            'updated_at' => $stamp,
        ]);

        $this->assertSame(400, $response->status(), $response->body());
        $this->assertSame('feed', $this->noteRow($note)['type']);
        $this->assertSame(self::VALID, $this->noteRow($note)['body']);
    }

    public function testMarkdownBodyStillAcceptsJsonLookingText(): void
    {
        $note = $this->insertNote('Text', null, null, '');
        $stamp = $this->loadNote($note)['updated_at'];

        $response = $this->api('PUT', "/api/notes/$note/", ['title' => 'Text', 'body' => '{"entries":"x"}', 'updated_at' => $stamp]);

        $this->assertSame(200, $response->status(), $response->body());
    }

    public function testAnotherUsersFeedIsNotFound(): void
    {
        $bobFeed = $this->insertNote('Bob ideas', null, $this->bobId, self::VALID, null, null, 'feed');

        $get = $this->api('GET', "/api/notes/$bobFeed/");
        $this->assertSame(404, $get->status(), $get->body());

        $put = $this->api('PUT', "/api/notes/$bobFeed/", [
            'title' => 'Hijack',
            'body' => '',
            'updated_at' => '2026-01-01T00:00:00.000000+00:00',
        ]);
        $this->assertSame(404, $put->status(), $put->body());
        $this->assertSame(self::VALID, $this->noteRow($bobFeed)['body']);
    }

    public function testFeedEntriesWithUpdatedAtAreAcceptedAndStoredAsSent(): void
    {
        $body = '{"type":"feed","version":1,"entries":[{"id":"a","text":"edited","created_at":"2026-01-01T10:00:00Z","updated_at":"2026-01-02T11:00:00Z"},{"id":"b","text":"plain","created_at":"2026-01-01T09:00:00Z"}]}';

        $response = $this->saveFeed($body);

        $this->assertSame(200, $response->status(), $response->body());
        $this->assertSame($body, $this->noteRow($response->decoded()['id'])['body']);
    }
}
