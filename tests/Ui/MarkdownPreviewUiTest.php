<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Markdown preview (marked + DOMPurify) rendering and sanitization, checked in the browser.
 * The note body is seeded in the database and the preview is read after the note is opened,
 * which goes through the same renderPreview() path as typing.
 */
final class MarkdownPreviewUiTest extends UiTestCase
{
    private function openNote(string $body): void
    {
        Note::create(owner: $this->user, title: 'N', body: $body);
        $this->openApp();
        $this->row('N')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->waitForSelector('#preview > *');
    }

    private function previewHtml(): string
    {
        return (string) $this->page->evaluate("() => document.querySelector('#preview').innerHTML");
    }

    private function previewCount(string $selector): int
    {
        return (int) $this->page->evaluate(
            '(sel) => document.querySelectorAll("#preview " + sel).length',
            $selector,
        );
    }

    private function previewText(string $selector): string
    {
        return (string) $this->page->evaluate(
            '(sel) => document.querySelector("#preview " + sel)?.textContent ?? null',
            $selector,
        );
    }

    public function testHeadingsAreRendered(): void
    {
        $this->openNote("# Title\n\n## Sub");
        $this->assertSame('Title', $this->previewText('h1'));
        $this->assertSame('Sub', $this->previewText('h2'));
    }

    public function testEmphasisStrongAndInlineCode(): void
    {
        $this->openNote('*em* and **strong** and `code`');
        $this->assertSame('em', $this->previewText('em'));
        $this->assertSame('strong', $this->previewText('strong'));
        $this->assertSame('code', $this->previewText('code'));
    }

    public function testFencedCodeBlock(): void
    {
        $this->openNote("```php\necho 1;\n```");
        $this->assertSame(1, $this->previewCount('pre > code'));
        $this->assertStringContainsString('echo 1;', $this->previewText('pre > code'));
    }

    public function testBlockquote(): void
    {
        $this->openNote('> quoted text');
        $this->assertSame('quoted text', trim((string) $this->previewText('blockquote p')));
    }

    public function testNestedOrderedAndUnorderedLists(): void
    {
        $this->openNote("1. first\n   - child a\n   - child b\n2. second");
        $this->assertSame(2, $this->previewCount('ol > li'));
        $this->assertSame(2, $this->previewCount('ol ul > li'));
    }

    public function testTaskListRendersAsListItemsWithoutCrash(): void
    {
        $this->openNote("- [ ] open task\n- [x] done task");
        $this->assertSame(2, $this->previewCount('li'));
        $this->assertStringContainsString('open task', $this->previewHtml());
        $this->assertStringContainsString('done task', $this->previewHtml());
    }

    public function testGfmTable(): void
    {
        $this->openNote("| Name | Qty |\n| --- | --- |\n| apple | 2 |");
        $this->assertSame(1, $this->previewCount('table'));
        $this->assertSame(2, $this->previewCount('th'));
        $this->assertSame('apple', trim((string) $this->previewText('td')));
    }

    public function testLinkRendersWithHref(): void
    {
        $this->openNote('[x](https://example.com)');
        $this->assertSame(
            'https://example.com',
            $this->page->locator('#preview a[href="https://example.com"]')->getAttribute('href'),
        );
        $this->assertSame('x', $this->previewText('a'));
    }

    public function testAutolinkRendersAsAnchor(): void
    {
        $this->openNote('see https://example.org today');
        $this->assertSame(1, $this->previewCount('a[href="https://example.org"]'));
    }

    public function testStrikethroughRendersAsDel(): void
    {
        $this->openNote('~~x~~');
        $this->assertSame('x', $this->previewText('del'));
    }

    public function testHardLineBreak(): void
    {
        $this->openNote("line one  \nline two");
        $this->assertSame(1, $this->previewCount('br'));
    }

    public function testHorizontalRule(): void
    {
        $this->openNote("above\n\n---\n\nbelow");
        $this->assertSame(1, $this->previewCount('hr'));
    }

    /**
     * Each payload must leave no script/iframe/style elements, no on* attributes and no javascript:
     * URLs in the preview, must not raise a dialog and must not run (window.__xss stays unset).
     *
     * @return iterable<string, array{0: string}>
     */
    public static function unsafePayloads(): iterable
    {
        yield 'script tag' => ['<script>window.__xss=1;alert(1)</script>'];
        yield 'img onerror' => ['<img src=x onerror="window.__xss=1;alert(1)">'];
        yield 'markdown javascript link' => ['[x](javascript:window.__xss=1;alert(1))'];
        yield 'anchor javascript href' => ['<a href="javascript:window.__xss=1;alert(1)">x</a>'];
        yield 'iframe' => ['<iframe src="javascript:alert(1)"></iframe>'];
        yield 'svg onload' => ['<svg onload="window.__xss=1;alert(1)"></svg>'];
        yield 'style import' => ['<style>@import url(x)</style>'];
        yield 'div onclick' => ['<div onclick="window.__xss=1;alert(1)">click</div>'];
    }

    #[DataProvider('unsafePayloads')]
    public function testUnsafeHtmlIsSanitized(string $payload): void
    {
        $this->openNote("before\n\n" . $payload . "\n\nafter");
        $this->page->waitForTimeout(200);
        $this->assertSame(0, $this->previewCount('script'), 'script element in preview');
        $this->assertSame(0, $this->previewCount('iframe'), 'iframe element in preview');
        $this->assertSame(0, $this->previewCount('style'), 'style element in preview');
        $this->assertSame(
            0,
            (int) $this->page->evaluate(
                "() => [...document.querySelectorAll('#preview *')]"
                . ".filter(el => [...el.attributes].some(a => a.name.toLowerCase().startsWith('on'))).length",
            ),
            'on* attribute in preview',
        );
        $this->assertSame(
            0,
            (int) $this->page->evaluate(
                "() => [...document.querySelectorAll('#preview [href], #preview [src]')]"
                . ".filter(el => /^\\s*javascript:/i.test(el.getAttribute('href') || el.getAttribute('src') || '')).length",
            ),
            'javascript: URL in preview',
        );
        $this->assertSame([], $this->dialogs, 'a dialog was raised');
        $this->assertNull($this->page->evaluate('() => window.__xss ?? null'), 'payload executed');
    }

    public function testPreviewStillRendersMarkdownAroundSanitizedHtml(): void
    {
        $this->openNote("# Keep\n\n<script>alert(1)</script>\n\n**bold**");
        $this->assertSame('Keep', $this->previewText('h1'));
        $this->assertSame('bold', $this->previewText('strong'));
        $this->assertSame([], $this->dialogs);
    }
}
