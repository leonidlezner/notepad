<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * The copy button on each feed entry: the first button of the footer copies the entry's raw Markdown text to the
 * clipboard, shows "Copied" for a moment, falls back to a temporary textarea and execCommand('copy') when the
 * Clipboard API is missing, and reports "Could not copy" when no way works. Copying never dirties the document.
 */
final class FeedCopyUiTest extends BinUiTestCase
{
    private const RAW = "**bold** line1\n\nline2 https://example.org/a";

    /** Stubs navigator.clipboard.writeText: records the text in window.__copied, resolves. */
    private const STUB_WRITE = <<<'JS'
    () => {
      window.__copied = null;
      Object.defineProperty(navigator, 'clipboard', {
        configurable: true,
        value: { writeText: (text) => { window.__copied = text; return Promise.resolve(); } },
      });
    }
    JS;

    private function seedFeed(): Note
    {
        $body = json_encode(['type' => 'feed', 'version' => 1, 'entries' => [
            ['id' => 'n', 'text' => 'Newest', 'created_at' => '2026-01-02T10:00:00Z'],
            ['id' => 'r', 'text' => self::RAW, 'created_at' => '2026-01-01T10:00:00Z'],
        ]], JSON_THROW_ON_ERROR);
        return Note::create(owner: $this->user, title: 'Ideas', body: $body, type: 'feed');
    }

    private function setupFeed(): Note
    {
        $feed = $this->seedFeed();
        $this->openApp();
        $this->openFeed('Ideas');
        return $feed;
    }

    private function openFeed(string $title): void
    {
        $this->row($title)->click();
        $this->page->waitForFunction('document.getElementById("title").value === ' . json_encode($title));
        $this->page->waitForSelector('#feed-text');
    }

    private function copyButton(int $index = 2): \Playwright\Locator\LocatorInterface
    {
        return $this->page->locator('#feed-list .feed-entry:nth-child(' . $index . ') .feed-copy');
    }

    private function saveEnabled(): bool
    {
        return !$this->page->locator('#btn-save')->isDisabled();
    }

    private function stubWrite(): void
    {
        $this->page->evaluate(self::STUB_WRITE);
    }

    private function copied(): ?string
    {
        return $this->page->evaluate('() => window.__copied');
    }

    private function svgHtml(\Playwright\Locator\LocatorInterface $button): string
    {
        return (string) $button->locator('svg')->evaluate('(el) => el.outerHTML');
    }

    public function testCopyButtonIsFirstFooterButton(): void
    {
        $this->setupFeed();

        $this->assertSame(2, $this->page->locator('#feed-list .feed-entry .feed-copy')->count());
        $order = $this->page->evaluate(<<<'JS'
        () => [...document.querySelectorAll('#feed-list .feed-foot')].map(
          (f) => [...f.querySelectorAll('button')].map((b) => b.className)
        )
        JS);
        $this->assertSame(
            [['feed-copy', 'feed-edit', 'feed-delete'], ['feed-copy', 'feed-edit', 'feed-delete']],
            $order,
            'copy, pencil, delete in that order'
        );
        $button = $this->copyButton(1);
        $this->assertSame('Copy entry', $button->getAttribute('aria-label'));
        $this->assertSame('Copy entry', $button->getAttribute('title'));
        $this->assertSame(1, $button->locator('svg')->count(), 'inline svg icon');
    }

    public function testCopyButtonIsVisibleInCompactLayout(): void
    {
        $this->setupFeed();
        $this->page->page->setViewportSize(390, 800);
        $this->page->reload();
        $this->page->waitForSelector('#feed-list .feed-entry');

        $this->assertTrue($this->visible('#feed-list .feed-entry .feed-copy'), 'no hover needed on a phone');
    }

    public function testCopyWritesRawMarkdownToClipboard(): void
    {
        $this->setupFeed();
        $this->stubWrite();

        $this->copyButton()->click();
        $this->page->waitForFunction('document.getElementById("status").textContent === "Copied"');

        $this->assertSame(self::RAW, $this->copied(), 'raw Markdown exactly as stored, not rendered and not JSON');
        $this->assertSame('Copied', $this->copyButton()->getAttribute('title'));
        $this->assertFalse($this->hasClass($this->page->locator('#status'), 'error'));
    }

    public function testCopiedStateChangesIconAndResetsAfterAShortDelay(): void
    {
        $this->setupFeed();
        $this->stubWrite();
        $before = $this->svgHtml($this->copyButton());

        $this->copyButton()->click();
        $this->page->waitForFunction('document.querySelector("#feed-list .feed-entry:nth-child(2) .feed-copy").title === "Copied"');
        $this->assertNotSame($before, $this->svgHtml($this->copyButton()), 'icon changes while copied');

        $this->page->waitForFunction('document.querySelector("#feed-list .feed-entry:nth-child(2) .feed-copy").title === "Copy entry"', null, 5000);
        $this->assertSame($before, $this->svgHtml($this->copyButton()), 'icon back to the copy icon');
    }

    public function testFailedWriteWithoutFallbackShowsError(): void
    {
        $this->setupFeed();
        $this->page->evaluate(<<<'JS'
        () => {
          Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText: () => Promise.reject(new Error('denied')) },
          });
          document.execCommand = () => false;
        }
        JS);

        $this->copyButton()->click();
        $this->page->waitForFunction('document.getElementById("status").classList.contains("error")');

        $this->assertSame('Could not copy', $this->statusText());
        $this->assertSame('Copy entry', $this->copyButton()->getAttribute('title'), 'no Copied state on failure');
    }

    public function testMissingClipboardFallsBackToTextareaAndExecCommand(): void
    {
        $this->setupFeed();
        $this->page->evaluate(<<<'JS'
        () => {
          Object.defineProperty(navigator, 'clipboard', { configurable: true, value: undefined });
          window.__exec = [];
          document.execCommand = (cmd) => {
            const area = document.activeElement;
            window.__exec.push({
              cmd,
              value: area && area.tagName === 'TEXTAREA' ? area.value : null,
              textareas: [...document.querySelectorAll('textarea')].map((t) => t.value),
            });
            return true;
          };
        }
        JS);

        $this->copyButton()->click();
        $this->page->waitForFunction('document.getElementById("status").textContent === "Copied"');

        $calls = $this->page->evaluate('() => window.__exec');
        $this->assertCount(1, $calls);
        $this->assertSame('copy', $calls[0]['cmd']);
        $this->assertContains(self::RAW, $calls[0]['textareas'], 'the temporary textarea carries the raw text');
        $this->assertSame(0, $this->page->evaluate('(raw) => [...document.querySelectorAll("textarea")].filter((t) => t.value === raw).length', self::RAW), 'temporary textarea removed');
    }

    public function testCopyDoesNotDirtyDocumentOrChangeEntry(): void
    {
        $feed = $this->setupFeed();
        $this->stubWrite();
        $stored = $feed->body;

        $this->copyButton()->click();
        $this->page->waitForFunction('document.getElementById("status").textContent === "Copied"');

        $this->assertFalse($this->saveEnabled(), 'copy does not dirty the document');
        $this->assertSame(0, $this->page->locator('#tree .dot')->count());
        $feed->refreshFromDb();
        $this->assertSame($stored, $feed->body, 'entry unchanged');
        $this->assertSame(0, $this->page->locator('#feed-list .feed-edit-text')->count());
    }

    public function testBinnedFeedHasCopyButWithoutEditAndDelete(): void
    {
        $body = json_encode(['type' => 'feed', 'version' => 1, 'entries' => [
            ['id' => 'r', 'text' => self::RAW, 'created_at' => '2026-01-01T10:00:00Z'],
        ]], JSON_THROW_ON_ERROR);
        Note::create(owner: $this->user, title: 'Ideas', body: $body, type: 'feed', deletedAt: self::T_NEW);
        $this->openApp();
        $this->binRow('Ideas')->locator('.label')->click();
        $this->page->waitForSelector('#feed-list .feed-entry');
        $this->stubWrite();

        $this->assertSame(1, $this->page->locator('#feed .feed-copy')->count());
        $this->assertSame(0, $this->page->locator('#feed .feed-edit')->count());
        $this->assertSame(0, $this->page->locator('#feed .feed-delete')->count());

        $this->page->click('#feed-list .feed-copy');
        $this->page->waitForFunction('document.getElementById("status").textContent === "Copied"');
        $this->assertSame(self::RAW, $this->copied());
    }

    public function testEditingEntryHasNoCopyButtonOtherEntriesKeepTheirs(): void
    {
        $this->setupFeed();

        $this->page->click('#feed-list .feed-entry:nth-child(2) .feed-edit');
        $this->page->waitForSelector('#feed-list .feed-edit-text');

        $card = $this->page->locator('#feed-list .feed-entry')->nth(1);
        $this->assertSame(0, $card->locator('.feed-copy')->count(), 'no copy button while editing');
        $this->assertSame(1, $card->locator('.feed-update')->count());
        $this->assertSame(1, $card->locator('.feed-cancel')->count());
        $this->assertSame(1, $this->page->locator('#feed-list .feed-entry:nth-child(1) .feed-copy')->count(), 'other entry keeps copy');
    }

    public function testCopyButtonNodeIsKeptWhenAnotherEntryChanges(): void
    {
        $this->setupFeed();
        $this->page->evaluate(<<<'JS'
        () => {
          const node = document.querySelector('#feed-list .feed-entry:nth-child(2) .feed-copy');
          node.__marker = 'C';
          window.__keep = { node };
        }
        JS);

        $this->page->fill('#feed-text', 'Fresh thought');
        $this->page->click('#feed-post');
        $this->page->waitForFunction('document.querySelectorAll("#feed-list .feed-entry").length === 3');

        $kept = $this->page->evaluate(
            '() => window.__keep.node.isConnected && window.__keep.node.__marker === "C"'
        );
        $this->assertTrue((bool) $kept, 'same copy button node after another entry was posted');
    }
}
