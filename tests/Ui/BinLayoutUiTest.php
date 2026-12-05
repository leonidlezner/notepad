<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * Bin layout in the wide sidebar (docs/issues/trash-bin.md, UI level criteria 2 and 3): the bin is the
 * lower part of #sidebar under #tree, a draggable divider (mouse and ArrowUp/ArrowDown, 20px steps),
 * a collapsible list, and per-user state under "notebook:<userId>:bin" as JSON {"collapsed","height"}.
 */
final class BinLayoutUiTest extends BinUiTestCase
{
    private const GEOMETRY_JS = <<<'JS'
    () => {
      const q = (id) => document.getElementById(id);
      const r = (e) => e.getBoundingClientRect();
      const side = q("sidebar"), tree = q("tree"), div = q("bin-divider"), bin = q("bin"), list = q("bin-list");
      return {
        sidebarTag: side.tagName,
        binTag: bin.tagName,
        treeInSidebar: side.contains(tree),
        dividerInSidebar: side.contains(div),
        binInSidebar: side.contains(bin),
        listInBin: bin.contains(list),
        treeBottom: r(tree).bottom,
        dividerTop: r(div).top,
        dividerBottom: r(div).bottom,
        binTop: r(bin).top,
      };
    }
    JS;

    private function binHeight(): float
    {
        return (float) $this->page->evaluate('() => document.getElementById("bin").getBoundingClientRect().height');
    }

    private function dividerCenter(): array
    {
        $box = $this->page->evaluate('() => document.getElementById("bin-divider")?.getBoundingClientRect().toJSON() ?? null');
        $this->assertIsArray($box, '#bin-divider must exist');
        return $this->center($box);
    }

    private function stored(): ?array
    {
        $raw = $this->storedValue($this->binKey());
        return $raw === null ? null : json_decode($raw, true);
    }

    private function expanded(): string
    {
        return (string) $this->page->locator('#bin-toggle')->getAttribute('aria-expanded');
    }

    private function resizeWithMouse(float $dy): void
    {
        [$x, $y] = $this->dividerCenter();
        $this->page->mouse()->move($x, $y);
        $this->page->mouse()->down();
        $this->page->mouse()->move($x, $y + $dy, ['steps' => 8]);
        $this->page->mouse()->up();
        $this->page->waitForTimeout(100);
    }

    private function focusDivider(): void
    {
        $this->page->evaluate('() => document.getElementById("bin-divider").focus()');
    }

    public function testBinIsTheLowerPartOfTheSidebarBelowTheTree(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        Note::create(owner: $this->user, title: 'Gone', deletedAt: self::T_NEW);
        $this->openApp();
        $geometry = $this->page->evaluate(self::GEOMETRY_JS);
        $this->assertIsArray($geometry, '#sidebar, #tree, #bin-divider and #bin must exist');

        $this->assertSame('ASIDE', $geometry['sidebarTag'], '#sidebar must be an aside');
        $this->assertSame('SECTION', $geometry['binTag'], '#bin must be a section');
        $this->assertTrue($geometry['treeInSidebar']);
        $this->assertTrue($geometry['dividerInSidebar']);
        $this->assertTrue($geometry['binInSidebar']);
        $this->assertTrue($geometry['listInBin']);
        $this->assertLessThanOrEqual($geometry['dividerTop'] + 1, $geometry['treeBottom'], 'the tree ends above the divider');
        $this->assertLessThanOrEqual($geometry['binTop'] + 1, $geometry['dividerBottom'], 'the divider sits above the bin');
    }

    public function testDividerAndToggleHaveAccessibleAttributes(): void
    {
        $this->openApp();

        $divider = $this->page->locator('#bin-divider');
        $this->assertSame('separator', (string) $divider->getAttribute('role'));
        $this->assertSame('horizontal', (string) $divider->getAttribute('aria-orientation'));
        $this->assertSame('0', (string) $divider->getAttribute('tabindex'));
        $this->assertSame('bin-list', (string) $this->page->locator('#bin-toggle')->getAttribute('aria-controls'));
        $this->assertSame('true', $this->expanded(), 'the bin is expanded by default');
        $this->assertSame(1, $this->page->locator('#bin-toggle #bin-count')->count(), 'the count is part of the toggle');
    }

    public function testBinHeaderHoldsTheToggleAndTheEmptyBinButton(): void
    {
        Note::create(owner: $this->user, title: 'Gone', deletedAt: self::T_NEW);
        $this->openApp();

        $structure = $this->page->evaluate(
            '() => { const bin = document.getElementById("bin"); const h = document.getElementById("bin-header");'
            . ' return { firstChild: bin.firstElementChild?.id ?? null, headerTag: h?.tagName ?? null, toggleInHeader: !!h?.querySelector(":scope > #bin-toggle"),'
            . ' buttonInHeader: !!h?.querySelector(":scope > #btn-empty-bin"), dividerButtons: document.querySelectorAll("#bin-divider button").length }; }'
        );
        $this->assertSame('bin-header', $structure['firstChild'], '#bin-header is the first child of #bin');
        $this->assertSame('DIV', $structure['headerTag']);
        $this->assertTrue($structure['toggleInHeader'], '#bin-toggle is a direct child of #bin-header');
        $this->assertTrue($structure['buttonInHeader'], '#btn-empty-bin is a direct child of #bin-header');
        $this->assertSame(0, $structure['dividerButtons'], 'the divider holds no button');
    }

    public function testDividerIsAThinSeparatorBar(): void
    {
        Note::create(owner: $this->user, title: 'Gone', deletedAt: self::T_NEW);
        $this->openApp();

        $height = (float) $this->page->evaluate('() => document.getElementById("bin-divider").getBoundingClientRect().height');
        $this->assertLessThanOrEqual(8.0, $height, 'the divider is a thin bar (at most about 8px)');
    }

    public function testBinToggleReadsBinAndCount(): void
    {
        Note::create(owner: $this->user, title: 'Gone', deletedAt: self::T_NEW);
        Note::create(owner: $this->user, title: 'Gone2', deletedAt: self::T_OLD);
        $this->openApp();

        $this->assertSame('Bin (2)', $this->binToggleText());
        $this->assertSame('2', $this->binCount());
    }

    public function testDraggingDividerUpGrowsTheBin(): void
    {
        Note::create(owner: $this->user, title: 'Gone', deletedAt: self::T_NEW);
        $this->openApp();
        $before = $this->binHeight();

        $this->resizeWithMouse(-60);

        $this->assertEqualsWithDelta($before + 60, $this->binHeight(), 4.0, 'dragging the divider up by 60px grows the bin by 60px');
    }

    public function testArrowKeysResizeTheBinInTwentyPixelSteps(): void
    {
        Note::create(owner: $this->user, title: 'Gone', deletedAt: self::T_NEW);
        $this->openApp();
        $this->focusDivider();
        $start = $this->binHeight();

        $this->page->keyboard()->press('ArrowUp');
        $this->page->waitForTimeout(100);
        $up = $this->binHeight();
        $this->page->keyboard()->press('ArrowDown');
        $this->page->waitForTimeout(100);
        $down = $this->binHeight();

        $this->assertEqualsWithDelta(20.0, abs($up - $start), 1.0, 'one ArrowUp moves the divider 20px');
        $this->assertEqualsWithDelta(20.0, abs($down - $up), 1.0, 'one ArrowDown moves the divider 20px');
        $this->assertTrue(($up - $start) * ($down - $up) < 0, 'ArrowUp and ArrowDown move in opposite directions');
    }

    public function testResizedHeightSurvivesReloadAndIsStoredAsJson(): void
    {
        Note::create(owner: $this->user, title: 'Gone', deletedAt: self::T_NEW);
        $this->openApp();
        $this->resizeWithMouse(-60);
        $height = $this->binHeight();

        $stored = $this->stored();
        $this->assertIsArray($stored, 'bin state must be stored as JSON under notebook:<userId>:bin');
        $this->assertIsNumeric($stored['height'] ?? null);
        $this->assertFalse($stored['collapsed'] ?? true);

        $this->reloadApp();
        $this->assertEqualsWithDelta($height, $this->binHeight(), 2.0, 'the height survives a reload');
    }

    public function testCollapseToggleHidesTheListAndSurvivesReload(): void
    {
        Note::create(owner: $this->user, title: 'Gone', deletedAt: self::T_NEW);
        $this->openApp();

        $this->page->click('#bin-toggle');
        $this->page->waitForFunction('document.getElementById("bin-toggle").getAttribute("aria-expanded") === "false"');
        $this->assertFalse($this->visible('#bin-list'), 'the list is hidden when collapsed');
        $this->assertTrue((bool) ($this->stored()['collapsed'] ?? false), 'collapsed state is stored');

        $this->reloadApp();
        $this->assertSame('false', $this->expanded(), 'collapsed state survives a reload');
        $this->assertFalse($this->visible('#bin-list'));

        $this->page->click('#bin-toggle');
        $this->page->waitForFunction('document.getElementById("bin-toggle").getAttribute("aria-expanded") === "true"');
        $this->assertTrue($this->visible('#bin-list'), 'the list is shown again when expanded');
        $this->assertFalse((bool) ($this->stored()['collapsed'] ?? true));
    }

    public function testEmptyBinShowsHintAndHasNoDivider(): void
    {
        $this->openApp();

        $this->assertSame('Bin is empty', trim($this->page->locator('#bin-list .empty-bin')->innerText()));
        $this->assertSame('0', $this->binCount());
        $this->assertFalse($this->visible('#bin-divider'), 'no divider is shown for an empty bin');
    }

    public function testCorruptStoredBinValueFallsBackToDefaults(): void
    {
        Note::create(owner: $this->user, title: 'Gone', deletedAt: self::T_NEW);
        $this->openApp();

        foreach (['<<corrupt>>', '{"collapsed":"yes","height":"tall"}'] as $value) {
            $this->page->evaluate('(a) => localStorage.setItem(a[0], a[1])', [$this->binKey(), $value]);
            $this->reloadApp();
            $this->assertSame('true', $this->expanded(), "corrupt value '$value' means expanded");
            $this->assertTrue($this->visible('#bin-list .bin-row'), "corrupt value '$value' keeps the rows visible");
        }
        $this->assertSame([], $this->page->pageErrors(), 'corrupt values must not cause page errors');
    }

    public function testBinStateIsStoredUnderTheUsersOwnKey(): void
    {
        $bob = User::create('bob', 'pw');
        $bobKey = sprintf('notebook:%d:bin', $bob->id);
        $bobValue = '{"collapsed":true,"height":50}';
        $this->openApp();
        $this->page->evaluate('(a) => localStorage.setItem(a[0], a[1])', [$bobKey, $bobValue]);
        $this->reloadApp();

        $this->assertSame('true', $this->expanded(), "another user's collapsed state must not apply to alice");

        $this->page->click('#bin-toggle');
        $this->page->waitForFunction('document.getElementById("bin-toggle").getAttribute("aria-expanded") === "false"');
        $this->assertNotNull($this->storedValue($this->binKey()));
        $this->assertSame($bobValue, $this->storedValue($bobKey), "alice's toggle must not change bob's state");
    }

    public function testCollapsingTheSidebarHidesTheBinToo(): void
    {
        Note::create(owner: $this->user, title: 'Gone', deletedAt: self::T_NEW);
        $this->openApp();
        $this->assertTrue($this->visible('#bin-list .bin-row'));

        $this->page->click('#btn-sidebar');
        $this->page->waitForFunction('document.getElementById("sidebar").hasAttribute("inert")');
        $this->assertFalse($this->visible('#bin-list'), 'the bin is inside the collapsed sidebar');
        $this->assertSame('sidebar', (string) $this->page->locator('#btn-sidebar')->getAttribute('aria-controls'));
    }
}
