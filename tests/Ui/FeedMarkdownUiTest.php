<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Feed entries are Markdown (docs/issues/feed-document.md "Markdown entries", ADR 0014): the text is rendered with
 * the same pipeline as the Markdown preview (renderMarkdown + DOMPurify, code highlighting as in ADR 0011), links open in
 * a new tab, images are not loaded. The stored text and the edit textarea keep the raw Markdown.
 */
final class FeedMarkdownUiTest extends BinUiTestCase
{
    private function seedFeed(string $text): Note
    {
        $body = json_encode(['type' => 'feed', 'version' => 1, 'entries' => [
            ['id' => 'm1', 'text' => $text, 'created_at' => '2026-01-01T10:00:00Z'],
        ]], JSON_THROW_ON_ERROR);
        return Note::create(owner: $this->user, title: 'Ideas', body: $body, type: 'feed');
    }

    private function openFeed(): void
    {
        $this->row('Ideas')->click();
        $this->page->waitForFunction('document.getElementById("title").value === "Ideas"');
        $this->page->waitForSelector('#feed-text');
    }

    private function matching(string $selector): int
    {
        return (int) $this->page->evaluate(
            '(sel) => document.querySelectorAll("#feed-list " + sel).length',
            $selector,
        );
    }

    private function entryText(string $selector): string
    {
        return (string) $this->page->evaluate(
            '(sel) => document.querySelector("#feed-list .feed-text " + sel)?.textContent ?? null',
            $selector,
        );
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

    private function startEdit(): void
    {
        $this->page->click('#feed-list .feed-entry:nth-child(1) .feed-edit');
        $this->page->waitForSelector('#feed-list .feed-edit-text');
    }

    public function testBoldAndInlineCodeRender(): void
    {
        $this->seedFeed('Some **bold** and `code` here');
        $this->openApp();
        $this->openFeed();

        $this->assertSame('bold', $this->entryText('strong'));
        $this->assertSame('code', $this->entryText('code'));
        $this->assertStringNotContainsString('**', (string) $this->page->evaluate("() => document.querySelector('#feed-list .feed-text').textContent"));
    }

    public function testListsRender(): void
    {
        $this->seedFeed("- one\n- two\n\n1. first\n2. second");
        $this->openApp();
        $this->openFeed();

        $this->assertSame(2, $this->page->evaluate("() => document.querySelectorAll('#feed-list .feed-text ul > li').length"));
        $this->assertSame(2, $this->page->evaluate("() => document.querySelectorAll('#feed-list .feed-text ol > li').length"));
    }

    public function testFencedCodeIsHighlightedLikeThePreview(): void
    {
        $this->seedFeed("```js\nconst x = 1;\n```");
        $this->openApp();
        $this->openFeed();

        $this->assertSame(1, $this->page->evaluate("() => document.querySelectorAll('#feed-list .feed-text pre > code').length"));
        $this->assertGreaterThan(0, $this->page->evaluate("() => document.querySelectorAll('#feed-list .feed-text pre code span').length"), 'token spans');
        $plain = $this->page->evaluate(
            "() => [...document.querySelectorAll('#feed-list .feed-text pre code span')].filter(s => ![...s.classList].some(c => c.startsWith('tok-'))).length"
        );
        $this->assertSame(0, $plain, 'every token span has a tok- class');
    }

    public function testLinksOpenInANewTabWithNoopenerNoreferrer(): void
    {
        $this->seedFeed('See [site](https://example.org/a) and https://example.com/b');
        $this->openApp();
        $this->openFeed();

        $links = $this->page->evaluate(
            "() => [...document.querySelectorAll('#feed-list .feed-text a')].map(a => [a.getAttribute('href'), a.getAttribute('target'), a.getAttribute('rel') || ''])"
        );
        $this->assertSame(['https://example.org/a', 'https://example.com/b'], array_column($links, 0));
        foreach ($links as [$href, $target, $rel]) {
            $this->assertSame('_blank', $target, $href);
            $this->assertStringContainsString('noopener', $rel, $href);
            $this->assertStringContainsString('noreferrer', $rel, $href);
        }
    }

    public function testImagesAreNotLoaded(): void
    {
        // Port 9 on localhost is never served: if the CSP let the image through it would fail, not load.
        $this->seedFeed('**shown** ![pic](http://127.0.0.1:9/pixel.png)');
        $this->openApp();
        $this->openFeed();
        $this->page->evaluate('() => new Promise(r => setTimeout(r, 500))');
        $this->assertSame(1, $this->matching('.feed-text strong'), 'Markdown is rendered, so the image is an image');

        $loaded = $this->page->evaluate(
            "() => [...document.querySelectorAll('#feed-list .feed-text img')].filter(i => i.naturalWidth > 0).length"
        );
        $this->assertSame(0, $loaded);
    }

    /** @return iterable<string, array{0: string}> */
    public static function unsafePayloads(): iterable
    {
        yield 'script tag' => ['<script>window.__xss=1</script>'];
        yield 'img onerror' => ['<img src=x onerror="window.__xss=1">'];
        yield 'markdown javascript link' => ['[x](javascript:window.__xss=1)'];
        yield 'anchor javascript href' => ['<a href="javascript:window.__xss=1">x</a>'];
        yield 'iframe' => ['<iframe src="javascript:window.__xss=1"></iframe>'];
        yield 'svg onload' => ['<svg onload="window.__xss=1"></svg>'];
        yield 'div onclick' => ['<div onclick="window.__xss=1">click</div>'];
        yield 'style' => ['<style>body{display:none}</style>'];
    }

    #[DataProvider('unsafePayloads')]
    public function testUnsafeMarkupIsSanitized(string $payload): void
    {
        $this->seedFeed("before **strong** $payload after");
        $this->openApp();
        $this->openFeed();
        $this->page->evaluate('() => new Promise(r => setTimeout(r, 300))');
        $this->assertSame(1, $this->matching('.feed-text strong'), 'Markdown is rendered around the payload');

        $this->assertSame(0, $this->matching('.feed-text script'), 'script element');
        $this->assertSame(0, $this->matching('.feed-text iframe'), 'iframe element');
        $this->assertSame(0, $this->matching('.feed-text style'), 'style element');
        $this->assertSame(
            0,
            (int) $this->page->evaluate(
                "() => [...document.querySelectorAll('#feed-list .feed-text *')]"
                . ".filter(el => [...el.attributes].some(a => a.name.toLowerCase().startsWith('on'))).length",
            ),
            'on* attribute',
        );
        $this->assertSame(
            0,
            (int) $this->page->evaluate(
                "() => [...document.querySelectorAll('#feed-list .feed-text [href], #feed-list .feed-text [src]')]"
                . ".filter(el => /^\\s*javascript:/i.test(el.getAttribute('href') || el.getAttribute('src') || '')).length",
            ),
            'javascript: URL',
        );
        $this->assertSame([], $this->dialogs, 'a dialog was raised');
        $this->assertNull($this->page->evaluate('() => window.__xss ?? null'), 'payload executed');
    }

    public function testPostedMarkdownIsStoredRaw(): void
    {
        $feed = Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed();

        $this->page->fill('#feed-text', '**Hi** `x`');
        $this->page->click('#feed-post');
        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-entry').length === 1");
        $this->assertSame('Hi', trim($this->page->locator('#feed-list .feed-text strong')->innerText()));
        $this->saveFeed();

        $this->assertSame('**Hi** `x`', $this->storedEntries($feed)[0]['text']);
    }

    public function testEditorShowsRawMarkdownNotRenderedHtml(): void
    {
        $this->seedFeed('**bold** `x`');
        $this->openApp();
        $this->openFeed();

        $this->startEdit();

        $this->assertSame('**bold** `x`', $this->page->locator('#feed-list .feed-edit-text')->inputValue());
        $this->assertSame(0, $this->matching('.feed-text'), 'the entry being edited shows no rendered text');
    }

    public function testUpdateStoresTrimmedRawMarkdown(): void
    {
        $feed = $this->seedFeed('old');
        $this->openApp();
        $this->openFeed();
        $this->startEdit();

        $this->page->locator('#feed-list .feed-edit-text')->fill("  **new** `code`  ");
        $this->page->click('#feed-list .feed-entry:nth-child(1) .feed-update');
        $this->page->waitForSelector('#feed-list .feed-entry:nth-child(1) .feed-text');
        $this->assertSame('new', trim($this->page->locator('#feed-list .feed-text strong')->innerText()));
        $this->saveFeed();

        $this->assertSame('**new** `code`', $this->storedEntries($feed)[0]['text']);
    }

    public function testUpdateKeepsTwoThousandCharacterLimit(): void
    {
        $feed = $this->seedFeed('old');
        $this->openApp();
        $this->openFeed();
        $this->startEdit();

        $this->page->locator('#feed-list .feed-edit-text')->fill('**' . str_repeat('a', 2100));
        $this->page->click('#feed-list .feed-entry:nth-child(1) .feed-update');
        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-edit-text').length === 0");
        $this->saveFeed();

        $text = $this->storedEntries($feed)[0]['text'];
        $this->assertSame(2000, mb_strlen($text));
        $this->assertStringStartsWith('**', $text);
    }
}
