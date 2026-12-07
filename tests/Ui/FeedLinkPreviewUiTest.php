<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * Link preview cards in feed entries (docs/issues/feed-document.md "Markdown entries and link preview", wireframes 9-14,
 * ADR 0015). Posting or updating an entry whose first http(s) link has no stored preview calls POST /api/link-preview/.
 * The server is simulated in the page: window.fetch is wrapped for that path only, so no request leaves the browser.
 */
final class FeedLinkPreviewUiTest extends BinUiTestCase
{
    private const STUB_JS = <<<'JS'
    (cfg) => {
      window.__previewCalls = [];
      window.__previewAborted = false;
      const original = window.fetch.bind(window);
      window.fetch = (input, init) => {
        const url = typeof input === 'string' ? input : input.url;
        if (new URL(url, location.href).pathname !== '/api/link-preview/') return original(input, init);
        window.__previewCalls.push(JSON.parse(init.body));
        return new Promise((resolve, reject) => {
          if (init.signal) {
            init.signal.addEventListener('abort', () => {
              window.__previewAborted = true;
              reject(new DOMException('Aborted', 'AbortError'));
            });
          }
          if (cfg.hang) return;
          setTimeout(() => resolve(new Response(JSON.stringify(cfg.answer), {
            status: cfg.status,
            headers: { 'Content-Type': 'application/json' },
          })), cfg.delayMs);
        });
      };
    }
    JS;

    private const ANSWER = ['title' => 'An article', 'description' => 'Short text', 'site' => 'example.org'];

    /** Installs the server stub; the defaults answer at once with ANSWER. */
    private function stub(array $answer = self::ANSWER, int $status = 200, int $delayMs = 0, bool $hang = false): void
    {
        $this->page->evaluate(self::STUB_JS, ['answer' => $answer, 'status' => $status, 'delayMs' => $delayMs, 'hang' => $hang]);
    }

    /** @return list<array<string, mixed>> */
    private function calls(): array
    {
        return $this->page->evaluate('() => window.__previewCalls');
    }

    /** @param list<array<string, mixed>> $entries */
    private function feedBody(array $entries): string
    {
        return json_encode(['type' => 'feed', 'version' => 1, 'entries' => $entries], JSON_THROW_ON_ERROR);
    }

    private function seedFeed(array $entries): Note
    {
        return Note::create(owner: $this->user, title: 'Ideas', body: $this->feedBody($entries), type: 'feed');
    }

    private function openFeed(): void
    {
        $this->row('Ideas')->click();
        $this->page->waitForFunction('document.getElementById("title").value === "Ideas"');
        $this->page->waitForSelector('#feed-text');
    }

    private function entries(): int
    {
        return (int) $this->page->evaluate("() => document.querySelectorAll('#feed-list .feed-entry').length");
    }

    private function cards(): int
    {
        return (int) $this->page->evaluate("() => document.querySelectorAll('#feed-list .feed-preview').length");
    }

    private function storedEntries(Note $note): array
    {
        $note->refreshFromDb();
        return json_decode($note->body, true, 512, JSON_THROW_ON_ERROR)['entries'];
    }

    private function saveFeed(): void
    {
        $this->page->click('#btn-save');
        $this->page->waitForFunction("document.getElementById('btn-save').disabled");
    }

    private function post(string $text): void
    {
        $this->page->fill('#feed-text', $text);
        $this->page->click('#feed-post');
    }

    private function waitForEntries(int $count): void
    {
        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-entry').length === $count");
    }

    private function startEdit(int $index = 1): void
    {
        $this->page->click('#feed-list .feed-entry:nth-child(' . $index . ') .feed-edit');
        $this->page->waitForSelector('#feed-list .feed-edit-text');
    }

    private function editor(): \Playwright\Locator\LocatorInterface
    {
        return $this->page->locator('#feed-list .feed-edit-text');
    }

    private function previewTitle(): ?string
    {
        return $this->previewInfo()['title'] ?? null;
    }

    private function previewInfo(): ?array
    {
        return $this->page->evaluate(<<<'JS'
        () => {
          const card = document.querySelector('#feed-list .feed-preview');
          if (!card) return null;
          return {
            tag: card.tagName,
            href: card.getAttribute('href'),
            target: card.getAttribute('target'),
            rel: card.getAttribute('rel') || '',
            site: card.querySelector('.feed-preview-site')?.textContent ?? null,
            title: card.querySelector('.feed-preview-title')?.textContent ?? null,
            desc: card.querySelector('.feed-preview-desc')?.textContent ?? null,
            innerTags: [...card.querySelectorAll('*')].map(e => e.tagName),
            prev: card.previousElementSibling?.className ?? null,
            next: card.nextElementSibling?.className ?? null,
          };
        }
        JS);
    }

    public function testPlainTextPostsImmediatelyWithoutRequest(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed();
        $this->stub();

        $this->post('no link in here');

        $this->waitForEntries(1);
        $this->assertSame([], $this->calls());
        $this->assertSame(0, $this->cards());
    }

    public function testLinkPostRequestsPreviewOfFirstLinkOnly(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed();
        $this->stub();

        $this->post('See https://example.org/one and [two](https://example.org/two)');

        $this->page->waitForSelector('#feed-list .feed-preview');
        $this->assertSame([['url' => 'https://example.org/one']], $this->calls());
        $this->assertSame(1, $this->cards(), 'only the first link gets a card');
    }

    public function testMarkdownLinkIsTheFirstLink(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed();
        $this->stub();

        $this->post('[read this](https://example.net/x) then https://example.org/y');

        $this->page->waitForSelector('#feed-list .feed-preview');
        $this->assertSame([['url' => 'https://example.net/x']], $this->calls());
    }

    public function testLinksInsideCodeAreNotPreviewed(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed();
        $this->stub();

        $this->post("use `https://example.org/inline` here\n\n```\nhttps://example.org/fenced\n```");

        $this->waitForEntries(1);
        $this->assertSame([], $this->calls());
        $this->assertSame(0, $this->cards());
    }

    public function testMailtoAndOtherSchemesNeverRequest(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed();
        $this->stub();

        $this->post('mail [me](mailto:me@example.org) or ftp://example.org/file');

        $this->waitForEntries(1);
        $this->assertSame([], $this->calls());
        $this->assertSame(0, $this->cards());
    }

    public function testCardIsOneLinkBelowTheTextWithTextOnlyContent(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed();
        $this->stub([
            'title' => '<b>Bold</b> & title',
            'description' => '<img src=x onerror="window.__xss=1"> desc',
            'site' => 'example.org',
        ]);

        $this->post('Read https://example.org/article');

        $this->page->waitForSelector('#feed-list .feed-preview');
        $info = $this->previewInfo();
        $this->assertSame('A', $info['tag'], 'the whole card is one anchor');
        $this->assertSame('https://example.org/article', $info['href']);
        $this->assertSame('_blank', $info['target']);
        $this->assertStringContainsString('noopener', $info['rel']);
        $this->assertStringContainsString('noreferrer', $info['rel']);
        $this->assertSame('example.org', $info['site']);
        $this->assertSame('<b>Bold</b> & title', $info['title'], 'HTML in the title is shown as text');
        $this->assertStringContainsString('<img', (string) $info['desc']);
        $this->assertSame([], array_values(array_filter($info['innerTags'], fn ($t) => !in_array($t, ['SPAN', 'DIV'], true))), 'no markup inside the card');
        $this->assertSame('feed-text', $info['prev'], 'card directly below the text');
        $this->assertSame('feed-foot', $info['next'], 'card directly above the footer');
        $this->assertNull($this->page->evaluate('() => window.__xss ?? null'));
    }

    public function testEmptyTitleGivesNoCardButPostsEntry(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed();
        $this->stub(['title' => '', 'description' => 'only a description', 'site' => 'example.org']);

        $this->post('Read https://example.org/article');

        $this->waitForEntries(1);
        $this->assertSame(0, $this->cards());
        $this->assertSame(1, count($this->calls()));
    }

    public function testFailedRequestPostsWithoutCard(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed();
        $this->stub(['error' => 'boom'], 500);

        $this->post('Read https://example.org/article');

        $this->waitForEntries(1);
        $this->assertSame(0, $this->cards());
        $this->assertSame('Post', trim($this->page->locator('#feed-post')->innerText()));
    }

    public function testWaitingDisablesPostButtonAndKeepsText(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed();
        $this->stub(delayMs: 1500);

        $this->post('Read https://example.org/article');

        $this->page->waitForFunction('document.getElementById("feed-post").textContent.trim() === ' . json_encode("Posting\u{2026}"));
        $this->assertTrue($this->page->locator('#feed-post')->isDisabled());
        $this->assertSame('Read https://example.org/article', $this->page->inputValue('#feed-text'), 'text kept while waiting');
        $this->assertSame(0, $this->entries());

        $this->waitForEntries(1);
        $this->assertSame('', $this->page->inputValue('#feed-text'));
        $this->assertSame(1, $this->cards());
    }

    public function testPreviewWaitIsAbortedAfterAboutSevenSeconds(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed();
        $this->stub(hang: true);

        $start = microtime(true);
        $this->post('Read https://example.org/article');
        $this->waitForEntries(1);
        $elapsed = microtime(true) - $start;

        $this->assertTrue((bool) $this->page->evaluate('() => window.__previewAborted'), 'the client aborted the request');
        $this->assertGreaterThanOrEqual(6.0, $elapsed, 'the post waited for the preview');
        $this->assertLessThan(10.0, $elapsed, 'the post waited about 7 s at most');
        $this->assertSame(0, $this->cards());
    }

    public function testCardIsHiddenWhileEditingAndBackAfterCancel(): void
    {
        $this->seedFeed([['id' => 'p', 'text' => 'Read https://example.org/a', 'created_at' => '2026-01-01T10:00:00Z',
            'preview' => ['url' => 'https://example.org/a', 'title' => 'Stored', 'description' => '', 'site' => 'example.org']]]);
        $this->openApp();
        $this->openFeed();
        $this->stub();

        $this->startEdit(1);
        $this->assertSame(0, $this->cards(), 'hidden while editing');

        $this->page->click('#feed-list .feed-entry:nth-child(1) .feed-cancel');
        $this->page->waitForSelector('#feed-list .feed-preview');
        $this->assertSame(1, $this->cards());
        $this->assertSame([], $this->calls());
    }

    public function testUpdateWithSameFirstLinkKeepsCardWithoutRequest(): void
    {
        $feed = $this->seedFeed([['id' => 'p', 'text' => 'Read https://example.org/a', 'created_at' => '2026-01-01T10:00:00Z',
            'preview' => ['url' => 'https://example.org/a', 'title' => 'Stored title', 'description' => 'd', 'site' => 'example.org']]]);
        $this->openApp();
        $this->openFeed();
        $this->stub();

        $this->startEdit(1);
        $this->editor()->fill('Changed words, still https://example.org/a');
        $this->page->click('#feed-list .feed-entry:nth-child(1) .feed-update');

        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-edit-text').length === 0");
        $this->assertSame([], $this->calls(), 'same first link: no request');
        $this->assertSame('Stored title', $this->previewTitle());
        $this->saveFeed();
        $this->assertSame('https://example.org/a', $this->storedEntries($feed)[0]['preview']['url']);
        $this->assertSame('Stored title', $this->storedEntries($feed)[0]['preview']['title']);
    }

    public function testUpdateWithUnchangedTextKeepsCardWithoutRequest(): void
    {
        $this->seedFeed([['id' => 'p', 'text' => 'Read https://example.org/a', 'created_at' => '2026-01-01T10:00:00Z',
            'preview' => ['url' => 'https://example.org/a', 'title' => 'Stored', 'description' => '', 'site' => 'example.org']]]);
        $this->openApp();
        $this->openFeed();
        $this->stub();

        $this->startEdit(1);
        $this->editor()->fill('Read https://example.org/a');
        $this->page->click('#feed-list .feed-entry:nth-child(1) .feed-update');

        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-edit-text').length === 0");
        $this->assertSame([], $this->calls());
        $this->assertSame(1, $this->cards());
    }

    public function testUpdateWithNewFirstLinkRequestsAndShowsUpdatingWhileWaiting(): void
    {
        $feed = $this->seedFeed([['id' => 'p', 'text' => 'Old https://example.org/a', 'created_at' => '2026-01-01T10:00:00Z',
            'preview' => ['url' => 'https://example.org/a', 'title' => 'Old title', 'description' => '', 'site' => 'example.org']]]);
        $this->openApp();
        $this->openFeed();
        $this->stub(['title' => 'New title', 'description' => 'd', 'site' => 'example.org'], 200, 1500);

        $this->startEdit(1);
        $this->editor()->fill('New https://example.org/b');
        $this->page->click('#feed-list .feed-entry:nth-child(1) .feed-update');

        $this->page->waitForFunction('document.querySelector("#feed-list .feed-update").textContent.trim() === ' . json_encode("Updating\u{2026}"));
        $this->assertTrue($this->page->locator('#feed-list .feed-update')->isDisabled());

        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-edit-text').length === 0");
        $this->assertSame([['url' => 'https://example.org/b']], $this->calls());
        $this->assertSame('New title', $this->previewTitle());
        $this->saveFeed();
        $this->assertSame('https://example.org/b', $this->storedEntries($feed)[0]['preview']['url']);
        $this->assertSame('New title', $this->storedEntries($feed)[0]['preview']['title']);
    }

    public function testUpdateRemovingTheLinkRemovesCard(): void
    {
        $feed = $this->seedFeed([['id' => 'p', 'text' => 'Read https://example.org/a', 'created_at' => '2026-01-01T10:00:00Z',
            'preview' => ['url' => 'https://example.org/a', 'title' => 'Stored', 'description' => '', 'site' => 'example.org']]]);
        $this->openApp();
        $this->openFeed();
        $this->stub();
        $this->page->waitForSelector('#feed-list .feed-preview');

        $this->startEdit(1);
        $this->editor()->fill('no link any more');
        $this->page->click('#feed-list .feed-entry:nth-child(1) .feed-update');

        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-edit-text').length === 0");
        $this->assertSame([], $this->calls());
        $this->assertSame(0, $this->cards());
        $this->saveFeed();
        $this->assertArrayNotHasKey('preview', $this->storedEntries($feed)[0]);
    }

    public function testPreviewSurvivesSaveAndReload(): void
    {
        $feed = Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed();
        $this->stub();
        $this->post('Read https://example.org/keep');
        $this->page->waitForSelector('#feed-list .feed-preview');
        $this->saveFeed();

        $stored = $this->storedEntries($feed)[0];
        $this->assertSame(['url', 'title', 'description', 'site'], array_keys($stored['preview']));
        $this->assertSame('https://example.org/keep', $stored['preview']['url']);
        $this->assertSame('An article', $stored['preview']['title']);

        $this->reloadApp();
        $this->stub();
        $this->openFeed();
        $this->page->waitForSelector('#feed-list .feed-preview');
        $this->assertSame('An article', $this->previewTitle());
        $this->assertSame([], $this->calls(), 'opening a stored preview makes no request');
    }

    public function testOldEntryWithoutPreviewShowsNoCardAndNoRequest(): void
    {
        $this->seedFeed([['id' => 'o', 'text' => 'Old one https://example.org/a', 'created_at' => '2026-01-01T10:00:00Z']]);
        $this->openApp();
        $this->stub();
        $this->openFeed();

        $this->assertSame(1, $this->entries());
        $this->assertSame(0, $this->cards());
        $this->assertSame([], $this->calls());
    }

    private const IMAGE_ID = '3f2c9a1e-7b4d-4e8a-9c2b-1d5e6f7a8b9c';

    /** The image inside the first card, or null. */
    private function cardImage(): ?array
    {
        return $this->page->evaluate(<<<'JS'
        () => {
          const card = document.querySelector('#feed-list .feed-preview');
          const img = card?.querySelector('img');
          if (!img) return null;
          return {
            first: card.firstElementChild === img,
            className: img.className,
            src: img.getAttribute('src'),
            loading: img.getAttribute('loading'),
            alt: img.getAttribute('alt'),
            next: img.nextElementSibling?.className ?? null,
            count: card.querySelectorAll('img').length,
          };
        }
        JS);
    }

    private function imageCount(): int
    {
        return (int) $this->page->evaluate("() => document.querySelectorAll('#feed-list .feed-preview img').length");
    }

    public function testStoredImageIsTheFirstChildOfTheCard(): void
    {
        $this->seedFeed([['id' => 'p', 'text' => 'Read https://example.org/a', 'created_at' => '2026-01-01T10:00:00Z',
            'preview' => ['url' => 'https://example.org/a', 'title' => 'With image', 'description' => 'd', 'site' => 'example.org', 'image' => self::IMAGE_ID]]]);
        $this->openApp();
        $this->openFeed();
        $this->stub();

        $this->page->waitForSelector('#feed-list .feed-preview');
        $image = $this->cardImage();
        $this->assertNotNull($image, 'the card has an image');
        $this->assertTrue($image['first'], 'the image is the first child of the card');
        $this->assertSame('feed-preview-image', $image['className']);
        $this->assertSame('/api/link-preview/image/' . self::IMAGE_ID . '/', $image['src']);
        $this->assertSame('lazy', $image['loading']);
        $this->assertSame('', $image['alt']);
        $this->assertSame('feed-preview-site', $image['next'], 'site, title and description follow the image');
        $this->assertSame(1, $image['count']);
        $this->assertSame([], $this->calls(), 'a stored preview is not fetched again');
    }

    public function testInvalidStoredImageValuesAreIgnored(): void
    {
        $entry = static fn (string $id, string $image): array => ['id' => $id, 'text' => "Read https://example.org/$id", 'created_at' => '2026-01-01T10:00:00Z',
            'preview' => ['url' => "https://example.org/$id", 'title' => "Title $id", 'description' => '', 'site' => 'example.org', 'image' => $image]];
        $this->seedFeed([
            $entry('a', 'https://evil.example/x.png'),
            $entry('b', 'javascript:alert(1)'),
            $entry('c', '../../etc/passwd'),
            $entry('d', 'not-a-uuid'),
        ]);
        $this->openApp();
        $this->openFeed();
        $this->stub();

        $this->page->waitForSelector('#feed-list .feed-preview');
        $this->assertSame(4, $this->cards(), 'the cards are still shown');
        $this->assertSame(0, $this->imageCount(), 'no image for an invalid value');
        $this->assertSame([], $this->calls());
    }

    public function testPostedPreviewKeepsTheImageIdInTheEntry(): void
    {
        $feed = Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed();
        $this->stub(['title' => 'An article', 'description' => 'Short text', 'site' => 'example.org', 'image' => self::IMAGE_ID]);

        $this->post('Read https://example.org/article');
        $this->page->waitForSelector('#feed-list .feed-preview');
        $this->assertSame('/api/link-preview/image/' . self::IMAGE_ID . '/', $this->cardImage()['src'] ?? null);
        $this->saveFeed();

        $stored = $this->storedEntries($feed)[0]['preview'];
        $this->assertSame(['url', 'title', 'description', 'site', 'image'], array_keys($stored));
        $this->assertSame(self::IMAGE_ID, $stored['image']);
    }

    public function testPostedPreviewDropsAnInvalidImageValue(): void
    {
        $feed = Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed();
        $this->stub(['title' => 'An article', 'description' => '', 'site' => 'example.org', 'image' => 'https://evil.example/x.png']);

        $this->post('Read https://example.org/article');
        $this->page->waitForSelector('#feed-list .feed-preview');
        $this->assertNull($this->cardImage(), 'no image shown');
        $this->saveFeed();

        $this->assertSame(['url', 'title', 'description', 'site'], array_keys($this->storedEntries($feed)[0]['preview']));
    }

    public function testStoredPreviewWithNonHttpUrlIsNotShown(): void
    {
        $this->seedFeed([
            ['id' => 'a', 'text' => 'x', 'created_at' => '2026-01-01T10:00:00Z',
                'preview' => ['url' => 'javascript:alert(1)', 'title' => 'bad', 'description' => '', 'site' => '']],
            ['id' => 'b', 'text' => 'y', 'created_at' => '2026-01-01T09:00:00Z',
                'preview' => ['url' => 'mailto:me@example.org', 'title' => 'bad', 'description' => '', 'site' => '']],
        ]);
        $this->openApp();
        $this->openFeed();

        $this->assertSame(2, $this->entries());
        $this->assertSame(0, $this->cards());
        $this->assertSame([], $this->dialogs);
    }

    public function testBinnedFeedShowsCardReadOnlyWithLinkInNewTab(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', deletedAt: self::T_NEW, type: 'feed', body: $this->feedBody([
            ['id' => 'p', 'text' => 'Read https://example.org/a', 'created_at' => '2026-01-01T10:00:00Z',
                'preview' => ['url' => 'https://example.org/a', 'title' => 'Binned title', 'description' => '', 'site' => 'example.org']],
        ]));
        $this->openApp();

        $this->binRow('Ideas')->locator('.label')->click();
        $this->page->waitForSelector('#feed-list .feed-entry');

        $this->page->waitForSelector('#feed-list .feed-preview');
        $info = $this->previewInfo();
        $this->assertSame('Binned title', $info['title']);
        $this->assertSame('_blank', $info['target']);
        $this->assertSame(0, $this->page->locator('#feed .feed-edit')->count());
    }
}
