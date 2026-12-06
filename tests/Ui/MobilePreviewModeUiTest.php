<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * Preview mode in the compact layout (docs/issues/mobile-preview-mode.md).
 *
 * Compact (< 768px) offers Editor (#btn-view-editor) and Preview (#btn-view-preview). Split
 * (#btn-view-split) and sync-scroll (#btn-scroll-sync) are hidden, not disabled. Compact has its own
 * preference "notebook:<userId>:view-mode-compact" (editor|preview, anything else means editor); the
 * wide preference "notebook:<userId>:view-mode" is never changed from compact and vice versa.
 */
final class MobilePreviewModeUiTest extends UiTestCase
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

    private function wideKey(): string
    {
        return sprintf('notebook:%d:view-mode', $this->user->id);
    }

    private function compactKey(): string
    {
        return sprintf('notebook:%d:view-mode-compact', $this->user->id);
    }

    private function storedValue(string $key): ?string
    {
        return $this->page->evaluate('(k) => localStorage.getItem(k)', $key);
    }

    private function setStored(string $key, string $value): void
    {
        $this->page->evaluate('(a) => localStorage.setItem(a[0], a[1])', [$key, $value]);
    }

    private function setWidth(int $width): void
    {
        $this->page->page->setViewportSize($width, 800);
    }

    private function visible(string $selector): bool
    {
        return (bool) $this->page->evaluate(self::VISIBLE_JS, $selector);
    }

    private function pressed(string $selector): string
    {
        return (string) $this->page->locator($selector)->getAttribute('aria-pressed');
    }

    private function openNote(string $title): void
    {
        if (!$this->visible('#sidebar')) {
            $this->page->click('#btn-sidebar');
            $this->page->waitForFunction('document.getElementById("sidebar").getClientRects().length > 0');
        }
        $this->row($title)->click();
        $this->page->waitForFunction('document.getElementById("title").value === ' . json_encode($title));
        $this->page->waitForFunction('!!document.querySelector("#editor-host .cm-line") && !!document.querySelector("#preview > *")');
    }

    private function reloadApp(): void
    {
        $this->page->reload();
        $this->page->waitForSelector('#tree .row, #tree .empty-tree', ['state' => 'attached']);
    }

    /** Creates note "N", opens the app at the given width and reloads it after storing the given keys. */
    private function startAt(int $width, array $stored = []): void
    {
        Note::create(owner: $this->user, title: 'N', body: "# Heading\n\nSome *text*.");
        $this->setWidth($width);
        $this->openApp();
        foreach ($stored as $key => $value) {
            $this->setStored($key, $value);
        }
        if ($stored !== []) {
            $this->reloadApp();
        }
        $this->openNote('N');
    }

    public function testCompactEditorAndPreviewButtonsEnabledAndSplitAndSyncHidden(): void
    {
        $this->startAt(600);
        $this->assertFalse($this->page->locator('#btn-view-editor')->isDisabled(), 'Editor enabled in compact');
        $this->assertFalse($this->page->locator('#btn-view-preview')->isDisabled(), 'Preview enabled in compact');
        $this->assertFalse($this->visible('#btn-view-split'), 'Split must be hidden in compact');
        $this->assertFalse($this->visible('#btn-scroll-sync'), 'sync-scroll must be hidden in compact');
    }

    public function testCompactPreviewButtonShowsPreviewAndEditorButtonReversesWithFocus(): void
    {
        $this->startAt(600, [$this->compactKey() => 'editor']);
        $this->page->click('#btn-view-preview');
        $this->assertFalse($this->visible('#editor-host'), 'Preview: editor host hidden');
        $this->assertTrue($this->visible('#preview'), 'Preview: preview shown');
        $this->assertSame('true', $this->pressed('#btn-view-preview'));

        $this->page->click('#btn-view-editor');
        $this->assertTrue($this->visible('#editor-host'), 'Editor: editor host shown');
        $this->assertFalse($this->visible('#preview'), 'Editor: preview hidden');
        $this->assertSame('true', $this->pressed('#btn-view-editor'));
        $this->page->waitForFunction('!!document.activeElement.closest("#editor-host")');
        $this->assertTrue(
            (bool) $this->page->evaluate('() => !!document.activeElement.closest("#editor-host")'),
            'choosing Editor in compact must focus the editor',
        );
    }

    public function testChoosingPreviewInCompactDoesNotMoveFocusIntoEditor(): void
    {
        $this->startAt(600);
        $this->page->click('#btn-view-preview');
        $this->assertSame(
            'btn-view-preview',
            $this->page->evaluate('() => document.activeElement && document.activeElement.id'),
            'focus must stay on the Preview button',
        );
    }

    public function testCompactWithoutCompactKeyShowsEditorAndLeavesWideKeyAlone(): void
    {
        $this->startAt(1280, [$this->wideKey() => 'split']);
        $this->setWidth(600);
        $this->reloadApp();
        $this->openNote('N');
        $this->assertSame('true', $this->pressed('#btn-view-editor'), 'no compact key: editor');
        $this->assertFalse($this->visible('#preview'), 'no compact key: preview not shown');
        $this->assertSame('split', $this->storedValue($this->wideKey()), 'wide key untouched');
        $this->assertNull($this->storedValue($this->compactKey()), 'nothing stored until the user chooses in compact');
    }

    public function testResizingToWideAfterCompactShowsWideMode(): void
    {
        $this->startAt(1280, [$this->wideKey() => 'split']);
        $this->setWidth(600);
        $this->reloadApp();
        $this->openNote('N');
        $this->setWidth(1280);
        $this->page->waitForFunction('document.getElementById("preview").getBoundingClientRect().width > 0');
        $this->assertSame('true', $this->pressed('#btn-view-split'), 'wide shows its own split mode');
        $this->assertTrue($this->visible('#btn-view-split'), 'split visible again when wide');
        $this->assertTrue($this->visible('#btn-scroll-sync'), 'sync-scroll visible again when wide');
    }

    public function testStoredCompactPreviewIsAppliedOnLoadAndWideKeyUntouched(): void
    {
        $this->startAt(600, [$this->compactKey() => 'preview', $this->wideKey() => 'editor']);
        $this->assertSame('true', $this->pressed('#btn-view-preview'), 'stored compact preview applies on load');
        $this->assertFalse($this->visible('#editor-host'), 'preview only: editor hidden');
        $this->assertSame('editor', $this->storedValue($this->wideKey()), 'wide key untouched on load');
    }

    public function testChoosingPreviewInCompactStoresOnlyCompactKey(): void
    {
        $this->startAt(1280, [$this->wideKey() => 'editor']);
        $this->setWidth(600);
        $this->reloadApp();
        $this->openNote('N');
        $this->page->click('#btn-view-preview');
        $this->assertSame('preview', $this->storedValue($this->compactKey()), 'compact choice stored in compact key');
        $this->assertSame('editor', $this->storedValue($this->wideKey()), 'wide key must not change');

        $this->setWidth(1280);
        $this->page->waitForFunction('document.getElementById("editor-host").getBoundingClientRect().width > 0');
        $this->assertSame('true', $this->pressed('#btn-view-editor'), 'resizing to wide still shows wide mode');
        $this->assertSame('editor', $this->storedValue($this->wideKey()));
    }

    public function testCorruptCompactValueMeansEditor(): void
    {
        $this->startAt(600, [$this->compactKey() => '<<corrupt>>']);
        $this->assertSame('true', $this->pressed('#btn-view-editor'), 'corrupt compact value means editor');
        $this->assertTrue($this->visible('#editor-host'));
        $this->assertFalse($this->visible('#preview'));
    }

    public function testWideKeepsThreeViewButtonsAndSyncVisibleAndEnabled(): void
    {
        $this->startAt(768);
        foreach (['#btn-view-editor', '#btn-view-split', '#btn-view-preview', '#btn-scroll-sync'] as $selector) {
            $this->assertTrue($this->visible($selector), "$selector visible at 768px");
            $this->assertFalse($this->page->locator($selector)->isDisabled(), "$selector enabled at 768px");
        }
    }

    public function testCompactPreviewShowsCurrentUnsavedText(): void
    {
        $this->startAt(600, [$this->compactKey() => 'editor']);
        $this->page->fill('#body', 'Fresh unsaved words');
        $this->page->click('#btn-view-preview');
        $this->page->waitForFunction('document.getElementById("preview").textContent.includes("Fresh unsaved words")');
        $this->assertStringContainsString(
            'Fresh unsaved words',
            (string) $this->page->evaluate('() => document.getElementById("preview").textContent'),
        );
    }

    public function testCompactNewNoteInPreviewSwitchesToEditor(): void
    {
        $this->startAt(600, [$this->compactKey() => 'preview', $this->wideKey() => 'split']);
        $this->assertSame('true', $this->pressed('#btn-view-preview'), 'precondition: compact preview');
        if (!$this->visible('#sidebar')) {
            $this->page->click('#btn-sidebar');
            $this->page->waitForFunction('document.getElementById("sidebar").getClientRects().length > 0');
        }
        $this->page->click('#btn-new-note');
        $this->page->waitForFunction('document.getElementById("title").value === "Untitled"');
        $this->page->settle();

        $this->assertSame('editor', $this->storedValue($this->compactKey()), 'compact new note stores editor');
        $this->assertSame('true', $this->pressed('#btn-view-editor'), 'editor active in compact');
        $this->assertTrue($this->visible('#editor-host'), 'editor visible in compact');
        $this->assertFalse($this->visible('#preview'), 'preview hidden in compact');
        $this->assertSame('split', $this->storedValue($this->wideKey()), 'wide key untouched');
    }

    public function testCompactPreviewButtonTapTargetAtLeast40Pixels(): void
    {
        $this->startAt(600);
        $height = (float) $this->page->evaluate('() => document.getElementById("btn-view-preview").getBoundingClientRect().height');
        $this->assertGreaterThanOrEqual(40, $height, 'visible compact view button must keep 40px tap target');
    }
}
