<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * A change to one feed entry must not reload the YouTube players of the other entries (docs/issues/feed-keep-videos-on-change.md):
 * the player's iframe node is marked in JS and must still be the same connected node with the same src after a change.
 * Entries newest first: "Newest" (plain), the video entry (middle), "Older" (plain). Player requests are aborted.
 */
final class FeedKeepVideosUiTest extends BinUiTestCase
{
    private const ID = 'dQw4w9WgXcQ';
    private const OTHER_ID = 'aaaaaaaaaaa';
    private const EMBED = 'https://www.youtube-nocookie.com/embed/';

    private const VIDEO = 'Talk https://youtu.be/' . self::ID;

    /** @param list<array<string, mixed>> $entries */
    private function seedFeed(array $entries): Note
    {
        return Note::create(owner: $this->user, title: 'Ideas', body: json_encode(['type' => 'feed', 'version' => 1, 'entries' => $entries], JSON_THROW_ON_ERROR), type: 'feed');
    }

    /** @return list<array<string, mixed>> */
    private function threeEntries(string $videoText = self::VIDEO): array
    {
        return [
            ['id' => 'n', 'text' => 'Newest', 'created_at' => '2026-01-03T10:00:00Z'],
            ['id' => 'v', 'text' => $videoText, 'created_at' => '2026-01-02T10:00:00Z'],
            ['id' => 'o', 'text' => 'Older', 'created_at' => '2026-01-01T10:00:00Z'],
        ];
    }

    private function open(): void
    {
        $this->context->route('**/youtube-nocookie.com/**', static fn ($route) => $route->abort());
        $this->openApp();
        $this->row('Ideas')->click();
        $this->page->waitForFunction('document.getElementById("title").value === "Ideas"');
        $this->page->waitForSelector('#feed-text');
        $this->page->waitForSelector('#feed-list .feed-entry');
    }

    /** Marks the node matching $selector under key $key (node identity and src are remembered). */
    private function mark(string $key, string $selector): void
    {
        $this->page->evaluate(<<<'JS'
        ([key, selector]) => {
          window.__keep ??= {};
          const node = document.querySelector(selector);
          if (!node) throw new Error('no node for ' . selector);
          node.__marker = key;
          window.__keep[key] = { node, src: node.getAttribute('src') };
        }
        JS, [$key, $selector]);
    }

    /** True when the marked node is still the connected node in the document, with its marker and src. */
    private function kept(string $key): bool
    {
        return (bool) $this->page->evaluate(<<<'JS'
        (key) => {
          const kept = window.__keep?.[key];
          if (!kept) return false;
          return kept.node.isConnected
            && kept.node.__marker === key
            && kept.node.getAttribute('src') === kept.src;
        }
        JS, $key);
    }

    private function markPlayer(string $key, int $entry = 2): void
    {
        $this->mark($key, "#feed-list .feed-entry:nth-child($entry) .feed-video iframe");
    }

    private function texts(): array
    {
        return $this->page->evaluate("() => [...document.querySelectorAll('#feed-list .feed-entry .feed-text')].map(e => e.textContent)");
    }

    private function playerCount(): int
    {
        return (int) $this->page->evaluate("() => document.querySelectorAll('#feed-list .feed-video iframe').length");
    }

    private function post(string $text): void
    {
        $this->page->fill('#feed-text', $text);
        $this->page->click('#feed-post');
        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-entry').length === 4");
    }

    private function startEdit(int $entry): void
    {
        $this->page->click("#feed-list .feed-entry:nth-child($entry) .feed-edit");
        $this->page->waitForSelector('#feed-list .feed-edit-text');
    }

    public function testPostKeepsTheVideoIframe(): void
    {
        $this->seedFeed($this->threeEntries());
        $this->open();
        $this->page->waitForSelector('#feed-list .feed-video');
        $src = self::EMBED . self::ID;
        $this->markPlayer('A');

        $this->post('Fresh thought');

        $this->assertTrue($this->kept('A'), 'same iframe node, marker and src after posting');
        $this->assertSame(['Fresh thought', 'Newest', self::VIDEO, 'Older'], $this->texts(), 'newest first');
        $this->assertSame($src, $this->page->evaluate("() => document.querySelector('#feed-list .feed-video iframe').getAttribute('src')"));
    }

    public function testDeletingAnotherEntryKeepsTheVideoIframe(): void
    {
        $this->seedFeed($this->threeEntries());
        $this->open();
        $this->page->waitForSelector('#feed-list .feed-video');
        $this->markPlayer('A');

        $this->page->click('#feed-list .feed-entry:nth-child(3) .feed-delete');
        $this->waitForDialog();
        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-entry').length === 2");

        $this->assertTrue($this->kept('A'));
        $this->assertSame(['Newest', self::VIDEO], $this->texts());
    }

    public function testStartingAnEditOnAnotherEntryKeepsTheVideoIframe(): void
    {
        $this->seedFeed($this->threeEntries());
        $this->open();
        $this->page->waitForSelector('#feed-list .feed-video');
        $this->markPlayer('A');

        $this->startEdit(1);

        $this->assertTrue($this->kept('A'));
    }

    public function testUpdatingAnotherEntryKeepsTheVideoIframe(): void
    {
        $this->seedFeed($this->threeEntries());
        $this->open();
        $this->page->waitForSelector('#feed-list .feed-video');
        $this->markPlayer('A');

        $this->startEdit(1);
        $this->page->fill('#feed-list .feed-edit-text', 'Newest, changed');
        $this->page->click('#feed-list .feed-entry:nth-child(1) .feed-update');
        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-edit-text').length === 0");

        $this->assertTrue($this->kept('A'));
        $this->assertSame(['Newest, changed', self::VIDEO, 'Older'], $this->texts());
    }

    public function testCancellingAnotherEntryKeepsTheVideoIframe(): void
    {
        $this->seedFeed($this->threeEntries());
        $this->open();
        $this->page->waitForSelector('#feed-list .feed-video');
        $this->markPlayer('A');

        $this->startEdit(3);
        $this->page->click('#feed-list .feed-entry:nth-child(3) .feed-cancel');
        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-edit-text').length === 0");

        $this->assertTrue($this->kept('A'));
    }

    public function testEditingTheVideoEntryStillShowsTheVideoAfterUpdateAndCancel(): void
    {
        $this->seedFeed($this->threeEntries());
        $this->open();
        $this->page->waitForSelector('#feed-list .feed-video');

        $this->startEdit(2);
        $this->page->fill('#feed-list .feed-edit-text', 'Talk changed https://youtu.be/' . self::ID);
        $this->page->click('#feed-list .feed-entry:nth-child(2) .feed-update');
        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-edit-text').length === 0");
        $this->page->waitForSelector('#feed-list .feed-video iframe');
        $this->assertSame(self::EMBED . self::ID, $this->page->evaluate("() => document.querySelector('#feed-list .feed-video iframe').getAttribute('src')"));

        $this->startEdit(2);
        $this->page->click('#feed-list .feed-entry:nth-child(2) .feed-cancel');
        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-edit-text').length === 0");
        $this->page->waitForSelector('#feed-list .feed-video iframe');
        $this->assertSame(self::EMBED . self::ID, $this->page->evaluate("() => document.querySelector('#feed-list .feed-video iframe').getAttribute('src')"));
    }

    public function testDeletingTheVideoEntryRemovesItsIframeAndKeepsOrder(): void
    {
        $this->seedFeed($this->threeEntries());
        $this->open();
        $this->page->waitForSelector('#feed-list .feed-video');

        $this->page->click('#feed-list .feed-entry:nth-child(2) .feed-delete');
        $this->waitForDialog();
        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-video').length === 0");

        $this->assertSame(0, $this->playerCount());
        $this->assertSame(['Newest', 'Older'], $this->texts());
    }

    public function testDeletingTheLastEntryShowsTheEmptyState(): void
    {
        $this->seedFeed([['id' => 'v', 'text' => self::VIDEO, 'created_at' => '2026-01-02T10:00:00Z']]);
        $this->open();
        $this->page->waitForSelector('#feed-list .feed-video');

        $this->page->click('#feed-list .feed-entry:nth-child(1) .feed-delete');
        $this->waitForDialog();
        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-entry').length === 0");

        $this->assertSame(0, $this->playerCount());
    }

    public function testReloadingShowsAllVideos(): void
    {
        $this->seedFeed([
            ['id' => 'a', 'text' => self::VIDEO, 'created_at' => '2026-01-02T10:00:00Z'],
            ['id' => 'b', 'text' => 'More https://youtu.be/' . self::OTHER_ID, 'created_at' => '2026-01-01T10:00:00Z'],
        ]);
        $this->open();
        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-video iframe').length === 2");
        $this->reloadApp();
        $this->row('Ideas')->click();
        $this->page->waitForSelector('#feed-text');
        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-video iframe').length === 2");

        $this->assertSame(2, $this->playerCount());
    }

    public function testTwoVideosSurviveAChangeToAThirdEntry(): void
    {
        $this->seedFeed([
            ['id' => 'a', 'text' => self::VIDEO, 'created_at' => '2026-01-03T10:00:00Z'],
            ['id' => 'b', 'text' => 'More https://youtu.be/' . self::OTHER_ID, 'created_at' => '2026-01-02T10:00:00Z'],
            ['id' => 'c', 'text' => 'Plain', 'created_at' => '2026-01-01T10:00:00Z'],
        ]);
        $this->open();
        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-video iframe').length === 2");
        $this->mark('A', '#feed-list .feed-entry:nth-child(1) .feed-video iframe');
        $this->mark('B', '#feed-list .feed-entry:nth-child(2) .feed-video iframe');

        $this->startEdit(3);
        $this->page->fill('#feed-list .feed-edit-text', 'Plain, changed');
        $this->page->click('#feed-list .feed-entry:nth-child(3) .feed-update');
        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-edit-text').length === 0");

        $this->assertTrue($this->kept('A'));
        $this->assertTrue($this->kept('B'));
    }

    public function testUnchangedEntryKeepsItsElementAndEditButton(): void
    {
        $this->seedFeed($this->threeEntries());
        $this->open();
        $this->page->waitForSelector('#feed-list .feed-video');
        $this->mark('LI', '#feed-list .feed-entry:nth-child(3)');
        $this->mark('BTN', '#feed-list .feed-entry:nth-child(3) .feed-edit');

        $this->post('Fresh thought');

        $this->assertTrue($this->kept('LI'), 'the untouched entry keeps its li node');
        $this->assertTrue($this->kept('BTN'), 'the untouched entry keeps its edit button');
    }
}
