<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/** "+" create menu (docs/issues/create-menu.md, acceptance criteria 1-6). */
final class CreateMenuTest extends UiTestCase
{
    private const ITEMS = ['btn-new-note', 'btn-new-drawing', 'btn-new-feed', 'btn-new-folder'];

    private const ITEM_LABELS = [
        'btn-new-note' => 'New note',
        'btn-new-drawing' => 'New drawing',
        'btn-new-feed' => 'New feed',
        'btn-new-folder' => 'New folder',
    ];

    private function visibleJs(string $selector): bool
    {
        return (bool) $this->page->evaluate(
            '(sel) => { const e = document.querySelector(sel); if (!e) return false; const r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0 && getComputedStyle(e).visibility !== "hidden"; }',
            $selector,
        );
    }

    private function expanded(): string
    {
        return (string) $this->page->locator('#btn-new')->getAttribute('aria-expanded');
    }

    private function openMenu(): void
    {
        $this->page->click('#btn-new');
        $this->page->waitForFunction('document.getElementById("btn-new").getAttribute("aria-expanded") === "true"');
    }

    private function menuItemIds(): array
    {
        return $this->page->evaluate(
            '() => [...document.querySelectorAll("[role=menu] [role=menuitem]")].map((e) => e.id)'
        );
    }

    private function selectedNames(): array
    {
        return $this->page->evaluate("() => [...document.querySelectorAll('#tree .row.selected .label')].map(e => e.textContent)");
    }

    private function focusedId(): string
    {
        return (string) $this->page->evaluate('() => document.activeElement ? document.activeElement.id : ""');
    }

    public function testTriggerIsTheOnlyCreateButtonAndItemsStayHiddenUntilOpened(): void
    {
        $this->openApp();

        $this->assertSame(1, $this->page->locator('#toolbar-create #btn-new')->count());
        $this->assertSame('New', $this->page->locator('#btn-new')->getAttribute('aria-label'));
        $this->assertSame('New', $this->page->locator('#btn-new')->getAttribute('title'));
        $this->assertSame('false', $this->expanded());
        foreach (self::ITEMS as $id) {
            $this->assertFalse($this->visibleJs('#' . $id), "#$id must not be visible before the menu opens");
        }
    }

    public function testTriggerHasMenuAriaAttributes(): void
    {
        $this->openApp();

        $this->assertSame('menu', $this->page->locator('#btn-new')->getAttribute('aria-haspopup'));
        $controls = (string) $this->page->locator('#btn-new')->getAttribute('aria-controls');
        $this->assertNotSame('', $controls);
        $this->openMenu();
        $this->assertSame('true', $this->expanded());
        $this->assertSame(1, $this->page->locator('#' . $controls . '[role=menu]')->count());
    }

    public function testMenuListsTypesSeparatorAndFolderWithIconsAndLabels(): void
    {
        $this->openApp();
        $this->openMenu();

        $this->assertSame(self::ITEMS, $this->menuItemIds());
        $this->assertSame(
            1,
            $this->page->evaluate('() => document.querySelectorAll("[role=menu] [role=separator]").length'),
            'one separator'
        );
        $this->assertTrue(
            (bool) $this->page->evaluate(
                '() => { const s = document.querySelector("[role=menu] [role=separator]"); return s.previousElementSibling.id === "btn-new-feed" && s.nextElementSibling.id === "btn-new-folder"; }'
            ),
            'the separator sits between New feed and New folder'
        );
        foreach (self::ITEM_LABELS as $id => $label) {
            $item = $this->page->locator('#' . $id);
            $this->assertSame($label, trim((string) $item->innerText()), "$id label text");
            $this->assertSame(1, $item->locator('svg')->count(), "$id icon");
        }
    }

    public function testNewNoteItemCreatesNoteInSelectedFolder(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        $this->openApp();
        $this->row('F')->click();

        $this->clickCreate('note');

        $this->page->waitForSelector('#editor:not([hidden])');
        $this->assertSame($folder->id, Note::get(title: 'Untitled')->folderId);
    }

    public function testNewDrawingItemCreatesDrawingInFolderOfSelectedNote(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Existing', folder: $folder);
        $this->openApp();
        $this->row('F')->locator('.icon-chevron')->click();
        $this->row('Existing')->click();

        $this->clickCreate('drawing');

        $this->page->waitForFunction('document.getElementById("title").value === "Untitled"');
        $drawing = Note::get(title: 'Untitled');
        $this->assertSame('excalidraw', $drawing->type);
        $this->assertSame($folder->id, $drawing->folderId);
    }

    public function testNewFeedItemCreatesFeedAtRootWithoutSelection(): void
    {
        $this->openApp();

        $this->clickCreate('feed');

        $this->page->waitForSelector('#feed-text');
        $feed = Note::get(title: 'Untitled');
        $this->assertSame('feed', $feed->type);
        $this->assertNull($feed->folderId);
    }

    public function testNewFolderItemOpensInlineInputAndCreatesFolderAtRoot(): void
    {
        $this->openApp();

        $this->clickCreate('folder');
        $this->typeFolderName('Projects');

        $this->row('Projects')->waitFor();
        $this->assertSame([], $this->dialogTypes());
        $this->assertNull(Folder::get(name: 'Projects')->parentId);
    }

    public function testChoosingAnItemClosesTheMenu(): void
    {
        $this->openApp();
        $this->clickCreate('folder');
        $this->typeFolderName('Projects');

        $this->row('Projects')->waitFor();
        $this->assertSame('false', $this->expanded());
        $this->assertFalse($this->visibleJs('#btn-new-note'));
    }

    public function testOutsideClickClosesTheMenu(): void
    {
        $this->openApp();
        $this->openMenu();

        $this->page->click('#tree');

        $this->page->waitForFunction('document.getElementById("btn-new").getAttribute("aria-expanded") === "false"');
        $this->assertFalse($this->visibleJs('#btn-new-note'));
    }

    public function testEscapeClosesMenuAndFocusesTrigger(): void
    {
        $this->openApp();
        $this->openMenu();

        $this->page->keyboard()->press('Escape');

        $this->page->waitForFunction('document.getElementById("btn-new").getAttribute("aria-expanded") === "false"');
        $this->assertSame('btn-new', $this->focusedId());
    }

    public function testEscapeWithMenuOpenKeepsSelection(): void
    {
        Note::create(owner: $this->user, title: 'Keep');
        $this->openApp();
        $this->row('Keep')->click();
        $this->assertTrue($this->isSelected('Keep'));
        $this->openMenu();

        $this->page->keyboard()->press('Escape');

        $this->page->waitForFunction('document.getElementById("btn-new").getAttribute("aria-expanded") === "false"');
        $this->assertTrue($this->isSelected('Keep'), 'Escape only closes the menu');
    }

    public function testEscapeWithoutMenuStillClearsSelection(): void
    {
        Note::create(owner: $this->user, title: 'Keep');
        $this->openApp();
        $this->row('Keep')->click();

        $this->page->keyboard()->press('Escape');

        $this->page->waitForFunction('document.querySelectorAll("#tree .row.selected").length === 0');
        $this->assertSame([], $this->selectedNames());
    }

    public function testEnterOnTriggerOpensAndFocusesFirstItem(): void
    {
        $this->openApp();
        $this->page->evaluate('() => document.getElementById("btn-new").focus()');

        $this->page->keyboard()->press('Enter');

        $this->page->waitForFunction('document.getElementById("btn-new").getAttribute("aria-expanded") === "true"');
        $this->page->waitForFunction('document.activeElement && document.activeElement.id === "btn-new-note"');
        $this->assertSame('true', $this->page->locator('#btn-new')->getAttribute('aria-expanded'));
    }

    public function testArrowsHomeAndEndMoveBetweenItems(): void
    {
        $this->openApp();
        $this->page->evaluate('() => document.getElementById("btn-new").focus()');
        $this->page->keyboard()->press('Enter');
        $this->page->waitForFunction('document.activeElement && document.activeElement.id === "btn-new-note"');

        $this->page->keyboard()->press('ArrowDown');
        $this->assertSame('btn-new-drawing', $this->focusedId());
        $this->page->keyboard()->press('ArrowDown');
        $this->assertSame('btn-new-feed', $this->focusedId());
        $this->page->keyboard()->press('ArrowUp');
        $this->assertSame('btn-new-drawing', $this->focusedId());
        $this->page->keyboard()->press('End');
        $this->assertSame('btn-new-folder', $this->focusedId());
        $this->page->keyboard()->press('Home');
        $this->assertSame('btn-new-note', $this->focusedId());
    }

    public function testEnterOnItemCreatesDocument(): void
    {
        $this->openApp();
        $this->page->evaluate('() => document.getElementById("btn-new").focus()');
        $this->page->keyboard()->press('Enter');
        $this->page->waitForFunction('document.activeElement && document.activeElement.id === "btn-new-note"');

        $this->page->keyboard()->press('Enter');

        $this->page->waitForSelector('#editor:not([hidden])');
        $this->assertSame(1, Note::count());
        $this->assertSame('false', $this->expanded());
    }

    public function testTabClosesTheMenu(): void
    {
        $this->openApp();
        $this->page->evaluate('() => document.getElementById("btn-new").focus()');
        $this->page->keyboard()->press('Enter');
        $this->page->waitForFunction('document.activeElement && document.activeElement.id === "btn-new-note"');

        $this->page->keyboard()->press('Tab');

        $this->page->waitForFunction('document.getElementById("btn-new").getAttribute("aria-expanded") === "false"');
        $this->assertSame('false', $this->page->locator('#btn-new')->getAttribute('aria-expanded'));
    }

    public function testCompactMenuIsNotClippedAndItemsAreTallEnough(): void
    {
        // An open note adds the type slot, so the compact toolbar overflows and can be scrolled.
        Note::create(owner: $this->user, title: 'N', body: 'x');
        $this->openApp();
        $this->row('N')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        // The menu closes itself on a resize or a scroll, and the browser delivers those events a little later: wait
        // for them before opening the menu, or one can arrive after it is open and close it. The menu is opened with a
        // script click: a real click would first scroll the (scrolled away) "+" button into view, and that scroll event
        // would arrive after the menu is open.
        $this->page->evaluate('() => { window.__delivered = { resize: false, scroll: false };'
            . ' window.addEventListener("resize", () => { window.__delivered.resize = true; }, { once: true });'
            . ' document.getElementById("toolbar").addEventListener("scroll", () => { window.__delivered.scroll = true; }, { once: true }); }');
        $this->page->page->setViewportSize(360, 800);
        $this->page->evaluate('() => document.getElementById("toolbar").scrollLeft = 100000');
        $this->page->waitForFunction('window.__delivered.resize && window.__delivered.scroll');
        $this->page->waitForTimeout(150);
        $this->page->evaluate('() => document.getElementById("btn-new").click()');
        $this->page->waitForFunction('document.getElementById("btn-new").getAttribute("aria-expanded") === "true"');

        $this->assertTrue(
            (bool) $this->page->evaluate('() => { const t = document.getElementById("toolbar"); return t.scrollWidth > t.clientWidth; }'),
            'precondition: the toolbar must be scrollable'
        );
        $report = $this->page->evaluate(<<<'JS'
        () => {
          const menu = document.querySelector('[role=menu]');
          const mr = menu.getBoundingClientRect();
          const problems = [];
          if (mr.left < 0 || mr.right > window.innerWidth || mr.top < 0 || mr.bottom > window.innerHeight) {
            problems.push('menu outside viewport');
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
