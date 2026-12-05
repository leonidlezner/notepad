<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * Visual indent guides in the tree (VS Code style, CSS only): 16px per level, one 1px guide per
 * ancestor level drawn as a background image on the row, notes indented with a chevron-width spacer,
 * selected and drop-target rows without guides, and bin rows without guides or extra indent.
 *
 * Tree: Alpha > Bravo > Charlie > Note-C (depth 3), Note-A in Alpha (depth 1), Note-B in Bravo
 * (depth 2), Note-Root at the top, Delta > Note-D (sibling folder at depth 0).
 */
final class TreeIndentGuidesUiTest extends BinUiTestCase
{
    /** Metrics of the row whose label is the argument; null when the row is not rendered. */
    private const METRICS_JS = <<<'JS'
    (label) => {
      const row = [...document.querySelectorAll('#tree .row')].find((r) => r.querySelector('.label')?.textContent === label);
      if (!row) return null;
      const box = row.getBoundingClientRect();
      const cs = getComputedStyle(row);
      const chevron = row.querySelector(':scope > .icon-chevron');
      const icon = row.querySelector(':scope > .icon-folder, :scope > .icon-folder-open, :scope > .icon-note');
      const spacer = row.querySelector(':scope > .chevron-spacer');
      const cbox = chevron ? chevron.getBoundingClientRect() : null;
      return {
        depth: Number(row.style.getPropertyValue('--depth')),
        selected: row.classList.contains('selected'),
        dropTarget: row.classList.contains('drop-target'),
        paddingLeft: parseFloat(cs.paddingLeft),
        backgroundImage: cs.backgroundImage,
        backgroundSize: cs.backgroundSize,
        backgroundPositionX: cs.backgroundPositionX,
        height: box.height,
        chevronCenter: cbox ? cbox.left + cbox.width / 2 - box.left : null,
        iconLeft: icon.getBoundingClientRect().left - box.left,
        spacer: spacer ? {
          first: row.firstElementChild === spacer,
          width: spacer.getBoundingClientRect().width,
          ariaHidden: spacer.getAttribute('aria-hidden'),
        } : null,
      };
    }
    JS;

    private function metrics(string $label): array
    {
        $metrics = $this->page->evaluate(self::METRICS_JS, $label);
        $this->assertIsArray($metrics, "row '$label' must be rendered");
        return $metrics;
    }

    private static function guideWidth(string $backgroundSize): float
    {
        return (float) explode(' ', trim($backgroundSize))[0];
    }

    private function hasGuides(array $m): bool
    {
        return str_contains($m['backgroundImage'], 'linear-gradient');
    }

    private function expandFolder(string $name): void
    {
        $this->row($name)->locator('.icon-chevron')->click();
    }

    private function seedTree(): void
    {
        $alpha = Folder::create(owner: $this->user, name: 'Alpha');
        $bravo = Folder::create(owner: $this->user, name: 'Bravo', parent: $alpha);
        $charlie = Folder::create(owner: $this->user, name: 'Charlie', parent: $bravo);
        $delta = Folder::create(owner: $this->user, name: 'Delta');
        Note::create(owner: $this->user, title: 'Note-C', folder: $charlie);
        Note::create(owner: $this->user, title: 'Note-B', folder: $bravo);
        Note::create(owner: $this->user, title: 'Note-A', folder: $alpha);
        Note::create(owner: $this->user, title: 'Note-D', folder: $delta);
        Note::create(owner: $this->user, title: 'Note-Root');
    }

    /** Builds the fixture tree and expands every folder so all rows are rendered. */
    private function buildAndExpand(): void
    {
        $this->seedTree();
        $this->openApp();
        $this->expandAll();
    }

    private function expandAll(): void
    {
        $this->expandFolder('Alpha');
        $this->row('Bravo')->waitFor();
        $this->expandFolder('Bravo');
        $this->row('Charlie')->waitFor();
        $this->expandFolder('Charlie');
        $this->row('Note-C')->waitFor();
        $this->expandFolder('Delta');
        $this->row('Note-D')->waitFor();
    }

    public function testRowIndentIsSixteenPixelsPerLevel(): void
    {
        $this->buildAndExpand();
        foreach (['Alpha', 'Bravo', 'Charlie', 'Note-C', 'Note-B', 'Note-A', 'Delta', 'Note-D', 'Note-Root'] as $label) {
            $m = $this->metrics($label);
            $this->assertEqualsWithDelta(8.0 + 16.0 * $m['depth'], $m['paddingLeft'], 0.5, "padding-left of '$label' at depth {$m['depth']}");
        }
    }

    public function testGuidesOnePerAncestorLevelAndNoneAtTopLevel(): void
    {
        $this->buildAndExpand();
        foreach (['Bravo' => 1, 'Note-A' => 1, 'Note-D' => 1, 'Charlie' => 2, 'Note-B' => 2, 'Note-C' => 3] as $label => $depth) {
            $m = $this->metrics($label);
            $this->assertSame($depth, $m['depth'], "depth of '$label'");
            $this->assertTrue($this->hasGuides($m), "'$label' must draw guides (background-image linear-gradient), got {$m['backgroundImage']}");
            $this->assertSame(16.0 * $depth, self::guideWidth($m['backgroundSize']), "guide width of '$label' is depth * 16px");
            $this->assertSame(16.0, (float) $m['backgroundPositionX'], "guide x offset of '$label' is 16px");
        }
        foreach (['Alpha', 'Delta', 'Note-Root'] as $label) {
            $m = $this->metrics($label);
            $this->assertSame(0, $m['depth']);
            $this->assertTrue(
                $m['backgroundImage'] === 'none' || self::guideWidth($m['backgroundSize']) === 0.0,
                "top-level '$label' must draw no guides"
            );
        }
    }

    public function testChevronCentreSitsOnItsLevelGuide(): void
    {
        $this->buildAndExpand();
        foreach (['Alpha' => 0, 'Bravo' => 1, 'Charlie' => 2] as $label => $depth) {
            $m = $this->metrics($label);
            $this->assertEqualsWithDelta(16.0 + 16.0 * $depth, $m['chevronCenter'], 1.0, "chevron centre of folder '$label' at depth $depth");
        }
    }

    public function testNoteIconAlignsWithFolderIconAtSameDepth(): void
    {
        $this->buildAndExpand();
        $bravoIcon = $this->metrics('Bravo')['iconLeft'];
        $charlieIcon = $this->metrics('Charlie')['iconLeft'];
        $this->assertEqualsWithDelta($bravoIcon, $this->metrics('Note-A')['iconLeft'], 1.0, 'note at depth 1 aligns with folder icon at depth 1');
        $this->assertEqualsWithDelta($charlieIcon, $this->metrics('Note-B')['iconLeft'], 1.0, 'note at depth 2 aligns with folder icon at depth 2');
        $this->assertEqualsWithDelta(8.0 + 16.0 * 3 + 16.0 + 4.0, $this->metrics('Note-C')['iconLeft'], 1.0, 'note at depth 3: padding, chevron spacer and gap');
    }

    public function testNoteRowStartsWithAHiddenChevronSpacer(): void
    {
        $this->buildAndExpand();
        foreach (['Note-A', 'Note-B', 'Note-C', 'Note-D', 'Note-Root'] as $label) {
            $spacer = $this->metrics($label)['spacer'];
            $this->assertNotNull($spacer, "note '$label' needs span.chevron-spacer");
            $this->assertTrue($spacer['first'], "chevron-spacer of '$label' is the first child");
            $this->assertEqualsWithDelta(16.0, $spacer['width'], 1.0, "chevron-spacer of '$label' is chevron wide");
            $this->assertSame('true', $spacer['ariaHidden'], "chevron-spacer of '$label' is aria-hidden");
        }
    }

    public function testSelectedRowHasNoGuidesWhileOthersKeepThem(): void
    {
        $this->buildAndExpand();
        $this->row('Note-B')->click();
        $this->page->waitForFunction('document.querySelector("#tree .row.selected .label")?.textContent === "Note-B"');

        $selected = $this->metrics('Note-B');
        $this->assertTrue($selected['selected']);
        $this->assertSame('none', $selected['backgroundImage'], 'a selected row has no guides so the blue background sits over the lines');

        $other = $this->metrics('Charlie');
        $this->assertTrue($this->hasGuides($other), 'an unselected row at depth 2 keeps its guides');
    }

    public function testHoverKeepsGuides(): void
    {
        $this->buildAndExpand();
        $this->row('Note-B')->hover();
        $m = $this->metrics('Note-B');
        $this->assertTrue($this->hasGuides($m), 'hovering a row keeps its guides');
        $this->assertSame(32.0, self::guideWidth($m['backgroundSize']));
    }

    public function testDropTargetHasNoGuidesWhileOthersKeepThem(): void
    {
        $this->buildAndExpand();
        [$x, $y] = $this->center($this->row('Note-Root')->boundingBox());
        $this->page->mouse()->move($x, $y);
        $this->page->mouse()->down();
        [$tx, $ty] = $this->center($this->row('Charlie')->boundingBox());
        $this->page->mouse()->move($tx, $ty, ['steps' => 10]);
        // A last small move makes Chromium fire the dragover on the nested row (without it the target is not marked).
        $this->page->mouse()->move($tx + 2, $ty + 2, ['steps' => 5]);
        try {
            $this->page->waitForSelector('#tree .row.drop-target', ['timeout' => 2000]);
            $target = $this->metrics('Charlie');
            $this->assertTrue($target['dropTarget']);
            $this->assertSame('none', $target['backgroundImage'], 'a drop target has no guides so the drop highlight is not crossed by lines');
            $this->assertTrue($this->hasGuides($this->metrics('Note-C')), 'rows that are not drop targets keep their guides');
        } finally {
            $this->page->mouse()->up();
        }
    }

    public function testBinRowsHaveNoGuidesAndNoExtraIndent(): void
    {
        Note::create(owner: $this->user, title: 'Gone', deletedAt: self::T_NEW);
        $this->openApp();
        $this->binRow('Gone')->waitFor();

        $style = $this->page->evaluate(
            '() => { const r = document.querySelector("#bin-list .bin-row"); const cs = getComputedStyle(r);'
            . ' return { backgroundImage: cs.backgroundImage, paddingLeft: parseFloat(cs.paddingLeft) }; }'
        );
        $this->assertSame('none', $style['backgroundImage'], 'bin rows draw no guides');
        $this->assertEqualsWithDelta(8.0, $style['paddingLeft'], 0.5, 'bin rows keep the 8px padding without a level indent');
    }

    public function testCompactLayoutKeepsGuidesAndRowsAtLeast40px(): void
    {
        $this->page->page->setViewportSize(600, 800);
        $this->seedTree();
        $this->openApp();
        $this->page->click('#btn-sidebar');
        $this->page->waitForFunction('document.getElementById("sidebar").getClientRects().length > 0');
        $this->expandAll();

        foreach (['Bravo' => 1, 'Note-A' => 1, 'Charlie' => 2, 'Note-B' => 2, 'Note-C' => 3] as $label => $depth) {
            $m = $this->metrics($label);
            $this->assertTrue($this->hasGuides($m), "'$label' keeps its guides in the compact layout");
            $this->assertSame(16.0 * $depth, self::guideWidth($m['backgroundSize']), "guide width of '$label' in the compact layout");
            $this->assertSame(16.0, (float) $m['backgroundPositionX'], "guide x offset of '$label' in the compact layout");
            $this->assertGreaterThanOrEqual(40.0, $m['height'], "row '$label' is at least 40px high in the compact layout");
        }
    }
}
