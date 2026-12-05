<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * Collapsible sidebar and compact layout (docs/issues/mobile-collapsible-sidebar.md).
 *
 * Assumed selectors: #btn-sidebar (toggle, first toolbar button, aria-controls="sidebar", aria-expanded),
 * #sidebar (aside around #tree and the bin; inert when collapsed), #sidebar-backdrop (overlay backdrop, compact only).
 * Storage: "notebook:<userId>:sidebar" (value not asserted, only presence and changes).
 * Breakpoint: 768px window width, compact below.
 */
final class SidebarToggleUiTest extends UiTestCase
{
    /** True when the element is rendered with a non-empty box. */
    private const VISIBLE_JS = <<<'JS'
    (sel) => {
      const el = document.querySelector(sel);
      if (!el) return false;
      const r = el.getBoundingClientRect();
      return el.getClientRects().length > 0 && r.width > 0 && r.height > 0;
    }
    JS;

    private const SIDEBAR_INERT = '(() => { const t = document.getElementById("sidebar"); return !!t && t.hasAttribute("inert"); })()';

    private function sidebarKey(): string
    {
        return sprintf('notebook:%d:sidebar', $this->user->id);
    }

    private function viewModeKey(): string
    {
        return sprintf('notebook:%d:view-mode', $this->user->id);
    }

    private function storedValue(string $key): ?string
    {
        return $this->page->evaluate('(k) => localStorage.getItem(k)', $key);
    }

    private function setWidth(int $width): void
    {
        $this->page->page->setViewportSize($width, 800);
    }

    private function visible(string $selector): bool
    {
        return (bool) $this->page->evaluate(self::VISIBLE_JS, $selector);
    }

    private function toggle(): \Playwright\Locator\LocatorInterface
    {
        return $this->page->locator('#btn-sidebar');
    }

    private function expanded(): string
    {
        return (string) $this->toggle()->getAttribute('aria-expanded');
    }

    private function assertSidebarOpen(string $context): void
    {
        $this->assertTrue($this->visible('#sidebar'), "$context: #sidebar must be visible");
        $this->assertFalse((bool) $this->page->evaluate(self::SIDEBAR_INERT), "$context: #sidebar must not be inert");
        $this->assertSame('true', $this->expanded(), "$context: aria-expanded");
    }

    private function assertSidebarClosed(string $context): void
    {
        $this->assertFalse($this->visible('#sidebar'), "$context: #sidebar must not be visible");
        $this->assertTrue((bool) $this->page->evaluate(self::SIDEBAR_INERT), "$context: #sidebar must be inert");
        $this->assertSame('false', $this->expanded(), "$context: aria-expanded");
    }

    private function openNote(string $title): void
    {
        if ((bool) $this->page->evaluate(self::SIDEBAR_INERT)) {
            $this->toggle()->click();
            $this->page->waitForFunction('document.getElementById("sidebar").getClientRects().length > 0');
        }
        $this->row($title)->click();
        $this->page->waitForFunction('document.getElementById("title").value === ' . json_encode($title));
        $this->page->waitForFunction('!!document.querySelector("#editor-host .cm-line")');
    }

    private function reloadApp(): void
    {
        $this->page->reload();
        $this->page->waitForSelector('#tree .row, #tree .empty-tree', ['state' => 'attached']);
    }

    private function openAppAt(int $width): void
    {
        $this->setWidth($width);
        $this->openApp();
    }

    /** Compact layout with a note open and the overlay opened through the toggle. */
    private function openOverlayWithNote(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'Body text');
        $this->openAppAt(600);
        $this->openNote('Alpha');
        $this->toggle()->click();
        $this->page->waitForFunction('document.getElementById("sidebar").getClientRects().length > 0');
    }

    private function sidebarClosesSoon(): void
    {
        $this->page->waitForFunction('document.getElementById("sidebar").hasAttribute("inert")', null, 2000);
    }

    private function editorHostWidth(): float
    {
        return (float) $this->page->evaluate('() => document.getElementById("editor-host").getBoundingClientRect().width');
    }

    public function testToggleIsFirstToolbarButtonWithAriaAttributes(): void
    {
        $this->openAppAt(1280);
        $first = $this->page->evaluate('() => document.querySelector("#toolbar button")?.id ?? ""');
        $this->assertSame('btn-sidebar', $first, 'toggle must be the first toolbar button');
        $this->assertSame('sidebar', (string) $this->toggle()->getAttribute('aria-controls'));
        $this->assertSame('true', $this->expanded(), 'default is open at wide width');
        $this->assertNotSame('', (string) $this->toggle()->getAttribute('aria-label'));
    }

    public function testWideToggleHidesAndShowsSidebarAndWidensContent(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'x');
        $this->openAppAt(1280);
        $this->openNote('Alpha');
        $openWidth = $this->editorHostWidth();

        $this->toggle()->click();
        $this->page->waitForFunction('document.getElementById("sidebar").hasAttribute("inert")');
        $this->assertSidebarClosed('after first click');
        $this->assertGreaterThan($openWidth, $this->editorHostWidth(), 'content must widen when the sidebar is hidden');
        $this->assertFalse($this->visible('#sidebar-backdrop'), 'no overlay at wide width');

        $this->toggle()->click();
        $this->page->waitForFunction('!document.getElementById("sidebar").hasAttribute("inert")');
        $this->assertSidebarOpen('after second click');
        $this->assertEqualsWithDelta($openWidth, $this->editorHostWidth(), 1.0, 'content returns to its width');
    }

    public function testWideCollapsedStateSurvivesReloadAndIsStoredPerUser(): void
    {
        $this->openAppAt(1280);
        $this->assertNull($this->storedValue($this->sidebarKey()), 'nothing stored before the user toggles');

        $this->toggle()->click();
        $this->page->waitForFunction('document.getElementById("sidebar").hasAttribute("inert")');
        $stored = $this->storedValue($this->sidebarKey());
        $this->assertNotNull($stored, 'toggle must persist under notebook:<userId>:sidebar');

        $this->reloadApp();
        $this->assertSidebarClosed('after reload at wide width');
        $this->assertSame($stored, $this->storedValue($this->sidebarKey()), 'stored value unchanged by reload');
    }

    public function testCorruptStoredSidebarValueMeansOpen(): void
    {
        $this->openAppAt(1280);
        $this->page->evaluate('(a) => localStorage.setItem(a[0], a[1])', [$this->sidebarKey(), '<<corrupt>>']);
        $this->reloadApp();
        $this->assertSidebarOpen('corrupt stored value at wide width');
    }

    public function testBreakpointIsAt768PixelWidth(): void
    {
        $this->openAppAt(767);
        $this->assertSidebarClosed('767px is compact');

        $this->setWidth(768);
        $this->page->waitForFunction('document.getElementById("sidebar").getClientRects().length > 0');
        $this->assertSidebarOpen('768px is wide and default is open');
    }

    public function testCompactSidebarCollapsedAfterLoadAndNotPersisted(): void
    {
        $this->openAppAt(1280);
        $this->page->evaluate('(a) => localStorage.setItem(a[0], a[1])', [$this->sidebarKey(), '<<open-marker>>']);
        $before = $this->storedValue($this->sidebarKey());
        $this->setWidth(600);
        $this->reloadApp();
        $this->assertSidebarClosed('compact load');
        $this->assertSame($before, $this->storedValue($this->sidebarKey()), 'compact layout must not persist state');
    }

    public function testCompactToggleOpensOverlayWithBackdropAndEditorDoesNotMove(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'Body text');
        $this->openAppAt(600);
        $this->openNote('Alpha');
        $editorBefore = $this->page->evaluate('() => document.getElementById("editor-host").getBoundingClientRect().toJSON()');
        $this->toggle()->click();
        $this->page->waitForFunction('document.getElementById("sidebar").getClientRects().length > 0');
        $this->assertSidebarOpen('overlay open');
        $this->assertTrue($this->visible('#sidebar-backdrop'), 'overlay must have a backdrop');
        $this->assertSame($editorBefore, $this->page->evaluate('() => document.getElementById("editor-host").getBoundingClientRect().toJSON()'), 'editor must not move');
    }

    public function testCompactOverlayClosesOnBackdropClick(): void
    {
        $this->openOverlayWithNote();
        $box = $this->page->evaluate('() => document.getElementById("sidebar-backdrop").getBoundingClientRect().toJSON()');
        $this->page->mouse()->click($box['x'] + $box['width'] - 10, $box['y'] + $box['height'] / 2);
        $this->sidebarClosesSoon();
        $this->assertSidebarClosed('after backdrop click');
    }

    public function testCompactOverlayClosesOnEscape(): void
    {
        $this->openOverlayWithNote();
        $this->page->keyboard()->down('Escape');
        $this->sidebarClosesSoon();
        $this->assertSidebarClosed('after Escape');
    }

    public function testCompactOverlayClosesOnToggle(): void
    {
        $this->openOverlayWithNote();
        $this->toggle()->click();
        $this->sidebarClosesSoon();
        $this->assertSidebarClosed('after toggle click');
    }

    public function testCompactOverlayClosesWhenNoteIsClicked(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        Note::create(owner: $this->user, title: 'Beta', body: 'b');
        $this->openAppAt(600);
        $this->toggle()->click();
        $this->row('Beta')->click();
        $this->sidebarClosesSoon();
        $this->assertSidebarClosed('after note click');
        $this->page->waitForFunction('document.getElementById("title").value === "Beta"');
        $this->assertSame('Beta', $this->page->inputValue('#title'));
    }

    public function testCompactOverlayClosesWhenNewNoteIsCreated(): void
    {
        $this->openAppAt(600);
        $this->toggle()->click();
        $this->page->click('#btn-new-note');
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->sidebarClosesSoon();
        $this->assertSidebarClosed('after new note');
    }

    public function testCompactOverlayStaysOpenForFolderClick(): void
    {
        Folder::create(owner: $this->user, name: 'Projects');
        $this->openAppAt(600);
        $this->toggle()->click();
        $this->row('Projects')->click();
        $this->page->waitForTimeout(200);
        $this->assertSidebarOpen('after folder click');
    }

    public function testCompactOverlayStaysOpenForExpandAndCollapse(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Projects');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openAppAt(600);
        $this->toggle()->click();
        $this->row('Projects')->locator('.icon-chevron')->click();
        $this->row('Inside')->waitFor();
        $this->assertSidebarOpen('after expand');
        $this->row('Projects')->locator('.icon-chevron')->click();
        $this->page->waitForTimeout(200);
        $this->assertSidebarOpen('after collapse');
    }

    public function testCompactOverlayStaysOpenForCreateFolder(): void
    {
        $this->openAppAt(600);
        $this->toggle()->click();
        $this->promptAnswer = 'Fresh';
        $this->page->click('#btn-new-folder');
        $this->row('Fresh')->waitFor();
        $this->assertSidebarOpen('after create folder');
    }

    public function testCompactOverlayStaysOpenForRename(): void
    {
        Folder::create(owner: $this->user, name: 'Old');
        $this->openAppAt(600);
        $this->toggle()->click();
        $this->row('Old')->click();
        $this->promptAnswer = 'Renamed';
        $this->page->click('#btn-rename');
        $this->row('Renamed')->waitFor();
        $this->assertSidebarOpen('after rename');
    }

    public function testCompactOverlayStaysOpenForDelete(): void
    {
        Folder::create(owner: $this->user, name: 'Doomed');
        $this->openAppAt(600);
        $this->toggle()->click();
        $this->row('Doomed')->click();
        $this->page->click('#btn-delete');
        $this->page->waitForFunction('document.querySelectorAll("#tree .row").length === 0');
        $this->assertSidebarOpen('after delete');
    }

    public function testCompactOverlayStaysOpenForDragAndDrop(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'Projects');
        $note = Note::create(owner: $this->user, title: 'Alpha');
        $this->openAppAt(600);
        $this->toggle()->click();
        $this->row('Alpha')->dragTo($this->row('Projects'));
        $this->page->waitForFunction('document.querySelector(".icon-chevron.expanded") !== null');
        $note->refreshFromDb();
        $this->assertSame($folder->id, $note->folderId, 'drop must still move the note');
        $this->assertSidebarOpen('after drag and drop');
    }

    public function testCompactFocusMovesIntoOverlayAndBackToToggle(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->openAppAt(600);
        $this->openNote('Alpha');
        $this->toggle()->click();
        $this->page->waitForFunction('!!document.activeElement.closest("#tree")');
        $this->assertTrue(
            (bool) $this->page->evaluate('() => !!document.activeElement.closest("#tree")'),
            'focus must move into the overlay on open',
        );

        $this->page->keyboard()->down('Escape');
        $this->page->waitForFunction('document.activeElement && document.activeElement.id === "btn-sidebar"', null, 2000);
        $this->assertSame('btn-sidebar', $this->page->evaluate('() => document.activeElement.id'));
    }

    public function testCompactUsesEditorByDefaultWithoutChangingStoredWideMode(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: '# Heading');
        $this->openAppAt(1280);
        $this->page->evaluate('(a) => localStorage.setItem(a[0], a[1])', [$this->viewModeKey(), 'split']);
        $this->setWidth(600);
        $this->reloadApp();
        $this->openNote('Alpha');

        $this->assertTrue($this->visible('#editor-host'), 'editor is shown');
        $this->assertFalse($this->visible('#preview'), 'preview is not shown by default in compact layout');
        $this->assertFalse($this->page->locator('#btn-view-editor')->isDisabled(), 'editor button enabled');
        $this->assertFalse($this->page->locator('#btn-view-preview')->isDisabled(), 'preview button enabled');
        $this->assertSame('true', (string) $this->page->locator('#btn-view-editor')->getAttribute('aria-pressed'));
        $this->assertFalse($this->visible('#btn-view-split'), 'split hidden in compact');
        $this->assertFalse($this->visible('#btn-scroll-sync'), 'sync-scroll hidden in compact');
        $this->assertSame('split', $this->storedValue($this->viewModeKey()), 'stored wide view mode must not change');
    }

    public function testWideRestoresStoredViewModeAfterCompact(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: '# Heading');
        $this->openAppAt(1280);
        $this->page->evaluate('(a) => localStorage.setItem(a[0], a[1])', [$this->viewModeKey(), 'split']);
        $this->reloadApp();
        $this->openNote('Alpha');
        $this->setWidth(600);
        $this->page->waitForTimeout(300);
        $this->setWidth(1280);
        $this->page->waitForFunction('document.getElementById("preview").getBoundingClientRect().width > 0');
        $this->assertSame('true', (string) $this->page->locator('#btn-view-split')->getAttribute('aria-pressed'));
        $this->assertFalse($this->page->locator('#btn-view-split')->isDisabled(), 'split enabled again when wide');
        $this->assertSame('split', $this->storedValue($this->viewModeKey()));
    }

    public function testCompactTapTargetsAtLeast40Pixels(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->openAppAt(600);
        $this->toggle()->click();
        $heights = $this->page->evaluate(
            '() => [...document.querySelectorAll("#tree .row"), ...document.querySelectorAll("#toolbar button")]'
            . '.filter(e => e.getClientRects().length > 0)'
            . '.map(e => [e.id || e.className, e.getBoundingClientRect().height])'
        );
        $this->assertNotEmpty($heights);
        foreach ($heights as [$name, $height]) {
            $this->assertGreaterThanOrEqual(40, $height, "tap target $name must be at least 40px high");
        }
    }

    public function testCompactToolbarScrollsWithToggleStuckAtLeft(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->openAppAt(375);
        $this->openNote('Alpha');
        $overflow = (bool) $this->page->evaluate('() => document.getElementById("toolbar").scrollWidth > document.getElementById("toolbar").clientWidth');
        $this->assertTrue($overflow, 'toolbar must overflow horizontally at 375px so it can scroll');
        $this->page->evaluate('() => { const t = document.getElementById("toolbar"); t.scrollLeft = t.scrollWidth; }');
        $offset = (float) $this->page->evaluate(
            '() => document.getElementById("btn-sidebar").getBoundingClientRect().left'
            . ' - document.getElementById("toolbar").getBoundingClientRect().left'
        );
        $this->assertLessThan(16, $offset, 'toggle must stay pinned at the left edge after scrolling');
    }

    public function testLiveResizePreservesEditorDirtyStateAndSidebarState(): void
    {
        $note = Note::create(owner: $this->user, title: 'Alpha', body: 'saved');
        $this->openAppAt(1280);
        $this->page->evaluate('(a) => localStorage.setItem(a[0], a[1])', [$this->viewModeKey(), 'split']);
        $this->reloadApp();
        $this->openNote('Alpha');
        $this->toggle()->click();
        $this->page->waitForFunction('document.getElementById("sidebar").hasAttribute("inert")');
        $this->toggle()->click();
        $this->page->waitForFunction('!document.getElementById("sidebar").hasAttribute("inert")');
        $this->toggle()->click();
        $this->page->waitForFunction('document.getElementById("sidebar").hasAttribute("inert")');
        $note->refreshFromDb();
        $updatedBefore = $note->updatedAt;
        $this->page->fill('#body', 'unsaved');
        $this->waitForDraft();

        $this->setWidth(600);
        $this->page->waitForTimeout(300);
        $this->assertSame('unsaved', $this->bodyText(), 'text survives narrowing');
        $this->assertSame(1, $this->row('Alpha')->locator('.dot')->count(), 'dirty dot survives narrowing');

        $this->setWidth(1280);
        $this->page->waitForTimeout(300);
        $this->assertSame('unsaved', $this->bodyText(), 'text survives widening');
        $this->assertSame('Alpha', $this->page->inputValue('#title'));
        $this->assertSame('split', $this->storedValue($this->viewModeKey()));
        $this->assertSidebarClosed('wide again: saved collapsed state returns');
        $this->assertTrue(
            (bool) $this->page->evaluate(
                '() => { const c = document.querySelector("#editor-host .cm-editor"); return !!c && Math.abs(c.getBoundingClientRect().width - document.getElementById("editor-host").getBoundingClientRect().width) < 2; }'
            ),
            'CodeMirror must fill the pane after resize',
        );
        $this->assertSame([], $this->page->pageErrors(), 'no console or page errors during resize');
        $this->assertSame([], $this->dialogs, 'resize must not trigger dialogs');
        $note->refreshFromDb();
        $this->assertSame($updatedBefore, $note->updatedAt, 'no save on resize');
    }

    public function testReloadAtCompactWithNoteOpenOpensNoteWithSidebarCollapsed(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->openAppAt(600);
        $this->openNote('Alpha');
        $this->reloadApp();
        $this->page->waitForFunction('document.getElementById("title").value === "Alpha"');
        $this->assertSidebarClosed('reload at compact width with note open');
    }

    public function testViewportMetaTagIsPresent(): void
    {
        $this->openAppAt(600);
        $content = (string) $this->page->evaluate(
            '() => document.querySelector(\'meta[name="viewport"]\')?.getAttribute("content") ?? ""'
        );
        $this->assertStringContainsString('width=device-width', $content);
        $this->assertStringContainsString('initial-scale=1', $content);
    }
}
