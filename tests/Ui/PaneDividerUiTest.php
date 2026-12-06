<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * Resizable editor and preview split (wide layout, view mode split): #pane-divider sits in #panes
 * between #editor-host and #preview. Mouse drag sets the editor's share of the panes area, ArrowLeft and
 * ArrowRight move it 20px, double-click resets to 50/50. Editor and preview keep at least 20% each.
 * Stored per user under "notebook:<userId>:split" as the editor share (0.2 to 0.8).
 */
final class PaneDividerUiTest extends UiTestCase
{
    private const VISIBLE_JS = <<<'JS'
    () => {
      const el = document.getElementById("pane-divider");
      if (!el) return false;
      const r = el.getBoundingClientRect();
      return el.getClientRects().length > 0 && r.width > 0 && r.height > 0;
    }
    JS;

    private function splitKey(): string
    {
        return sprintf('notebook:%d:split', $this->user->id);
    }

    private function viewModeKey(): string
    {
        return sprintf('notebook:%d:view-mode', $this->user->id);
    }

    private function setStored(string $key, string $value): void
    {
        $this->page->evaluate('(a) => localStorage.setItem(a[0], a[1])', [$key, $value]);
    }

    private function reloadApp(): void
    {
        $this->page->reload();
        $this->page->waitForSelector('#tree .row, #tree .empty-tree', ['state' => 'attached']);
    }

    private function storedValue(string $key): ?string
    {
        return $this->page->evaluate('(k) => localStorage.getItem(k)', $key);
    }

    private function setWidth(int $width): void
    {
        $this->page->page->setViewportSize($width, 800);
    }

    private function widths(): array
    {
        return $this->page->evaluate(
            '() => [document.getElementById("editor-host").getBoundingClientRect().width,'
            . ' document.getElementById("preview").getBoundingClientRect().width]'
        );
    }

    /** Editor share of the panes area, the divider excluded. */
    private function ratio(): float
    {
        $this->page->waitForFunction('document.getElementById("editor-host").getBoundingClientRect().width > 0 && document.getElementById("preview").getBoundingClientRect().width > 0');
        [$editor, $preview] = $this->widths();
        return $editor / ($editor + $preview);
    }

    private function dividerBox(): array
    {
        $box = $this->page->evaluate('() => document.getElementById("pane-divider")?.getBoundingClientRect().toJSON() ?? null');
        $this->assertIsArray($box, '#pane-divider must exist');
        return $this->center($box);
    }

    private function dragTo(float $x): void
    {
        [$cx, $cy] = $this->dividerBox();
        $this->page->mouse()->move($cx, $cy);
        $this->page->mouse()->down();
        $this->page->mouse()->move($x, $cy, ['steps' => 8]);
        $this->page->mouse()->up();
        $this->page->settle();
    }

    private function focusDivider(): void
    {
        $this->page->evaluate('() => document.getElementById("pane-divider").focus()');
    }

    private function dividerVisible(): bool
    {
        return (bool) $this->page->evaluate(self::VISIBLE_JS);
    }

    /** Wide layout, split view, a note open. */
    private function openSplit(string $body = '# Heading'): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: $body);
        $this->setWidth(1280);
        $this->openApp();
        $this->setStored($this->viewModeKey(), 'split');
        $this->reloadApp();
        $this->row('Alpha')->click();
        $this->page->waitForFunction('document.getElementById("title").value === "Alpha"');
        $this->page->waitForFunction('!!document.querySelector("#editor-host .cm-line")');
        $this->page->waitForFunction('document.getElementById("preview").getBoundingClientRect().width > 0');
    }

    public function testDividerSitsBetweenEditorAndPreviewInPanes(): void
    {
        $this->openSplit();
        $structure = $this->page->evaluate(
            '() => { const d = document.getElementById("pane-divider"); const p = document.getElementById("panes");'
            . ' return { inPanes: d?.parentElement === p, afterEditor: d?.previousElementSibling?.id ?? null,'
            . ' beforePreview: d?.nextElementSibling?.id ?? null }; }'
        );
        $this->assertTrue($structure['inPanes'], '#pane-divider must be a direct child of #panes');
        $this->assertSame('editor-host', $structure['afterEditor']);
        $this->assertSame('preview', $structure['beforePreview']);
    }

    public function testDividerHasAccessibleAttributesAndLook(): void
    {
        $this->openSplit();
        $divider = $this->page->locator('#pane-divider');
        $this->assertSame(1, $divider->count(), '#pane-divider must exist');
        $this->assertSame('separator', (string) $divider->getAttribute('role'));
        $this->assertSame('vertical', (string) $divider->getAttribute('aria-orientation'));
        $this->assertSame('Resize editor and preview', (string) $divider->getAttribute('aria-label'));
        $this->assertSame('0', (string) $divider->getAttribute('tabindex'));

        $style = $this->page->evaluate(
            '() => { const el = document.getElementById("pane-divider"); const cs = getComputedStyle(el);'
            . ' return { width: el.getBoundingClientRect().width, cursor: cs.cursor, bg: cs.backgroundColor }; }'
        );
        $this->assertLessThanOrEqual(8.0, $style['width'], 'the divider is a thin bar (at most about 8px)');
        $this->assertSame('col-resize', $style['cursor']);
        $this->assertSame('rgb(17, 17, 17)', $style['bg'], 'same #111 background as #bin-divider');
    }

    public function testDefaultSplitIsFiftyFifty(): void
    {
        $this->openSplit();
        $this->assertEqualsWithDelta(0.5, $this->ratio(), 0.01);
    }

    public function testDraggingDividerRightGrowsEditor(): void
    {
        $this->openSplit();
        [$editorBefore, $previewBefore] = $this->widths();
        $total = $editorBefore + $previewBefore;

        [$x] = $this->dividerBox();
        $this->dragTo($x + 100.0);

        [$editor] = $this->widths();
        $this->assertEqualsWithDelta($editorBefore + 100.0, $editor, 3.0, 'dragging right by 100px grows the editor by 100px');
        $this->assertEqualsWithDelta(($editorBefore + 100.0) / $total, $this->ratio(), 0.01);
    }

    public function testDragCannotShrinkEditorOrPreviewBelowTwentyPercent(): void
    {
        $this->openSplit();
        $this->dragTo(5.0);
        $this->assertEqualsWithDelta(0.2, $this->ratio(), 0.01, 'the editor keeps at least 20%');

        $this->dragTo(1270.0);
        $this->assertEqualsWithDelta(0.8, $this->ratio(), 0.01, 'the preview keeps at least 20%');
    }

    public function testArrowKeysResizeInTwentyPixelSteps(): void
    {
        $this->openSplit();
        $this->focusDivider();
        [$start] = $this->widths();

        $this->page->keyboard()->press('ArrowRight');
        $this->page->settle();
        [$grown] = $this->widths();
        $this->page->keyboard()->press('ArrowLeft');
        $this->page->keyboard()->press('ArrowLeft');
        $this->page->settle();
        [$shrunk] = $this->widths();

        $this->assertEqualsWithDelta($start + 20, $grown, 1.5, 'ArrowRight grows the editor by 20px');
        $this->assertEqualsWithDelta($start - 20, $shrunk, 1.5, 'ArrowLeft shrinks the editor by 20px');
    }

    public function testDoubleClickResetsToFiftyFifty(): void
    {
        $this->openSplit();
        [$x] = $this->dividerBox();
        $this->dragTo($x + 150.0);
        $this->assertGreaterThan(0.55, $this->ratio(), 'precondition: the split was moved');
        [$x, $y] = $this->dividerBox();

        $this->page->mouse()->dblclick($x, $y);
        $this->page->settle();

        $this->assertEqualsWithDelta(0.5, $this->ratio(), 0.01, 'double-click resets to 50/50');
        $this->assertEqualsWithDelta(0.5, (float) $this->storedValue($this->splitKey()), 0.01);
    }

    public function testDragStoresRatioAndSurvivesReload(): void
    {
        $this->openSplit();
        $this->assertNull($this->storedValue($this->splitKey()), 'nothing stored before the user resizes');
        [$x] = $this->dividerBox();
        $this->dragTo($x - 150.0);
        $ratio = $this->ratio();

        $stored = $this->storedValue($this->splitKey());
        $this->assertNotNull($stored, 'drag end must store notebook:<userId>:split');
        $this->assertEqualsWithDelta($ratio, (float) $stored, 0.01, 'the stored value is the editor share');

        $this->reloadApp();
        $this->row('Alpha')->click();
        $this->page->waitForFunction('!!document.querySelector("#editor-host .cm-line")');
        $this->assertEqualsWithDelta($ratio, $this->ratio(), 0.01, 'the split survives a reload');
    }

    public function testKeyboardChangeIsStored(): void
    {
        $this->openSplit();
        $this->focusDivider();
        $this->page->keyboard()->press('ArrowLeft');
        $this->page->settle();
        $this->assertNotNull($this->storedValue($this->splitKey()), 'a key press must store the ratio');
        $this->assertEqualsWithDelta($this->ratio(), (float) $this->storedValue($this->splitKey()), 0.01);
    }

    public function testCorruptStoredRatioMeansFiftyFifty(): void
    {
        $this->openSplit();
        foreach (['<<corrupt>>', '', 'half'] as $value) {
            $this->setStored($this->splitKey(), $value);
            $this->reloadApp();
            $this->row('Alpha')->click();
            $this->page->waitForFunction('!!document.querySelector("#editor-host .cm-line")');
            $this->assertEqualsWithDelta(0.5, $this->ratio(), 0.01, "corrupt value '$value' means 50/50");
        }
        $this->assertSame([], $this->page->pageErrors(), 'corrupt values must not cause page errors');
    }

    public function testOutOfRangeStoredRatioIsClamped(): void
    {
        $this->openSplit();
        $this->setStored($this->splitKey(), '0.95');
        $this->reloadApp();
        $this->row('Alpha')->click();
        $this->page->waitForFunction('!!document.querySelector("#editor-host .cm-line")');
        $this->assertEqualsWithDelta(0.8, $this->ratio(), 0.01, 'a stored ratio above 0.8 is clamped');

        $this->setStored($this->splitKey(), '-1');
        $this->reloadApp();
        $this->row('Alpha')->click();
        $this->page->waitForFunction('!!document.querySelector("#editor-host .cm-line")');
        $this->assertEqualsWithDelta(0.2, $this->ratio(), 0.01, 'a stored ratio below 0.2 is clamped');
    }

    public function testRatioIsKeptWhenWindowIsResized(): void
    {
        $this->openSplit();
        [$x] = $this->dividerBox();
        $this->dragTo($x - 150.0);
        $ratio = $this->ratio();

        $this->setWidth(1000);
        $this->page->settle();

        $this->assertEqualsWithDelta($ratio, $this->ratio(), 0.01, 'the split keeps its share, not its pixels');
    }

    public function testDividerIsOnlyVisibleInSplitView(): void
    {
        $this->openSplit();
        $this->assertTrue($this->dividerVisible(), 'visible in split view');

        $this->page->click('#btn-view-editor');
        $this->page->settle();
        $this->assertFalse($this->dividerVisible(), 'hidden in editor-only view');

        $this->page->click('#btn-view-preview');
        $this->page->settle();
        $this->assertFalse($this->dividerVisible(), 'hidden in preview-only view');
    }

    public function testDividerIsHiddenInCompactLayout(): void
    {
        $this->openSplit();
        $this->setWidth(600);
        $this->page->settle();
        $this->assertFalse($this->dividerVisible(), 'hidden in the compact layout');
    }
}
