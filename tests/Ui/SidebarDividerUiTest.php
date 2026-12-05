<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * Resizable sidebar (wide layout): #sidebar-divider is a sibling after #sidebar inside <main>, a thin
 * bar that replaces the native resize handle. Mouse drag sets the sidebar width to the pointer position
 * relative to the main area's left edge, ArrowLeft/ArrowRight move it 20px, double-click resets to
 * 280px. Limits 160px to 60% of the window width. Stored per user under "notebook:<userId>:sidebar-width".
 */
final class SidebarDividerUiTest extends UiTestCase
{
    private const DEFAULT_WIDTH = 280.0;

    private function key(): string
    {
        return sprintf('notebook:%d:sidebar-width', $this->user->id);
    }

    private function stored(): ?string
    {
        return $this->storedValue($this->key());
    }

    private function setStored(string $value): void
    {
        $this->page->evaluate('(a) => localStorage.setItem(a[0], a[1])', [$this->key(), $value]);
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

    private function sidebarWidth(): float
    {
        return (float) $this->page->evaluate('() => document.getElementById("sidebar").getBoundingClientRect().width');
    }

    private function dividerBox(): array
    {
        $box = $this->page->evaluate('() => document.getElementById("sidebar-divider")?.getBoundingClientRect().toJSON() ?? null');
        $this->assertIsArray($box, '#sidebar-divider must exist');
        return $this->center($box);
    }

    private function dragTo(float $x): void
    {
        [$cx, $cy] = $this->dividerBox();
        $this->page->mouse()->move($cx, $cy);
        $this->page->mouse()->down();
        $this->page->mouse()->move($x, $cy, ['steps' => 8]);
        $this->page->mouse()->up();
        $this->page->waitForTimeout(100);
    }

    private function focusDivider(): void
    {
        $this->page->evaluate('() => document.getElementById("sidebar-divider").focus()');
    }

    private function dividerVisible(): bool
    {
        return (bool) $this->page->evaluate(self::VISIBLE_JS_DIVIDER);
    }

    private const VISIBLE_JS_DIVIDER = <<<'JS'
    () => {
      const el = document.getElementById("sidebar-divider");
      if (!el) return false;
      const r = el.getBoundingClientRect();
      return el.getClientRects().length > 0 && r.width > 0 && r.height > 0;
    }
    JS;

    public function testDividerIsASiblingAfterSidebarInsideMain(): void
    {
        $this->openApp();
        $structure = $this->page->evaluate(
            '() => { const d = document.getElementById("sidebar-divider"); const s = document.getElementById("sidebar");'
            . ' return { parentIsMain: d?.parentElement?.tagName === "MAIN", after: s?.nextElementSibling === d }; }'
        );
        $this->assertTrue($structure['parentIsMain'], '#sidebar-divider must be a direct child of <main>');
        $this->assertTrue($structure['after'], '#sidebar-divider must directly follow #sidebar');
    }

    public function testDividerHasAccessibleAttributes(): void
    {
        $this->openApp();
        $divider = $this->page->locator('#sidebar-divider');
        $this->assertSame(1, $divider->count(), '#sidebar-divider must exist');
        $this->assertSame('separator', (string) $divider->getAttribute('role'));
        $this->assertSame('vertical', (string) $divider->getAttribute('aria-orientation'));
        $this->assertSame('Resize sidebar', (string) $divider->getAttribute('aria-label'));
        $this->assertSame('0', (string) $divider->getAttribute('tabindex'));
    }

    public function testDividerIsAThinColResizeBarWithTheBinLook(): void
    {
        $this->openApp();
        $style = $this->page->evaluate(
            '() => { const cs = getComputedStyle(document.getElementById("sidebar-divider"));'
            . ' return { cursor: cs.cursor, bg: cs.backgroundColor, width: document.getElementById("sidebar-divider").getBoundingClientRect().width }; }'
        );
        $this->assertLessThanOrEqual(8.0, $style['width'], 'the divider is a thin bar (at most about 8px)');
        $this->assertSame('col-resize', $style['cursor']);
        $this->assertSame('rgb(17, 17, 17)', $style['bg'], 'same #111 background as #bin-divider');
    }

    public function testSidebarNoLongerUsesNativeResizeHandle(): void
    {
        $this->openApp();
        $resize = (string) $this->page->evaluate('() => getComputedStyle(document.getElementById("sidebar")).resize');
        $this->assertSame('none', $resize, '#sidebar must not use the native resize handle');
    }

    public function testDefaultWidthIs280Pixels(): void
    {
        $this->setWidth(1280);
        $this->openApp();
        $this->assertEqualsWithDelta(self::DEFAULT_WIDTH, $this->sidebarWidth(), 2.0);
    }

    public function testDraggingDividerSetsWidthToPointerPositionWithoutJump(): void
    {
        $this->setWidth(1280);
        $this->openApp();
        [$x, $y] = $this->dividerBox();
        $this->page->mouse()->move($x, $y);
        $this->page->mouse()->down();
        $this->page->mouse()->up();
        $this->page->waitForTimeout(100);
        $this->assertEqualsWithDelta(self::DEFAULT_WIDTH, $this->sidebarWidth(), 2.0, 'a press without a move must not change the width');

        $this->dragTo(400.0);

        $this->assertEqualsWithDelta(400.0, $this->sidebarWidth(), 3.0, 'the sidebar follows the pointer x relative to main');
    }

    public function testDragIsRelativeToMainLeftEdge(): void
    {
        $this->setWidth(1280);
        $this->openApp();
        $this->dragTo(350.0);
        $this->assertEqualsWithDelta(350.0, $this->sidebarWidth(), 3.0);
    }

    public function testDragCannotGoBelowMinimum160(): void
    {
        $this->setWidth(1280);
        $this->openApp();
        $this->dragTo(40.0);
        $this->assertEqualsWithDelta(160.0, $this->sidebarWidth(), 2.0, 'minimum width is 160px');
    }

    public function testDragCannotGoAbove60PercentOfWindowWidth(): void
    {
        $this->setWidth(1000);
        $this->openApp();
        $this->dragTo(990.0);
        $this->assertEqualsWithDelta(600.0, $this->sidebarWidth(), 3.0, 'maximum width is 60% of the window width');
    }

    public function testDragEndStoresWidthPerUser(): void
    {
        $this->setWidth(1280);
        $this->openApp();
        $this->assertNull($this->stored(), 'nothing is stored before the user resizes');

        $this->dragTo(420.0);

        $this->assertNotNull($this->stored(), 'drag end must store notebook:<userId>:sidebar-width');
        $this->assertEqualsWithDelta(420.0, (float) $this->stored(), 3.0, 'the stored value is the width in px');
    }

    public function testStoredWidthSurvivesReload(): void
    {
        $this->setWidth(1280);
        $this->openApp();
        $this->dragTo(420.0);
        $width = $this->sidebarWidth();

        $this->reloadApp();

        $this->assertEqualsWithDelta($width, $this->sidebarWidth(), 2.0, 'the width survives a reload');
    }

    public function testArrowKeysResizeInTwentyPixelSteps(): void
    {
        $this->setWidth(1280);
        $this->openApp();
        $this->focusDivider();
        $start = $this->sidebarWidth();

        $this->page->keyboard()->press('ArrowRight');
        $this->page->waitForTimeout(100);
        $grown = $this->sidebarWidth();
        $this->page->keyboard()->press('ArrowLeft');
        $this->page->keyboard()->press('ArrowLeft');
        $this->page->waitForTimeout(100);
        $shrunk = $this->sidebarWidth();

        $this->assertEqualsWithDelta($start + 20, $grown, 1.5, 'ArrowRight grows the sidebar by 20px');
        $this->assertEqualsWithDelta($start - 20, $shrunk, 1.5, 'two ArrowLeft presses from the grown width shrink it by 40px in total');
    }

    public function testKeyboardChangeIsStored(): void
    {
        $this->setWidth(1280);
        $this->openApp();
        $this->focusDivider();
        $this->page->keyboard()->press('ArrowRight');
        $this->page->waitForTimeout(100);

        $this->assertNotNull($this->stored(), 'a key press must store the width');
        $this->assertEqualsWithDelta(300.0, (float) $this->stored(), 1.5);
    }

    public function testDoubleClickResetsToDefault(): void
    {
        $this->setWidth(1280);
        $this->openApp();
        $this->dragTo(500.0);
        [$x, $y] = $this->dividerBox();

        $this->page->mouse()->dblclick($x, $y);
        $this->page->waitForTimeout(100);

        $this->assertEqualsWithDelta(self::DEFAULT_WIDTH, $this->sidebarWidth(), 2.0, 'double-click resets to 280px');
        $this->assertEqualsWithDelta(self::DEFAULT_WIDTH, (float) $this->stored(), 1.5, 'the reset is stored');
    }

    public function testCorruptStoredWidthFallsBackToDefault(): void
    {
        $this->setWidth(1280);
        $this->openApp();
        foreach (['<<corrupt>>', '', 'NaN-ish'] as $value) {
            $this->setStored($value);
            $this->reloadApp();
            $this->assertEqualsWithDelta(self::DEFAULT_WIDTH, $this->sidebarWidth(), 2.0, "corrupt value '$value' means 280px");
        }
        $this->assertSame([], $this->page->pageErrors(), 'corrupt values must not cause page errors');
    }

    public function testOutOfRangeStoredWidthIsClamped(): void
    {
        $this->setWidth(1000);
        $this->openApp();

        $this->setStored('10');
        $this->reloadApp();
        $this->assertEqualsWithDelta(160.0, $this->sidebarWidth(), 2.0, 'a stored value below 160 is clamped to 160');

        $this->setStored('9000');
        $this->reloadApp();
        $this->assertEqualsWithDelta(600.0, $this->sidebarWidth(), 3.0, 'a stored value above 60% is clamped');
    }

    public function testStoredWidthIsPerUser(): void
    {
        $bob = User::create('bob', 'pw');
        $bobKey = sprintf('notebook:%d:sidebar-width', $bob->id);
        $this->setWidth(1280);
        $this->openApp();
        $this->page->evaluate('(a) => localStorage.setItem(a[0], a[1])', [$bobKey, '500']);
        $this->reloadApp();
        $this->assertEqualsWithDelta(self::DEFAULT_WIDTH, $this->sidebarWidth(), 2.0, "bob's width must not apply to alice");

        $this->dragTo(360.0);
        $this->assertSame('500', $this->storedValue($bobKey), "alice's drag must not change bob's width");
    }

    public function testDividerIsHiddenWhenSidebarIsCollapsed(): void
    {
        $this->setWidth(1280);
        $this->openApp();
        $this->assertTrue($this->dividerVisible());

        $this->page->click('#btn-sidebar');
        $this->page->waitForFunction('document.getElementById("sidebar").hasAttribute("inert")');

        $this->assertFalse($this->dividerVisible(), 'the divider is hidden with the sidebar collapsed');
    }

    public function testDividerIsHiddenInCompactLayoutAndOverlayKeepsFixedWidth(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->setWidth(600);
        $this->openApp();
        $this->assertFalse($this->dividerVisible(), 'no divider in the compact layout');

        $this->page->click('#btn-sidebar');
        $this->page->waitForFunction('document.getElementById("sidebar").getClientRects().length > 0');

        $this->assertFalse($this->dividerVisible(), 'no divider in the compact overlay either');
        $this->assertEqualsWithDelta(280.0, $this->sidebarWidth(), 2.0, 'compact overlay width is min(280px, 85vw)');
    }

    public function testStoredWidthIsNotAppliedInCompactLayout(): void
    {
        $this->setWidth(1280);
        $this->openApp();
        $this->setStored('500');
        $this->setWidth(600);
        $this->reloadApp();
        $this->page->click('#btn-sidebar');
        $this->page->waitForFunction('document.getElementById("sidebar").getClientRects().length > 0');
        $this->assertEqualsWithDelta(280.0, $this->sidebarWidth(), 2.0, 'compact keeps the overlay width');
    }
}
