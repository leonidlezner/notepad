<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/** Tree row context menu (docs/issues/tree-context-menu.md, acceptance criteria 1-8). */
final class TreeContextMenuTest extends SelectionUiTestCase
{
    /** Shows whether #ctx-menu is rendered and visible. */
    private const IS_OPEN_JS = '() => { const m = document.getElementById("ctx-menu"); if (!m) return false; const s = getComputedStyle(m); const r = m.getBoundingClientRect(); return !m.hidden && s.display !== "none" && s.visibility !== "hidden" && r.width > 0 && r.height > 0; }';

    private function menuOpen(): bool
    {
        return (bool) $this->page->evaluate('(' . self::IS_OPEN_JS . ')()');
    }

    private function waitForMenuOpen(): void
    {
        $this->page->waitForFunction('(' . self::IS_OPEN_JS . ')()');
    }

    private function waitForMenuClosed(): void
    {
        $this->page->waitForFunction('!(' . self::IS_OPEN_JS . ')()');
    }

    /** @return list<string> */
    private function menuItemIds(): array
    {
        return $this->page->evaluate('() => [...document.querySelectorAll("#ctx-menu[role=menu] [role=menuitem]")].map((e) => e.id)');
    }

    private function focusedId(): string
    {
        return (string) $this->page->evaluate('() => document.activeElement ? document.activeElement.id : ""');
    }

    /** Label of the tree row that holds the focus, or null. */
    private function focusedRowLabel(): ?string
    {
        return $this->page->evaluate(
            '() => { const r = document.activeElement && document.activeElement.closest("#tree .row"); return r ? r.querySelector(".label").textContent : null; }'
        );
    }

    private function rightClick(string $text): void
    {
        $this->row($text)->click(['button' => 'right']);
        $this->waitForMenuOpen();
    }

    private function menuRect(): array
    {
        return $this->page->evaluate('() => { const r = document.getElementById("ctx-menu").getBoundingClientRect(); return { left: r.left, top: r.top, right: r.right, bottom: r.bottom }; }');
    }

    /** Opens the menu for the selected row with the keyboard; Shift+F10 by default. */
    private function openByKeyboard(string $key = 'Shift+F10'): void
    {
        $this->page->keyboard()->press($key);
        $this->waitForMenuOpen();
    }

    public function testRightClickFolderOpensMenuWithRenameAndDeleteAtPointer(): void
    {
        Folder::create(owner: $this->user, name: 'F');
        $this->openApp();
        $this->page->evaluate('() => { window.__ctxPrevented = null; window.addEventListener("contextmenu", (e) => { window.__ctxPrevented = e.defaultPrevented; }); }');
        $box = $this->row('F')->boundingBox();

        $this->rightClick('F');

        $this->assertSame(['ctx-rename', 'ctx-delete'], $this->menuItemIds());
        $this->assertTrue($this->isSelected('F'), 'the right-clicked folder is selected');
        $this->assertTrue((bool) $this->page->evaluate('() => window.__ctxPrevented'), 'the native menu is suppressed');
        foreach (['ctx-rename' => 'Rename', 'ctx-delete' => 'Delete'] as $id => $label) {
            $item = $this->page->locator('#' . $id);
            $this->assertSame($label, trim((string) $item->innerText()), "$id label text");
            $this->assertSame(1, $item->locator('svg')->count(), "$id icon");
        }
        $rect = $this->menuRect();
        [$x, $y] = $this->center($box);
        $this->assertEqualsWithDelta($x, $rect['left'], 2, 'menu opens at the pointer (x)');
        $this->assertEqualsWithDelta($y, $rect['top'], 2, 'menu opens at the pointer (y)');
    }

    public function testRightClickNoteDrawingAndFeedOffersOnlyDelete(): void
    {
        Note::create(owner: $this->user, title: 'Note');
        Note::create(owner: $this->user, title: 'Drawing', type: 'excalidraw');
        Note::create(owner: $this->user, title: 'Feed', type: 'feed', body: '{"type":"feed","version":1,"entries":[]}');
        $this->openApp();

        foreach (['Note', 'Drawing', 'Feed'] as $text) {
            $this->rightClick($text);
            $this->assertSame(['ctx-delete'], $this->menuItemIds(), "$text row offers only Delete");
            $this->page->keyboard()->press('Escape');
            $this->waitForMenuClosed();
        }
    }

    public function testRightClickUnselectedRowReplacesSelection(): void
    {
        Note::create(owner: $this->user, title: 'A');
        Note::create(owner: $this->user, title: 'B');
        $this->openApp();
        $this->row('A')->click();

        $this->rightClick('B');

        $this->assertSame(['B'], $this->selectedNames());
        $this->assertSame(['ctx-delete'], $this->menuItemIds());
    }

    public function testRightClickSelectedRowInMultiSelectionKeepsSelection(): void
    {
        Note::create(owner: $this->user, title: 'A');
        Note::create(owner: $this->user, title: 'B');
        Note::create(owner: $this->user, title: 'C');
        $this->openApp();
        $this->row('A')->click();
        $this->ctrlClick('B');

        $this->rightClick('A');

        $this->assertSame(['A', 'B'], $this->sortedSelectedNames());
        $this->assertSame(['ctx-delete'], $this->menuItemIds());
    }

    public function testRightClickFolderInsideMultiSelectionOffersOnlyDelete(): void
    {
        Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'N');
        $this->openApp();
        $this->row('F')->click();
        $this->ctrlClick('N');

        $this->rightClick('F');

        $this->assertSame(['F', 'N'], $this->sortedSelectedNames());
        $this->assertSame(['ctx-delete'], $this->menuItemIds(), 'Rename is single-folder only');
    }

    public function testRenameFromMenuRunsTheToolbarRename(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Old');
        $this->openApp();
        $this->promptAnswer = 'Renamed';
        $this->rightClick('Old');

        $this->page->click('#ctx-rename');

        $this->row('Renamed')->waitFor();
        $this->assertSame(['prompt'], $this->dialogTypes());
        $folder->refreshFromDb();
        $this->assertSame('Renamed', $folder->name);
        $this->waitForMenuClosed();
    }

    public function testDeleteFromMenuConfirmsAndDeletesWholeSelection(): void
    {
        Note::create(owner: $this->user, title: 'A');
        Note::create(owner: $this->user, title: 'B');
        $this->openApp();
        $this->row('A')->click();
        $this->ctrlClick('B');
        $this->rightClick('A');

        $this->page->click('#ctx-delete');

        $this->waitForDialog('confirm');
        $this->page->waitForFunction('document.querySelectorAll("#tree .row").length === 0');
        $this->assertSame(['confirm'], $this->dialogTypes());
        $this->assertSame(2, (int) Db::pdo()->query('SELECT COUNT(*) FROM notes WHERE deleted_at IS NOT NULL')->fetchColumn());
        $this->waitForMenuClosed();
    }

    public function testDeleteFromMenuCancelledKeepsNotes(): void
    {
        Note::create(owner: $this->user, title: 'A');
        $this->openApp();
        $this->dialogAccept = false;
        $this->rightClick('A');

        $this->page->click('#ctx-delete');

        $this->waitForDialog('confirm');
        $this->waitForMenuClosed();
        $this->assertSame(0, (int) Db::pdo()->query('SELECT COUNT(*) FROM notes WHERE deleted_at IS NOT NULL')->fetchColumn());
        $this->assertSame(1, $this->row('A')->count());
    }

    public function testRightClickOnEmptyTreeSpaceOpensNoMenu(): void
    {
        Note::create(owner: $this->user, title: 'A');
        $this->openApp();
        $tree = $this->page->locator('#tree');
        $box = $tree->boundingBox();

        $tree->click(['button' => 'right', 'position' => ['x' => 10, 'y' => $box['height'] - 10]]);

        $this->assertFalse($this->menuOpen());
        $this->assertSame([], $this->selectedNames());
    }

    public function testEscapeClosesMenuFocusesRowAndKeepsSelection(): void
    {
        Note::create(owner: $this->user, title: 'A');
        Note::create(owner: $this->user, title: 'B');
        $this->openApp();
        $this->row('A')->click();
        $this->ctrlClick('B');
        $this->rightClick('A');

        $this->page->keyboard()->press('Escape');

        $this->waitForMenuClosed();
        $this->assertSame('A', $this->focusedRowLabel());
        $this->assertSame(['A', 'B'], $this->sortedSelectedNames());
    }

    public function testOutsideClickClosesMenu(): void
    {
        Note::create(owner: $this->user, title: 'A');
        $this->openApp();
        $this->rightClick('A');

        $this->page->mouse()->click(1270, 710);

        $this->waitForMenuClosed();
        $this->assertFalse($this->menuOpen());
    }

    public function testTabClosesMenu(): void
    {
        Note::create(owner: $this->user, title: 'A');
        $this->openApp();
        $this->rightClick('A');

        $this->page->keyboard()->press('Tab');

        $this->waitForMenuClosed();
        $this->assertFalse($this->menuOpen());
    }

    public function testScrollClosesMenu(): void
    {
        for ($i = 1; $i <= 40; $i++) {
            Note::create(owner: $this->user, title: sprintf('N%02d', $i));
        }
        $this->openApp();
        $this->rightClick('N01');

        $this->page->mouse()->wheel(0, 300);

        $this->waitForMenuClosed();
        $this->assertFalse($this->menuOpen());
    }

    public function testResizeClosesMenu(): void
    {
        Note::create(owner: $this->user, title: 'A');
        $this->openApp();
        $this->rightClick('A');

        $this->page->page->setViewportSize(900, 700);

        $this->waitForMenuClosed();
        $this->assertFalse($this->menuOpen());
    }

    public function testShiftF10OnSelectedRowOpensMenuBelowRowWithFirstEntryFocused(): void
    {
        Folder::create(owner: $this->user, name: 'F');
        $this->openApp();
        $this->row('F')->click();
        $rowBox = $this->row('F')->boundingBox();

        $this->openByKeyboard('Shift+F10');

        $this->assertSame(['ctx-rename', 'ctx-delete'], $this->menuItemIds());
        $this->assertSame('ctx-rename', $this->focusedId());
        $this->assertGreaterThanOrEqual($rowBox['y'] + $rowBox['height'] - 1, $this->menuRect()['top'], 'menu opens below the row');
        $this->assertTrue($this->isSelected('F'));
    }

    public function testContextMenuKeyOpensMenuWithFirstEntryFocused(): void
    {
        Folder::create(owner: $this->user, name: 'F');
        $this->openApp();
        $this->row('F')->click();

        $this->openByKeyboard('ContextMenu');

        $this->assertSame('ctx-rename', $this->focusedId());
    }

    public function testKeyboardWithEmptySelectionOpensNothing(): void
    {
        Note::create(owner: $this->user, title: 'A');
        $this->openApp();

        $this->page->keyboard()->press('Shift+F10');

        $this->page->waitForTimeout(200);
        $this->assertFalse($this->menuOpen());
    }

    public function testArrowsHomeEndAndEnterOperateTheMenu(): void
    {
        Folder::create(owner: $this->user, name: 'F');
        $this->openApp();
        $this->row('F')->click();
        $this->promptAnswer = 'Renamed';
        $this->openByKeyboard();

        $this->page->keyboard()->press('ArrowDown');
        $this->assertSame('ctx-delete', $this->focusedId());
        $this->page->keyboard()->press('ArrowUp');
        $this->assertSame('ctx-rename', $this->focusedId());
        $this->page->keyboard()->press('End');
        $this->assertSame('ctx-delete', $this->focusedId());
        $this->page->keyboard()->press('Home');
        $this->assertSame('ctx-rename', $this->focusedId());

        $this->page->keyboard()->press('Enter');

        $this->row('Renamed')->waitFor();
        $this->assertSame(['prompt'], $this->dialogTypes());
        $this->waitForMenuClosed();
    }

    public function testMenuStaysInsideViewportNearEdgesAndIsTallEnoughAtNarrowWidth(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            Folder::create(owner: $this->user, name: sprintf('F%02d', $i));
        }
        $this->page->page->setViewportSize(600, 500);
        $this->openApp();
        // Below 768px the tree lives in the sidebar overlay, so open it first.
        if ($this->page->locator('#btn-sidebar')->getAttribute('aria-expanded') !== 'true') {
            $this->page->click('#btn-sidebar');
        }
        $this->page->waitForFunction('document.getElementById("btn-sidebar").getAttribute("aria-expanded") === "true"');
        $this->page->evaluate('() => { const t = document.getElementById("tree"); t.scrollTop = t.scrollHeight; }');
        $last = $this->page->locator('#tree .row')->last();
        $last->waitFor();
        $box = $last->boundingBox();

        // Right-click at the row's right edge, near the bottom of the window.
        $last->click(['button' => 'right', 'position' => ['x' => $box['width'] - 2, 'y' => $box['height'] / 2]]);
        $this->waitForMenuOpen();

        $report = $this->page->evaluate(<<<'JS'
        () => {
          const menu = document.getElementById('ctx-menu');
          const mr = menu.getBoundingClientRect();
          const problems = [];
          if (mr.left < 0 || mr.right > window.innerWidth || mr.top < 0 || mr.bottom > window.innerHeight) {
            problems.push('menu outside viewport: ' + JSON.stringify(mr));
          }
          for (const item of menu.querySelectorAll('[role=menuitem]')) {
            const r = item.getBoundingClientRect();
            if (r.height < 40) problems.push(item.id + ' is ' + r.height + 'px high');
            const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
            if (!hit || !menu.contains(hit)) problems.push(item.id + ' is covered');
          }
          return problems;
        }
        JS);
        $this->assertSame([], $report);
    }
}
