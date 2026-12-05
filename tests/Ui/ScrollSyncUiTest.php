<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * Scroll sync between the editor (.cm-scroller in #editor-host) and the preview (#preview), plus the
 * toolbar toggle #btn-scroll-sync (stored per user in localStorage "notebook:<userId>:scroll-sync").
 *
 * Scroll positions are set programmatically through evaluate(); the scroll events drive the sync.
 * settle() waits until neither pane has moved for 300 ms.
 */
final class ScrollSyncUiTest extends UiTestCase
{
    private const EDITOR = '#editor-host .cm-scroller';
    private const PREVIEW = '#preview';

    /** Top visible editor line, mapped to the last "Paragraph N" line at or above it. */
    private const EDITOR_TOP_PARAGRAPH_JS = <<<'JS'
    () => {
      const top = document.querySelector('#editor-host .cm-scroller').getBoundingClientRect().top;
      const lines = [...document.querySelectorAll('#editor-host .cm-line')];
      for (let i = lines.findIndex(l => l.getBoundingClientRect().bottom > top + 1); i >= 0; i--) {
        const m = /^Paragraph (\d+)/.exec(lines[i].textContent);
        if (m) return Number(m[1]);
      }
      return null;
    }
    JS;

    /** Top visible preview block, if it is a "Paragraph N" block. */
    private const PREVIEW_TOP_PARAGRAPH_JS = <<<'JS'
    () => {
      const pane = document.querySelector('#preview');
      const top = pane.getBoundingClientRect().top;
      const block = [...pane.children].find(e => e.getBoundingClientRect().bottom > top + 1);
      const m = block && /^Paragraph (\d+)/.exec(block.textContent);
      return m ? Number(m[1]) : null;
    }
    JS;

    /** Scrolls the editor until its top visible line is a code line; returns the fraction or null. */
    private const FIND_EDITOR_CODE_JS = <<<'JS'
    async () => {
      const scroller = document.querySelector('#editor-host .cm-scroller');
      const max = scroller.scrollHeight - scroller.clientHeight;
      for (let i = 0; i <= 100; i++) {
        scroller.scrollTop = (i / 100) * max;
        await new Promise(r => setTimeout(r, 40));
        const top = scroller.getBoundingClientRect().top;
        const line = [...document.querySelectorAll('#editor-host .cm-line')]
          .find(l => l.getBoundingClientRect().bottom > top + 1);
        if (line && /^code \d+$/.test(line.textContent)) return i / 100;
      }
      return null;
    }
    JS;

    /** Test mark for a visible paragraph line that the click targets. */
    private const MARK_PARAGRAPH_JS = <<<'JS'
    () => {
      const top = document.querySelector('#editor-host .cm-scroller').getBoundingClientRect().top;
      const line = [...document.querySelectorAll('#editor-host .cm-line')]
        .find(l => /^Paragraph \d+$/.test(l.textContent) && l.getBoundingClientRect().top > top + 2);
      if (!line) return false;
      line.setAttribute('data-test-target', '1');
      return true;
    }
    JS;

    private function longBody(): string
    {
        $lines = ['# Long note'];
        for ($n = 1; $n <= 120; $n++) {
            if ($n === 40) {
                $lines[] = '## Middle';
                $lines[] = '';
            }
            if ($n === 80) {
                $lines[] = '## Later';
                $lines[] = '';
            }
            $lines[] = "Paragraph $n";
            $lines[] = '';
            if ($n === 20) {
                $lines[] = '| Col A | Col B |';
                $lines[] = '| --- | --- |';
                for ($r = 1; $r <= 23; $r++) {
                    $lines[] = "| r$r | v$r |";
                }
                $lines[] = '';
            }
            if ($n === 60) {
                $lines[] = '```text';
                for ($k = 1; $k <= 40; $k++) {
                    $lines[] = "code $k";
                }
                $lines[] = '```';
                $lines[] = '';
            }
        }
        return implode("\n", $lines);
    }

    private function openNotes(string ...$titles): void
    {
        foreach ($titles as $title) {
            $body = $title === 'Short' ? "Short\n\nNote" : $this->longBody();
            Note::create(owner: $this->user, title: $title, body: $body);
        }
        $this->openApp();
    }

    private function openNote(string $title): void
    {
        $this->row($title)->click();
        $this->page->waitForFunction('document.getElementById("title").value === ' . json_encode($title));
        $this->page->waitForSelector('#editor:not([hidden]) #editor-host .cm-line');
        $this->page->waitForSelector('#preview > *');
        $this->settle();
    }

    private const STORAGE_KEY_JS = 'notebook:%d:scroll-sync';

    private function storageKey(): string
    {
        return sprintf(self::STORAGE_KEY_JS, $this->user->id);
    }

    private function syncButton(): \Playwright\Locator\LocatorInterface
    {
        return $this->page->locator('#btn-scroll-sync');
    }

    private function pressed(): string
    {
        return (string) $this->syncButton()->getAttribute('aria-pressed');
    }

    private function scrollPositions(): array
    {
        return $this->page->evaluate(
            '() => [document.querySelector("#editor-host .cm-scroller").scrollTop, document.querySelector("#preview").scrollTop]'
        );
    }

    /** Waits until neither pane has moved for 300 ms. */
    private function settle(): void
    {
        $deadline = microtime(true) + 8;
        $last = null;
        $since = microtime(true);
        while (microtime(true) < $deadline) {
            $now = $this->scrollPositions();
            if ($now !== $last) {
                $last = $now;
                $since = microtime(true);
            } elseif (microtime(true) - $since >= 0.3) {
                return;
            }
            usleep(50000);
        }
        $this->fail('scroll positions did not settle: ' . json_encode($last));
    }

    /** Sets scrollTop to $fraction of the pane's scroll range. */
    private function scrollTo(string $selector, float $fraction): void
    {
        $this->page->evaluate(
            '(a) => { const el = document.querySelector(a[0]); el.scrollTop = a[1] * Math.max(0, el.scrollHeight - el.clientHeight); }',
            [$selector, $fraction],
        );
    }

    private function maxScroll(string $selector): float
    {
        return (float) $this->page->evaluate(
            '(sel) => { const el = document.querySelector(sel); return el.scrollHeight - el.clientHeight; }',
            $selector,
        );
    }

    private function editorTopParagraph(): ?int
    {
        $n = $this->page->evaluate(self::EDITOR_TOP_PARAGRAPH_JS);
        return $n === null ? null : (int) $n;
    }

    private function previewTopParagraph(): ?int
    {
        $n = $this->page->evaluate(self::PREVIEW_TOP_PARAGRAPH_JS);
        return $n === null ? null : (int) $n;
    }

    private function assertInLine(?int $editor, ?int $preview, string $context): void
    {
        $this->assertNotNull($editor, "$context: no editor paragraph at the top");
        $this->assertNotNull($preview, "$context: no preview paragraph at the top");
        $this->assertLessThanOrEqual(1, abs($editor - $preview), "$context: editor $editor, preview $preview");
    }

    private function previewBlocks(): array
    {
        return $this->page->evaluate(
            '() => [...document.querySelectorAll("#preview > *")].map(e => [e.tagName, e.dataset.lineStart ?? null, e.dataset.lineEnd ?? null])'
        );
    }

    public function testSyncButtonIsIconOnlyAndFollowsDeleteAfterSeparator(): void
    {
        Note::create(owner: $this->user, title: 'N', body: 'x');
        $this->openApp();
        $this->openNote('N');
        $button = $this->syncButton();
        $this->assertGreaterThanOrEqual(1, $button->locator('svg')->count());
        $this->assertSame('', trim($button->innerText()));
        $this->assertSame('Sync scrolling', $button->getAttribute('aria-label'));
        $this->assertSame('Sync scrolling', $button->getAttribute('title'));

        $geometry = $this->page->evaluate(<<<'JS'
        () => {
          const del = document.getElementById('btn-delete');
          const sep = document.querySelector('#toolbar-type > .toolbar-separator');
          const sync = document.getElementById('btn-scroll-sync');
          const d = del.getBoundingClientRect(), s = sync.getBoundingClientRect(), r = sep.getBoundingClientRect();
          const cs = getComputedStyle(sep);
          return {
            tag: sep.tagName, cls: sep.className, role: sep.getAttribute('role'),
            orientation: sep.getAttribute('aria-orientation'), syncIsNext: sep.nextElementSibling === sync,
            width: r.width, height: r.height, bg: cs.backgroundColor,
            borderWidth: cs.borderLeftWidth, borderColor: cs.borderLeftColor,
            gap: s.left - d.right,
          };
        }
        JS);
        $this->assertSame('SPAN', $geometry['tag'], 'separator element');
        $this->assertSame('toolbar-separator', $geometry['cls']);
        $this->assertSame('separator', $geometry['role']);
        $this->assertSame('vertical', $geometry['orientation']);
        $this->assertTrue($geometry['syncIsNext'], 'sync button must follow the separator after delete');
        $this->assertGreaterThanOrEqual(1, $geometry['width'], 'separator width');
        $this->assertGreaterThanOrEqual(12, $geometry['height'], 'separator height');
        $visible = $geometry['bg'] !== 'rgba(0, 0, 0, 0)'
            || ((float) $geometry['borderWidth'] > 0 && $geometry['borderColor'] !== 'rgba(0, 0, 0, 0)');
        $this->assertTrue($visible, 'separator has no visible color');
        $this->assertGreaterThanOrEqual(16, $geometry['gap'], 'visible gap from Delete to sync button');
    }

    public function testSyncButtonIsNotShownWithoutOpenNote(): void
    {
        $this->openApp();
        $hidden = $this->page->evaluate(
            '() => { const b = document.getElementById("btn-scroll-sync"); return !b || b.getClientRects().length === 0; }'
        );
        $this->assertTrue((bool) $hidden, 'the sync button belongs to the document slot, hidden without an open note');
    }

    public function testSyncButtonIsEnabledAndPressedByDefault(): void
    {
        $this->openNotes('N');
        $this->openNote('N');
        $this->assertFalse($this->syncButton()->isDisabled());
        $this->assertSame('true', $this->pressed());
        $highlighted = $this->page->evaluate(
            '() => getComputedStyle(document.getElementById("btn-scroll-sync")).backgroundColor'
        );
        $plain = $this->page->evaluate(
            '() => getComputedStyle(document.getElementById("btn-new-note")).backgroundColor'
        );
        $this->assertNotSame($plain, $highlighted, 'pressed sync button must look highlighted');
    }

    public function testClickTogglesPressedStateAndStoresChoice(): void
    {
        $this->openNotes('N');
        $this->openNote('N');
        $this->page->click('#btn-scroll-sync');
        $this->assertSame('false', $this->pressed());
        $this->assertSame('0', $this->page->evaluate('(k) => localStorage.getItem(k)', $this->storageKey()));
        $this->page->click('#btn-scroll-sync');
        $this->assertSame('true', $this->pressed());
        $this->assertSame('1', $this->page->evaluate('(k) => localStorage.getItem(k)', $this->storageKey()));
    }

    public function testStoredChoiceSurvivesReload(): void
    {
        $this->openNotes('N');
        $this->openNote('N');
        $this->page->click('#btn-scroll-sync');
        $this->page->reload();
        $this->page->waitForSelector('#tree .row');
        $this->openNote('N');
        $this->assertSame('false', $this->pressed());
    }

    public function testStoredOnChoiceIsRestored(): void
    {
        $this->openNotes('N');
        $this->page->evaluate('(k) => localStorage.setItem(k, "1")', $this->storageKey());
        $this->page->reload();
        $this->page->waitForSelector('#tree .row');
        $this->openNote('N');
        $this->assertSame('true', $this->pressed());
    }

    public function testBlocksCarryLineAttributesForEveryBlockType(): void
    {
        $body = implode("\n", [
            '# Title', '', 'Para one', '', '- a', '- b', '', '> quote', '', '```text', 'x', '```', '',
            '| a | b |', '|---|---|', '| 1 | 2 |', '', '---',
        ]);
        Note::create(owner: $this->user, title: 'Blocks', body: $body);
        $this->openApp();
        $this->openNote('Blocks');
        $this->assertSame([
            ['H1', '1', '2'],
            ['P', '3', '4'],
            ['UL', '5', '7'],
            ['BLOCKQUOTE', '8', '9'],
            ['PRE', '10', '13'],
            ['TABLE', '14', '17'],
            ['HR', '18', '19'],
        ], $this->previewBlocks());
    }

    public function testEditorScrollAlignsPreviewToTopLine(): void
    {
        $this->openNotes('Long');
        $this->openNote('Long');
        // Fractions outside the table (about 0.13-0.2) and the tall code block (about 0.45-0.6).
        foreach ([0.05, 0.1, 0.3, 0.35, 0.7, 0.8] as $fraction) {
            $this->scrollTo(self::EDITOR, $fraction);
            $this->settle();
            $this->assertInLine($this->editorTopParagraph(), $this->previewTopParagraph(), "editor at $fraction");
        }
        $this->assertSame([], $this->page->pageErrors());
    }

    public function testPreviewScrollAlignsEditorTopLine(): void
    {
        $this->openNotes('Long');
        $this->openNote('Long');
        foreach ([30, 60, 90] as $paragraph) {
            $this->page->evaluate(
                '(n) => {
                  const pane = document.querySelector("#preview");
                  const block = [...pane.children].find(e => e.textContent === "Paragraph " + n);
                  pane.scrollTop = block.getBoundingClientRect().top - pane.getBoundingClientRect().top + pane.scrollTop;
                }',
                $paragraph,
            );
            $this->settle();
            $this->assertInLine($this->editorTopParagraph(), $paragraph, "preview at paragraph $paragraph");
        }
    }

    public function testInsideTallCodeBlockPreviewIsBetweenBlockEdges(): void
    {
        $this->openNotes('Long');
        $this->openNote('Long');
        $fraction = $this->page->evaluate(self::FIND_EDITOR_CODE_JS);
        $this->assertNotNull($fraction, 'no editor position shows a code line at the top');
        $this->settle();
        $bounds = $this->page->evaluate(<<<'JS'
        () => {
          const pane = document.querySelector('#preview');
          const pre = pane.querySelector('pre');
          const p = pane.getBoundingClientRect();
          const r = pre.getBoundingClientRect();
          const top = r.top - p.top + pane.scrollTop;
          return { top, bottom: top + r.height, scroll: pane.scrollTop };
        }
        JS);
        $this->assertGreaterThan($bounds['top'], $bounds['scroll'], 'preview must be inside the code block');
        $this->assertLessThan($bounds['bottom'], $bounds['scroll'], 'preview must be inside the code block');
    }

    public function testLeadingPaneIsNotMovedByFeedback(): void
    {
        $this->openNotes('Long');
        $this->openNote('Long');
        $this->scrollTo(self::EDITOR, 0.5);
        $this->settle();
        [$editor, $preview] = $this->scrollPositions();
        $this->page->waitForTimeout(400);
        [$editorAfter, $previewAfter] = $this->scrollPositions();
        $this->assertEqualsWithDelta($editor, $editorAfter, 1, 'editor moved back after the preview followed');
        $this->assertEqualsWithDelta($preview, $previewAfter, 1, 'preview moved after the editor settled');

        $this->scrollTo(self::PREVIEW, 0.5);
        $this->settle();
        [$editor, $preview] = $this->scrollPositions();
        $this->page->waitForTimeout(400);
        [$editorAfter, $previewAfter] = $this->scrollPositions();
        $this->assertEqualsWithDelta($preview, $previewAfter, 1, 'preview moved back after the editor followed');
        $this->assertEqualsWithDelta($editor, $editorAfter, 1, 'editor moved after the preview settled');
    }

    public function testTopAndBottomEndsMatch(): void
    {
        $this->openNotes('Long');
        $this->openNote('Long');
        $this->scrollTo(self::EDITOR, 1);
        $this->settle();
        $this->assertEqualsWithDelta($this->maxScroll(self::PREVIEW), $this->scrollPositions()[1], 1, 'editor end');

        $this->scrollTo(self::EDITOR, 0);
        $this->settle();
        $this->assertEqualsWithDelta(0, $this->scrollPositions()[1], 1, 'editor top');

        $this->scrollTo(self::PREVIEW, 1);
        $this->settle();
        $this->assertEqualsWithDelta($this->maxScroll(self::EDITOR), $this->scrollPositions()[0], 1, 'preview end');

        $this->scrollTo(self::PREVIEW, 0);
        $this->settle();
        $this->assertEqualsWithDelta(0, $this->scrollPositions()[0], 1, 'preview top');
    }

    public function testTypingKeepsAlignmentAndEditorScroll(): void
    {
        $this->openNotes('Long');
        $this->openNote('Long');
        $this->scrollTo(self::EDITOR, 0.5);
        $this->settle();
        $before = $this->scrollPositions()[0];
        $this->assertTrue($this->page->evaluate(self::MARK_PARAGRAPH_JS), 'no visible paragraph line to type into');
        $this->page->click('[data-test-target]');
        $this->page->keyboard()->press('End');
        $this->page->keyboard()->type('x');
        $this->page->waitForFunction(
            "[...document.querySelectorAll('#preview p')].some(p => /^Paragraph \\d+x$/.test(p.textContent))"
        );
        $this->settle();
        $this->assertEqualsWithDelta($before, $this->scrollPositions()[0], 1, 'typing moved the editor');
        $this->assertInLine($this->editorTopParagraph(), $this->previewTopParagraph(), 'after typing');
    }

    public function testOpeningAnotherNoteResetsBothPanesToZero(): void
    {
        $this->openNotes('Long', 'Other');
        $this->openNote('Long');
        $this->scrollTo(self::EDITOR, 0.5);
        $this->settle();
        $this->assertGreaterThan(0, $this->scrollPositions()[0]);
        $this->openNote('Other');
        $this->assertSame([0.0, 0.0], array_map('floatval', $this->scrollPositions()));
    }

    public function testToggleOffStopsBothDirectionsAndOnAlignsImmediately(): void
    {
        $this->openNotes('Long');
        $this->openNote('Long');
        $this->page->click('#btn-scroll-sync');
        $this->assertSame('false', $this->pressed());

        $this->scrollTo(self::EDITOR, 0.5);
        $this->settle();
        $this->assertEqualsWithDelta(0, $this->scrollPositions()[1], 1, 'preview followed while sync is off');

        $this->scrollTo(self::PREVIEW, 0.8);
        $this->settle();
        $editor = $this->scrollPositions()[0];
        $this->assertEqualsWithDelta(0.5 * $this->maxScroll(self::EDITOR), $editor, 1, 'editor followed while sync is off');

        $this->page->click('#btn-scroll-sync');
        $this->assertSame('true', $this->pressed());
        $this->settle();
        $this->assertInLine($this->editorTopParagraph(), $this->previewTopParagraph(), 'after switching sync on');
    }

    public function testShortNoteWorksWithoutErrors(): void
    {
        $this->openNotes('Short');
        $this->openNote('Short');
        $this->scrollTo(self::EDITOR, 1);
        $this->scrollTo(self::PREVIEW, 1);
        $this->settle();
        $this->assertSame([0.0, 0.0], array_map('floatval', $this->scrollPositions()));
        $this->page->click('#btn-scroll-sync');
        $this->page->click('#btn-scroll-sync');
        $this->assertSame([], $this->page->pageErrors());
    }
}
