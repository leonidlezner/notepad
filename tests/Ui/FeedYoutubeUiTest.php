<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * YouTube links in feed entries (docs/issues/feed-document.md "YouTube", wireframes 17-20, ADR 0015): when the FIRST
 * link of an entry is a YouTube video, the entry shows a player iframe (youtube-nocookie.com embed) between the text and
 * the footer instead of a card, nothing is fetched, nothing is stored. No request leaves the browser: the player's
 * requests are aborted by a context route, and POST /api/link-preview/ is stubbed as in FeedLinkPreviewUiTest.
 */
final class FeedYoutubeUiTest extends BinUiTestCase
{
    private const ID = 'dQw4w9WgXcQ';
    private const EMBED = 'https://www.youtube-nocookie.com/embed/';

    private const STUB_JS = <<<'JS'
    (cfg) => {
      window.__previewCalls = [];
      const original = window.fetch.bind(window);
      window.fetch = (input, init) => {
        const url = typeof input === 'string' ? input : input.url;
        if (new URL(url, location.href).pathname !== '/api/link-preview/') return original(input, init);
        window.__previewCalls.push(JSON.parse(init.body));
        return new Promise((resolve) => {
          if (cfg.hang) return;
          setTimeout(() => resolve(new Response(JSON.stringify(cfg.answer), {
            status: 200,
            headers: { 'Content-Type': 'application/json' },
          })), 0);
        });
      };
    }
    JS;

    private const ANSWER = ['title' => 'An article', 'description' => 'Short text', 'site' => 'example.org'];

    /** Blocks the player's requests (no network), then opens the app and the feed and installs the server stub. */
    private function open(bool $hang = false): void
    {
        $this->context->route('**/youtube-nocookie.com/**', static fn ($route) => $route->abort());
        $this->openApp();
        $this->openFeed();
        $this->page->evaluate(self::STUB_JS, ['answer' => self::ANSWER, 'hang' => $hang]);
    }

    private function openFeed(): void
    {
        $this->row('Ideas')->click();
        $this->page->waitForFunction('document.getElementById("title").value === "Ideas"');
        $this->page->waitForSelector('#feed-text');
    }

    /** @param list<array<string, mixed>> $entries */
    private function seedFeed(array $entries): Note
    {
        return Note::create(owner: $this->user, title: 'Ideas', body: json_encode(['type' => 'feed', 'version' => 1, 'entries' => $entries], JSON_THROW_ON_ERROR), type: 'feed');
    }

    /** @return list<array<string, mixed>> */
    private function calls(): array
    {
        return $this->page->evaluate('() => window.__previewCalls');
    }

    private function entries(): int
    {
        return (int) $this->page->evaluate("() => document.querySelectorAll('#feed-list .feed-entry').length");
    }

    private function cards(): int
    {
        return (int) $this->page->evaluate("() => document.querySelectorAll('#feed-list .feed-preview').length");
    }

    private function waitForEntries(int $count): void
    {
        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-entry').length === $count");
    }

    private function post(string $text): void
    {
        $this->page->fill('#feed-text', $text);
        $this->page->click('#feed-post');
    }

    private function startEdit(int $index = 1): void
    {
        $this->page->click('#feed-list .feed-entry:nth-child(' . $index . ') .feed-edit');
        $this->page->waitForSelector('#feed-list .feed-edit-text');
    }

    private function editEntry(string $text): void
    {
        $this->page->fill('#feed-list .feed-edit-text', $text);
        $this->page->click('#feed-list .feed-entry:nth-child(1) .feed-update');
        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-edit-text').length === 0");
    }

    private function saveFeed(): void
    {
        $this->page->click('#btn-save');
        $this->page->waitForFunction("document.getElementById('btn-save').disabled");
    }

    /** @return array<string, mixed> */
    private function storedEntries(Note $note): array
    {
        $note->refreshFromDb();
        return json_decode($note->body, true, 512, JSON_THROW_ON_ERROR)['entries'];
    }

    /** The first player in the list (its iframe attributes and neighbours), or null. */
    private function player(): ?array
    {
        return $this->page->evaluate(<<<'JS'
        () => {
          const video = document.querySelector('#feed-list .feed-video');
          if (!video) return null;
          const frame = video.querySelector('iframe');
          return {
            prev: video.previousElementSibling?.className ?? null,
            next: video.nextElementSibling?.className ?? null,
            childTags: [...video.children].map((e) => e.tagName),
            src: frame?.getAttribute('src') ?? null,
            loading: frame?.getAttribute('loading') ?? null,
            referrerpolicy: frame?.getAttribute('referrerpolicy') ?? null,
            allow: frame?.getAttribute('allow') ?? null,
            allowfullscreen: frame?.hasAttribute('allowfullscreen') ?? false,
            sandbox: frame?.getAttribute('sandbox') ?? null,
            title: frame?.getAttribute('title') ?? null,
            cards: video.closest('.feed-entry')?.querySelectorAll('.feed-preview').length ?? null,
          };
        }
        JS);
    }

    private function playerCount(): int
    {
        return (int) $this->page->evaluate("() => document.querySelectorAll('#feed-list .feed-video').length");
    }

    public function testFirstYoutubeLinkShowsAPlayerInsteadOfACardAndPostsInstantly(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->open(hang: true);

        $start = microtime(true);
        $this->post('Great talk: https://youtu.be/' . self::ID);
        $this->waitForEntries(1);
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(2.0, $elapsed, 'posting is instant: no wait for a preview');
        $this->assertSame([], $this->calls(), 'no request to the link-preview API');
        $this->assertSame(0, $this->cards());
        $player = $this->player();
        $this->assertNotNull($player, 'the entry shows a player');
        $this->assertSame(self::EMBED . self::ID, $player['src']);
        $this->assertSame('lazy', $player['loading']);
        $this->assertSame('strict-origin-when-cross-origin', $player['referrerpolicy']);
        $this->assertSame('fullscreen; picture-in-picture', $player['allow']);
        $this->assertTrue($player['allowfullscreen']);
        $this->assertSame('allow-scripts allow-same-origin allow-presentation', $player['sandbox']);
        $this->assertSame('YouTube video player', $player['title']);
        $this->assertSame(['IFRAME'], $player['childTags'], 'the player wrapper holds only the iframe');
        $this->assertSame('feed-text', $player['prev'], 'player directly below the text');
        $this->assertSame('feed-foot', $player['next'], 'player directly above the footer');
    }

    /** @return iterable<string, array{0: string}> */
    public static function youtubeFormats(): iterable
    {
        yield 'watch with start time' => ['https://www.youtube.com/watch?v=' . self::ID . '&t=42s'];
        yield 'mobile watch' => ['https://m.youtube.com/watch?v=' . self::ID . '&feature=share'];
        yield 'music' => ['https://music.youtube.com/watch?v=' . self::ID];
        yield 'shorts' => ['https://www.youtube.com/shorts/' . self::ID];
        yield 'embed' => ['https://www.youtube.com/embed/' . self::ID];
        yield 'short link with tracking and hash' => ['https://youtu.be/' . self::ID . '?si=abc#t=5'];
    }

    #[DataProvider('youtubeFormats')]
    public function testEveryYoutubeFormatGivesAPlayerWithTheIdOnly(string $url): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->open();

        $this->post($url);
        $this->page->waitForSelector('#feed-list .feed-video');

        $this->assertSame(self::EMBED . self::ID, $this->player()['src'], 'no start time in the embed');
        $this->assertSame([], $this->calls());
    }

    /** @return iterable<string, array{0: string}> */
    public static function notYoutube(): iterable
    {
        yield 'id of 10 characters' => ['https://youtu.be/dQw4w9WgXc'];
        yield 'id of 12 characters' => ['https://youtu.be/dQw4w9WgXcQQ'];
        yield 'watch without v' => ['https://www.youtube.com/watch'];
        yield 'channel' => ['https://www.youtube.com/channel/UC1234567890'];
        yield 'lookalike domain' => ['https://youtube.com.evil.example/watch?v=' . self::ID];
        yield 'youtube in a path' => ['https://evil.example/youtube.com/watch?v=' . self::ID];
    }

    #[DataProvider('notYoutube')]
    public function testNonYoutubeLinksGetACardNotAPlayer(string $url): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->open();

        $this->post("Read $url");
        $this->page->waitForSelector('#feed-list .feed-preview');

        $this->assertSame(0, $this->playerCount());
        $this->assertSame([['url' => $url]], $this->calls());
    }

    public function testYoutubeLinkThatIsNotTheFirstGivesNoPlayer(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->open();

        $this->post('See https://example.org/a and https://youtu.be/' . self::ID);
        $this->page->waitForSelector('#feed-list .feed-preview');

        $this->assertSame(0, $this->playerCount(), 'the first link decides');
        $this->assertSame([['url' => 'https://example.org/a']], $this->calls(), 'the first link gets the card flow');
    }

    public function testYoutubeLinkInsideCodeIsNotTheFirstLink(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->open();

        $this->post('`https://youtu.be/' . self::ID . '` and https://example.org/a');
        $this->page->waitForSelector('#feed-list .feed-preview');

        $this->assertSame(0, $this->playerCount());
        $this->assertSame([['url' => 'https://example.org/a']], $this->calls());
    }

    public function testMarkdownLinkToYoutubeGivesThePlayer(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->open();

        $this->post('[talk](https://youtu.be/' . self::ID . ')');
        $this->page->waitForSelector('#feed-list .feed-video');

        $this->assertSame(self::EMBED . self::ID, $this->player()['src']);
        $this->assertSame([], $this->calls());
    }

    public function testPlayerIsNotStoredInTheEntry(): void
    {
        $feed = Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->open();

        $this->post('Great talk: https://youtu.be/' . self::ID);
        $this->page->waitForSelector('#feed-list .feed-video');
        $this->saveFeed();

        $stored = $this->storedEntries($feed)[0];
        $this->assertArrayNotHasKey('preview', $stored);
        $this->assertSame('Great talk: https://youtu.be/' . self::ID, $stored['text']);
    }

    public function testEditingToAYoutubeFirstLinkRemovesTheStoredPreviewWithoutRequest(): void
    {
        $feed = $this->seedFeed([['id' => 'p', 'text' => 'Read https://example.org/a', 'created_at' => '2026-01-01T10:00:00Z',
            'preview' => ['url' => 'https://example.org/a', 'title' => 'Stored', 'description' => '', 'site' => 'example.org']]]);
        $this->open();
        $this->page->waitForSelector('#feed-list .feed-preview');

        $this->startEdit(1);
        $this->editEntry('Now watch https://youtu.be/' . self::ID);

        $this->assertSame([], $this->calls(), 'no request when the first link becomes YouTube');
        $this->assertSame(0, $this->cards());
        $this->assertSame(self::EMBED . self::ID, $this->player()['src']);
        $this->saveFeed();
        $this->assertArrayNotHasKey('preview', $this->storedEntries($feed)[0]);
    }

    public function testEditingFromYoutubeToANormalLinkFetchesThePreview(): void
    {
        $feed = $this->seedFeed([['id' => 'p', 'text' => 'Talk https://youtu.be/' . self::ID, 'created_at' => '2026-01-01T10:00:00Z']]);
        $this->open();
        $this->page->waitForSelector('#feed-list .feed-video');

        $this->startEdit(1);
        $this->editEntry('Article https://example.org/b');

        $this->page->waitForSelector('#feed-list .feed-preview');
        $this->assertSame([['url' => 'https://example.org/b']], $this->calls());
        $this->assertNull($this->player());
        $this->saveFeed();
        $this->assertSame('https://example.org/b', $this->storedEntries($feed)[0]['preview']['url']);
    }

    public function testEditingToAnotherVideoChangesThePlayerWithoutRequest(): void
    {
        $this->seedFeed([['id' => 'p', 'text' => 'Talk https://youtu.be/' . self::ID, 'created_at' => '2026-01-01T10:00:00Z']]);
        $this->open();
        $this->page->waitForSelector('#feed-list .feed-video');

        $this->startEdit(1);
        $this->editEntry('Other talk https://youtu.be/aaaaaaaaaaa');

        $this->assertSame([], $this->calls());
        $this->assertSame(self::EMBED . 'aaaaaaaaaaa', $this->player()['src']);
    }

    public function testPlayerIsHiddenWhileEditingAndBackAfterCancel(): void
    {
        $this->seedFeed([['id' => 'p', 'text' => 'Talk https://youtu.be/' . self::ID, 'created_at' => '2026-01-01T10:00:00Z']]);
        $this->open();
        $this->page->waitForSelector('#feed-list .feed-video');

        $this->startEdit(1);
        $this->assertSame(0, $this->playerCount(), 'hidden while editing');

        $this->page->click('#feed-list .feed-entry:nth-child(1) .feed-cancel');
        $this->page->waitForSelector('#feed-list .feed-video');
        $this->assertSame(self::EMBED . self::ID, $this->player()['src']);
    }

    public function testOldEntryWithAStoredPreviewShowsThePlayerNotTheCard(): void
    {
        $this->seedFeed([['id' => 'p', 'text' => 'Talk https://youtu.be/' . self::ID, 'created_at' => '2026-01-01T10:00:00Z',
            'preview' => ['url' => 'https://youtu.be/' . self::ID, 'title' => 'Stored', 'description' => '', 'site' => 'youtube.com']]]);
        $this->open();

        $this->page->waitForSelector('#feed-list .feed-video');
        $this->assertSame(0, $this->cards());
        $this->assertSame([], $this->calls());
    }

    public function testBinnedFeedShowsThePlayerReadOnly(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', deletedAt: self::T_NEW, type: 'feed', body: json_encode(['type' => 'feed', 'version' => 1, 'entries' => [
            ['id' => 'p', 'text' => 'Talk https://youtu.be/' . self::ID, 'created_at' => '2026-01-01T10:00:00Z'],
        ]], JSON_THROW_ON_ERROR));
        $this->context->route('**/youtube-nocookie.com/**', static fn ($route) => $route->abort());
        $this->openApp();

        $this->binRow('Ideas')->locator('.label')->click();
        $this->page->waitForSelector('#feed-list .feed-entry');

        $this->page->waitForSelector('#feed-list .feed-video');
        $this->assertSame(self::EMBED . self::ID, $this->player()['src']);
        $this->assertSame(0, $this->page->locator('#feed .feed-edit')->count());
    }
}
