<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * Syntax highlighting of fenced code in the Markdown preview (Lezer grammars, token spans with
 * "tok-" classes, One Dark colours). Contract: docs/issues/preview-code-syntax-highlighting.md.
 *
 * The highlight check is class-agnostic: every token span must carry a class starting with "tok-".
 */
final class PreviewHighlightingUiTest extends UiTestCase
{
    private const CODE = '#preview pre > code';

    /** Per <pre> in the preview: [textContent of its code without marked's one trailing newline, number of token spans inside it]. */
    private const BLOCKS_JS = <<<'JS'
    () => [...document.querySelectorAll('#preview pre')].map(pre => {
      const code = pre.querySelector(':scope > code');
      return [code ? code.textContent.replace(/\n$/, '') : null, pre.querySelectorAll('code span').length];
    })
    JS;

    /** Spans inside the preview whose class list has no class starting with "tok-". */
    private const UNTAGGED_SPANS_JS = <<<'JS'
    () => [...document.querySelectorAll('#preview pre > code span')]
      .filter(s => ![...s.classList].some(c => c.startsWith('tok-')))
      .map(s => s.outerHTML)
    JS;

    private function openNote(string $body): void
    {
        Note::create(owner: $this->user, title: 'N', body: $body);
        $this->openApp();
        $this->row('N')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->waitForSelector('#preview > *');
    }

    /** Computed colour of the first token span in the preview whose text equals $text. */
    private function colorOf(string $text): ?string
    {
        return $this->page->evaluate(
            '(t) => {
              const s = [...document.querySelectorAll("#preview pre > code span")].find(e => e.textContent === t);
              return s ? getComputedStyle(s).color : null;
            }',
            $text,
        );
    }

    private function codeTexts(): array
    {
        return $this->page->evaluate(self::BLOCKS_JS);
    }

    private function consoleCspErrors(): array
    {
        return array_values(array_map(
            static fn ($m) => $m->text(),
            array_filter(
                $this->page->page->consoleMessages(['filter' => 'all']),
                static fn ($m) => $m->type() === 'error' && str_contains($m->text(), 'Content Security Policy'),
            ),
        ));
    }

    public function testJavaScriptFenceGetsTokenSpansAndKeepsText(): void
    {
        $source = "const x = 1; // c";
        $this->openNote("```js\n{$source}\n```");

        $this->page->waitForSelector('#preview pre > code span');
        $this->assertGreaterThanOrEqual(3, $this->page->locator(self::CODE . ' span')->count());
        $this->assertSame([], $this->page->evaluate(self::UNTAGGED_SPANS_JS), 'span without a tok- class');
        $this->assertSame($source, $this->codeTexts()[0][0], 'text content must equal the source');
        $this->assertSame(1, $this->page->evaluate(
            '() => [...document.querySelectorAll("#preview pre > code span")].filter(s => s.textContent === "1").length'
        ));
        $this->assertSame(1, $this->page->evaluate(
            '() => [...document.querySelectorAll("#preview pre > code span")].filter(s => s.textContent === "// c").length'
        ));
    }

    public function testEveryEditorLanguageAndAliasGetsTokenSpans(): void
    {
        $fences = [
            ['javascript', 'const x = 1;'],
            ['js', 'const y = 2;'],
            ['jsx', 'const el = 1;'],
            ['typescript', 'const n: number = 1;'],
            ['ts', 'const m: number = 2;'],
            ['tsx', 'const p: number = 3;'],
            ['python', 'def f(x):\n    return 1'],
            ['py', 'def g(x):\n    return 2'],
            ['json', '{"a": 1}'],
            ['css', 'a { color: red; }'],
            ['html', '<div class="a">x</div>'],
            ['sql', 'SELECT id FROM notes;'],
            ['yaml', 'key: 1'],
            ['yml', 'other: 2'],
            ['rust', 'fn main() { let x = 1; }'],
            ['rs', 'fn g() { let y = 2; }'],
            ['go', 'func main() { x := 1 }'],
            ['java', 'class A { int x = 1; }'],
            ['c++', 'int main() { return 0; }'],
            ['cpp', 'int k = 3;'],
            ['c', 'int x = 1;'],
            ['h', 'int z = 4;'],
        ];
        $body = implode("\n\n", array_map(
            static fn (array $f) => "```{$f[0]}\n{$f[1]}\n```",
            $fences,
        ));
        $this->openNote($body);
        $this->page->waitForSelector('#preview pre > code span');

        $blocks = $this->codeTexts();
        $this->assertCount(count($fences), $blocks, 'one pre per fence');
        foreach ($fences as $i => [$lang, $source]) {
            $this->assertSame($source, $blocks[$i][0], "$lang: text content must equal the source");
            $this->assertGreaterThanOrEqual(1, $blocks[$i][1], "$lang: no token span");
        }
        $this->assertSame([], $this->page->evaluate(self::UNTAGGED_SPANS_JS), 'span without a tok- class');
    }

    public function testFenceWithoutLanguageUnknownLanguageIndentedAndUnclosedStayPlain(): void
    {
        $body = implode("\n\n", [
            "```\nconst x = 1;\n```",
            "```foo\nconst x = 1;\n```",
            "    const x = 1;",
            "```\nconst x = 1;",
        ]);
        $this->openNote($body);
        $this->page->waitForSelector('#preview pre > code');

        $blocks = $this->codeTexts();
        $this->assertCount(4, $blocks);
        foreach ($blocks as $i => [$text, $spans]) {
            $this->assertSame(0, $spans, "block $i must have no token spans");
            $this->assertStringContainsString('const x = 1;', (string) $text, "block $i text");
        }
    }

    public function testHtmlFenceShowsScriptAsTextAndDoesNotRunIt(): void
    {
        $payload = '<script>window.__xss=1;alert(1)</script>';
        $this->openNote("```html\n{$payload}\n```");
        $this->page->waitForSelector('#preview pre > code');

        $this->assertSame(0, (int) $this->page->evaluate('() => document.querySelectorAll("#preview script").length'));
        $this->assertSame(0, (int) $this->page->evaluate('() => document.querySelectorAll("#preview style").length'));
        $this->assertSame($payload, $this->codeTexts()[0][0]);
        $this->assertNull($this->page->evaluate('() => window.__xss ?? null'), 'payload executed');
        $this->assertSame([], $this->dialogs, 'a dialog was raised');
    }

    public function testNoElementInPreviewHasStyleAttribute(): void
    {
        $this->openNote("```js\nconst x = 1; // c\n```\n\n```html\n<b style=\"color:red\">x</b>\n```");
        $this->page->waitForSelector('#preview pre > code span');

        $this->assertSame(0, (int) $this->page->evaluate(
            '() => document.querySelectorAll("#preview [style]").length'
        ));
    }

    public function testKeywordCommentNumberAndStringUseOneDarkColours(): void
    {
        $this->openNote("```js\nconst s = \"hi\"; // c\nlet n = 1;\n```");
        $this->page->waitForSelector('#preview pre > code span');

        $this->assertSame('rgb(198, 120, 221)', $this->colorOf('const'), 'keyword');
        $this->assertSame('rgb(92, 99, 112)', $this->colorOf('// c'), 'comment');
        $this->assertSame('rgb(152, 195, 121)', $this->colorOf('"hi"'), 'string');
        $this->assertSame('rgb(209, 154, 102)', $this->colorOf('1'), 'number');
        $this->assertSame(
            'rgb(43, 43, 43)',
            $this->page->evaluate('() => getComputedStyle(document.querySelector("#preview pre")).backgroundColor'),
            'code block background must stay #2b2b2b',
        );
    }

    public function testBlockWithNSourceLinesRendersNLinesAndKeepsLineAttributes(): void
    {
        $lines = ['const a = 1;', 'const b = 2;', 'const c = 3;', 'const d = 4;', 'const e = 5;'];
        $this->openNote("# H\n\n```js\n" . implode("\n", $lines) . "\n```");
        $this->page->waitForSelector('#preview pre > code span');

        $text = $this->codeTexts()[0][0];
        $this->assertSame(implode("\n", $lines), $text);
        $this->assertCount(5, explode("\n", (string) $text));
        $this->assertSame(
            ['3', '10'],
            $this->page->evaluate('() => { const p = document.querySelector("#preview pre"); return [p.dataset.lineStart, p.dataset.lineEnd]; }'),
        );
    }

    public function testHugeBlockRendersAsPlainTextQuickly(): void
    {
        $lines = [];
        for ($n = 1; $n <= 2500; $n++) {
            $lines[] = "const v$n = $n;";
        }
        $source = implode("\n", $lines);
        Note::create(owner: $this->user, title: 'N', body: "```js\n{$source}\n```");
        $this->openApp();

        $start = microtime(true);
        $this->row('N')->click();
        $this->page->waitForSelector('#preview pre > code');
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(5.0, $elapsed, 'huge block took too long to render');
        $blocks = $this->codeTexts();
        $this->assertSame($source, $blocks[0][0]);
        $this->assertSame(0, $blocks[0][1], 'huge block must render as plain text');
        $this->assertSame(2500, count(explode("\n", (string) $blocks[0][0])));

        $before = $this->page->evaluate('() => document.getElementById("btn-scroll-sync").getAttribute("aria-pressed")');
        $this->page->click('#btn-scroll-sync');
        $this->assertNotSame($before, $this->page->evaluate('() => document.getElementById("btn-scroll-sync").getAttribute("aria-pressed")'));
        $this->assertSame([], $this->page->pageErrors());
    }

    public function testTypingKeepsHighlightingAndRaisesNoErrors(): void
    {
        $this->openNote("```js\nconst a = 1;\n```");
        $this->page->waitForSelector('#preview pre > code span');
        $this->page->click('#body');
        $this->page->keyboard()->press(self::mod() . '+Home');
        $this->page->keyboard()->press('ArrowDown');
        $this->page->keyboard()->press('End');
        $this->page->keyboard()->type(' // typed');
        $this->page->waitForFunction(
            "[...document.querySelectorAll('#preview pre > code')].some(c => c.textContent.includes('typed'))"
        );

        $this->assertGreaterThanOrEqual(1, $this->page->locator(self::CODE . ' span')->count());
        $this->assertSame([], $this->page->evaluate(self::UNTAGGED_SPANS_JS), 'span without a tok- class');
        $this->assertSame([], $this->page->pageErrors());
        $this->assertSame([], $this->consoleCspErrors());
    }

    public function testNoCspViolationsWhenHighlighting(): void
    {
        $this->openNote("```js\nconst x = 1;\n```\n\n```python\ndef f(): return 1\n```");
        $this->page->waitForSelector('#preview pre > code span');
        $this->assertSame([], $this->consoleCspErrors());
    }
}
