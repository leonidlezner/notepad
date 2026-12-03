<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

final class CodeMirrorEditorUiTest extends UiTestCase
{
    private const LINE_COLOR_JS = <<<'JS'
    (text) => {
        const line = [...document.querySelectorAll('#body .cm-line')]
            .find(l => l.innerText.includes(text));
        if (!line) return null;
        const span = line.querySelector('span');
        return getComputedStyle(span || line).color;
    }
    JS;

    private function openNote(string $body): void
    {
        Note::create(owner: $this->user, title: 'N', body: $body);
        $this->openApp();
        $this->row('N')->click();
        $this->page->waitForSelector('#editor-host .cm-editor');
        $this->page->waitForSelector('#body .cm-line');
    }

    private function line(string $text): \Playwright\Locator\LocatorInterface
    {
        return $this->page->locator('#body .cm-line')->filter(['hasText' => $text]);
    }

    public function testEditorIsCodemirrorNotTextarea(): void
    {
        $this->openNote('text');
        $this->assertSame(0, $this->page->locator('textarea#body')->count());
        $this->assertSame(1, $this->page->locator('#editor-host .cm-editor')->count());
        $this->assertSame('true', $this->page->locator('#body')->getAttribute('contenteditable'));
    }

    public function testMarkdownHeadingAndPythonFenceAreHighlighted(): void
    {
        $this->openNote("# Title\n\nplain text\n\n```python\ndef greet(): return 1\n```");
        $plain = $this->page->evaluate(self::LINE_COLOR_JS, 'plain text');
        $heading = $this->page->evaluate(self::LINE_COLOR_JS, 'Title');
        $this->assertGreaterThanOrEqual(1, $this->page->locator('#body .cm-line span')->count());
        $this->assertNotSame($heading, $plain);
        $pythonJs = <<<'JS'
        () => [...document.querySelectorAll('#body .cm-line')]
            .filter(l => l.innerText.includes('def greet'))
            .flatMap(l => [...l.querySelectorAll('span')])
            .map(s => getComputedStyle(s).color)
        JS;
        $this->page->waitForFunction('(' . $pythonJs . ')().length > 0');
        $pythonColors = $this->page->evaluate($pythonJs);
        $this->assertNotEmpty($pythonColors, 'python line has no highlighted span');
        $this->assertTrue(
            count(array_filter($pythonColors, static fn ($c) => $c !== $plain)) > 0,
            json_encode($pythonColors),
        );
    }

    public function testAltArrowUpMovesLineUp(): void
    {
        $this->openNote("one\ntwo\nthree");
        $this->line('two')->click();
        $this->page->keyboard()->press('Alt+ArrowUp');
        $this->assertSame("two\none\nthree", $this->bodyText());
        $this->page->waitForSelector('#tree .dot');
        $this->assertTrue($this->page->locator('#btn-save')->isEnabled());
    }

    public function testAltArrowDownMovesLineDown(): void
    {
        $this->openNote("one\ntwo\nthree");
        $this->line('one')->click();
        $this->page->keyboard()->press('Alt+ArrowDown');
        $this->assertSame("two\none\nthree", $this->bodyText());
        $this->page->waitForSelector('#tree .dot');
        $this->assertTrue($this->page->locator('#btn-save')->isEnabled());
    }

    public function testShiftAltArrowDownCopiesLineDown(): void
    {
        $this->openNote("one\ntwo\nthree");
        $this->line('two')->click();
        $this->page->keyboard()->press('Shift+Alt+ArrowDown');
        $this->assertSame("one\ntwo\ntwo\nthree", $this->bodyText());
        $this->page->waitForSelector('#tree .dot');
    }

    public function testShiftAltArrowUpCopiesLineUp(): void
    {
        $this->openNote("one\ntwo\nthree");
        $this->line('three')->click();
        $this->page->keyboard()->press('Shift+Alt+ArrowUp');
        $this->assertSame("one\ntwo\nthree\nthree", $this->bodyText());
        $this->page->waitForSelector('#tree .dot');
    }

    public function testTypingInEditorUpdatesPreview(): void
    {
        $this->openNote('');
        $this->page->click('#body');
        $this->page->keyboard()->type('## Live');
        $this->page->waitForFunction(
            "[...document.querySelectorAll('#preview h2')].some(h => h.innerText === 'Live')"
        );
        $this->assertSame('Live', $this->page->locator('#preview h2')->innerText());
    }

    public function testCtrlSSavesTypedEditorContent(): void
    {
        $note = Note::create(owner: $this->user, title: 'N', body: '');
        $this->openApp();
        $this->row('N')->click();
        $this->page->waitForSelector('#body .cm-line');
        $this->page->click('#body');
        $this->page->keyboard()->type('saved from editor');
        $this->page->keyboard()->press('Control+s');
        $this->page->waitForFunction("document.getElementById('btn-save').disabled");
        $note->refreshFromDb();
        $this->assertSame('saved from editor', $note->body);
    }
}
