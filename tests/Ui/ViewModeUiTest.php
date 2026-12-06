<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * Note view modes: editor only (#btn-view-editor), split (#btn-view-split, default) and preview only
 * (#btn-view-preview). The choice is stored per user in localStorage "notebook:<userId>:view-mode".
 *
 * Visibility is checked on the real layout (rendered boxes), not on CSS class names.
 */
final class ViewModeUiTest extends UiTestCase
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

    private function storageKey(): string
    {
        return sprintf('notebook:%d:view-mode', $this->user->id);
    }

    private function storedMode(): ?string
    {
        return $this->page->evaluate('(k) => localStorage.getItem(k)', $this->storageKey());
    }

    private function visible(string $selector): bool
    {
        return (bool) $this->page->evaluate(self::VISIBLE_JS, $selector);
    }

    private function pressed(string $button): string
    {
        return (string) $this->page->locator($button)->getAttribute('aria-pressed');
    }

    /** Asserts which view is in effect: aria-pressed on the three buttons and the visible panes. */
    private function assertView(string $mode, string $context): void
    {
        $buttons = ['editor' => '#btn-view-editor', 'split' => '#btn-view-split', 'preview' => '#btn-view-preview'];
        foreach ($buttons as $name => $selector) {
            $this->assertSame(
                $name === $mode ? 'true' : 'false',
                $this->pressed($selector),
                "$context: aria-pressed of $selector",
            );
        }
        $this->assertSame($mode !== 'preview', $this->visible('#editor-host'), "$context: #editor-host visibility");
        $this->assertSame($mode !== 'editor', $this->visible('#preview'), "$context: #preview visibility");
        $this->assertTrue($this->visible('#title'), "$context: title input must stay visible");
    }

    private function openNote(string $title): void
    {
        $this->row($title)->click();
        $this->page->waitForFunction('document.getElementById("title").value === ' . json_encode($title));
        $this->page->waitForFunction('!!document.querySelector("#editor-host .cm-line") && !!document.querySelector("#preview > *")');
    }

    private function reloadApp(): void
    {
        $this->page->reload();
        $this->page->waitForSelector('#tree .row, #tree .empty-tree');
    }

    private function openNoteWithStoredMode(string $mode): void
    {
        $this->openNotes();
        $this->page->evaluate('(a) => localStorage.setItem(a[0], a[1])', [$this->storageKey(), $mode]);
        $this->reloadApp();
        $this->openNote('N');
    }

    private function openNotes(): void
    {
        Note::create(owner: $this->user, title: 'N', body: "# Heading\n\nSome *text*.");
        $this->openApp();
    }

    /** Opens a note whose body is empty (no preview children, only the empty CodeMirror line). */
    private function openEmptyNote(string $title): void
    {
        $this->row($title)->click();
        $this->page->waitForFunction('document.getElementById("title").value === ' . json_encode($title));
        $this->page->waitForFunction('!!document.querySelector("#editor-host .cm-line")');
    }

    /** True when the CodeMirror content area has the keyboard focus. */
    private function editorFocused(): bool
    {
        return (bool) $this->page->evaluate('() => !!document.activeElement && document.activeElement.classList.contains("cm-content")');
    }

    /** Preview only with the note "N" open and the empty-note fixtures in the tree. */
    private function previewOnlyWithNote(): void
    {
        $this->openNotes();
        $this->openNote('N');
        $this->page->click('#btn-view-preview');
        $this->assertView('preview', 'precondition');
    }

    /** Asserts that focus and typing land in the editor after an empty note was opened in Split. */
    private function assertEditorReadyForTyping(string $context): void
    {
        $this->assertTrue($this->editorFocused(), "$context: the CodeMirror content must be focused");
        $this->page->keyboard()->type('hello');
        $this->page->waitForFunction('document.querySelector("#editor-host .cm-content").textContent.includes("hello")');
        $this->assertStringContainsString('hello', $this->bodyText(), "$context: typing lands in the editor");
    }

    public function testFreshBrowserDefaultsToSplit(): void
    {
        $this->openNotes();
        $this->openNote('N');
        $this->assertView('split', 'fresh browser');
        $this->assertNull($this->storedMode(), 'nothing is stored until the user switches');
    }

    public function testViewButtonsHaveLabelsAndTitles(): void
    {
        $this->openNotes();
        $this->openNote('N');
        foreach (['#btn-view-editor', '#btn-view-split', '#btn-view-preview'] as $selector) {
            $this->assertNotSame('', (string) $this->page->locator($selector)->getAttribute('aria-label'), "$selector aria-label");
            $this->assertNotSame('', (string) $this->page->locator($selector)->getAttribute('title'), "$selector title");
        }
    }

    public function testEditorButtonShowsEditorOnly(): void
    {
        $this->openNotes();
        $this->openNote('N');
        $this->page->click('#btn-view-editor');
        $this->assertView('editor', 'editor button');
        $this->assertSame('editor', $this->storedMode());
    }

    public function testPreviewButtonShowsPreviewOnly(): void
    {
        $this->openNotes();
        $this->openNote('N');
        $this->page->click('#btn-view-preview');
        $this->assertView('preview', 'preview button');
        $this->assertSame('preview', $this->storedMode());
    }

    public function testSplitButtonRestoresBothPanes(): void
    {
        $this->openNotes();
        $this->openNote('N');
        $this->page->click('#btn-view-preview');
        $this->page->click('#btn-view-split');
        $this->assertView('split', 'split button');
        $this->assertSame('split', $this->storedMode());
    }

    public function testChoiceSurvivesReload(): void
    {
        $this->openNotes();
        $this->openNote('N');
        $this->page->click('#btn-view-editor');
        $this->reloadApp();
        $this->openNote('N');
        $this->assertView('editor', 'after reload');
    }

    public function testInvalidStoredValueFallsBackToSplit(): void
    {
        $this->openNoteWithStoredMode('sideways');
        $this->assertView('split', 'invalid stored value');
    }

    public function testStoredPreviewIsAppliedOnLoad(): void
    {
        $this->openNoteWithStoredMode('preview');
        $this->assertView('preview', 'stored preview');
    }

    public function testViewButtonsHiddenWithoutOpenNote(): void
    {
        $this->openNotes();
        $this->assertFalse($this->visible('#toolbar-type'), 'the document slot is hidden without an open note');
        $this->assertFalse($this->visible('#btn-view-editor'));
        $this->assertFalse($this->visible('#btn-view-split'));
        $this->assertFalse($this->visible('#btn-view-preview'));
    }

    public function testStoredModeAppliesWhenFirstNoteOpens(): void
    {
        $this->openNotes();
        $this->page->evaluate('(a) => localStorage.setItem(a[0], a[1])', [$this->storageKey(), 'editor']);
        $this->reloadApp();
        $this->assertFalse($this->visible('#btn-view-editor'), 'hidden with no note open');
        $this->openNote('N');
        $this->assertTrue($this->visible('#btn-view-editor'), 'shown with a note open');
        $this->assertView('editor', 'first note opened');
    }

    public function testScrollSyncDisabledInEditorAndPreviewOnly(): void
    {
        $this->openNotes();
        $this->openNote('N');
        $sync = $this->page->locator('#btn-scroll-sync');

        $this->page->click('#btn-view-editor');
        $this->assertTrue($sync->isDisabled(), 'scroll sync must be disabled in editor only');

        $this->page->click('#btn-view-preview');
        $this->assertTrue($sync->isDisabled(), 'scroll sync must be disabled in preview only');

        $this->page->click('#btn-view-split');
        $this->assertFalse($sync->isDisabled(), 'scroll sync must be enabled in split');
    }

    public function testScrollSyncStoredStateIsKeptWhileDisabled(): void
    {
        $this->openNotes();
        $this->openNote('N');
        $this->page->click('#btn-scroll-sync');
        $this->assertSame('false', $this->pressed('#btn-scroll-sync'));
        $this->page->click('#btn-view-editor');
        $this->assertSame('false', $this->pressed('#btn-scroll-sync'), 'aria-pressed keeps showing the stored state');
        $this->page->click('#btn-view-split');
        $this->assertSame('false', $this->pressed('#btn-scroll-sync'), 'stored off state is untouched');
    }

    public function testEditorAndSplitMoveFocusIntoEditor(): void
    {
        $this->openNotes();
        $this->openNote('N');

        $this->page->click('#btn-view-editor');
        $this->page->waitForFunction('!!document.activeElement.closest("#editor-host")');
        $this->assertTrue(
            (bool) $this->page->evaluate('() => !!document.activeElement.closest("#editor-host")'),
            'editor only: focus must be in the editor',
        );

        $this->page->click('#btn-view-preview');
        $this->page->click('#btn-view-split');
        $this->page->waitForFunction('!!document.activeElement.closest("#editor-host")');
        $this->assertTrue(
            (bool) $this->page->evaluate('() => !!document.activeElement.closest("#editor-host")'),
            'split: focus must be in the editor',
        );
    }

    public function testPreviewButtonKeepsFocusOnButton(): void
    {
        $this->openNotes();
        $this->openNote('N');
        $this->page->click('#btn-view-preview');
        $focusedId = $this->page->evaluate('() => document.activeElement && document.activeElement.id');
        $this->assertSame('btn-view-preview', $focusedId, 'focus must stay on the clicked button');
    }

    public function testPreviewKeepsRenderingWhileHidden(): void
    {
        $this->openNotes();
        $this->openNote('N');
        $this->page->click('#btn-view-editor');
        $this->page->click('#btn-view-split');
        $this->page->click('#btn-view-editor');
        $this->assertSame(
            'Some text.',
            trim((string) $this->page->evaluate('() => document.querySelector("#preview p")?.textContent ?? ""')),
            'preview must keep its content while hidden',
        );
        $this->assertSame([], $this->page->pageErrors());
    }

    public function testPreviewOnlyNewNoteSwitchesToSplitWithFocusedEditor(): void
    {
        $this->previewOnlyWithNote();
        $this->page->click('#btn-new-note');
        $this->page->waitForFunction('document.getElementById("title").value === "Untitled"');
        $this->page->settle();

        $this->assertView('split', 'preview only + new note');
        $this->assertSame('split', $this->storedMode(), 'the switch is stored as the new view mode');
        $this->assertEditorReadyForTyping('preview only + new note');
    }

    public function testPreviewOnlyOpeningEmptyExistingNoteSwitchesToSplitWithFocusedEditor(): void
    {
        Note::create(owner: $this->user, title: 'Empty', body: '');
        $this->openNotes();
        $this->openNote('N');
        $this->page->click('#btn-view-preview');
        $this->openEmptyNote('Empty');
        $this->page->settle();

        $this->assertView('split', 'preview only + open empty note');
        $this->assertSame('split', $this->storedMode());
        $this->assertEditorReadyForTyping('preview only + open empty note');
    }

    public function testPreviewOnlyOpeningNonEmptyNoteStaysPreviewOnly(): void
    {
        $this->previewOnlyWithNote();
        Note::create(owner: $this->user, title: 'Other', body: 'Words');
        $this->reloadApp();
        $this->openNote('Other');
        $this->page->settle();

        $this->assertView('preview', 'preview only + open non-empty note');
        $this->assertSame('preview', $this->storedMode());
    }

    public function testEditorOnlyNewNoteStaysEditorOnlyAndFocusesTitle(): void
    {
        $this->openNotes();
        $this->openNote('N');
        $this->page->click('#btn-view-editor');
        $this->page->click('#btn-new-note');
        $this->page->waitForFunction('document.getElementById("title").value === "Untitled"');
        $this->page->settle();

        $this->assertView('editor', 'editor only + new note');
        $this->assertSame('editor', $this->storedMode());
        $this->assertSame(
            'title',
            $this->page->evaluate('() => document.activeElement && document.activeElement.id'),
            'the title keeps focus as today',
        );
    }

    public function testSplitNewNoteStaysSplit(): void
    {
        $this->openNotes();
        $this->openNote('N');
        $this->page->click('#btn-new-note');
        $this->page->waitForFunction('document.getElementById("title").value === "Untitled"');
        $this->page->settle();

        $this->assertView('split', 'split + new note');
        $this->assertSame(null, $this->storedMode(), 'nothing is switched or stored');
    }

    public function testPreviewOnlyNewNoteSwitchSurvivesReloadAndStaysSplit(): void
    {
        $this->previewOnlyWithNote();
        $this->page->click('#btn-new-note');
        $this->page->waitForFunction('document.getElementById("title").value === "Untitled"');
        $this->page->settle();
        $this->assertSame('split', $this->storedMode());

        $this->reloadApp();
        $this->openEmptyNote('Untitled');
        $this->page->settle();

        $this->assertSame('split', $this->storedMode(), 'stored mode is split after reload');
        $this->assertView('split', 'reopened empty note after reload');
    }

    public function testBinnedEmptyNoteFromPreviewOnlyDoesNotSwitch(): void
    {
        Note::create(owner: $this->user, title: 'Gone', body: '', deletedAt: '2026-02-01 10:00:00.000000');
        $this->openNotes();
        $this->openNote('N');
        $this->page->click('#btn-view-preview');
        $this->page->locator('#bin-list .bin-row')->filter(['hasText' => 'Gone'])->locator('.label')->click();
        $this->page->waitForFunction('document.getElementById("title").value === "Gone"');
        $this->page->settle();

        $this->assertView('preview', 'binned empty note (read-only)');
        $this->assertSame('preview', $this->storedMode());
    }

    public function testWhitespaceOnlyNoteIsNotEmptyAndStaysPreviewOnly(): void
    {
        Note::create(owner: $this->user, title: 'Hush', body: "  \n");
        $this->openNotes();
        $this->openNote('N');
        $this->page->click('#btn-view-preview');
        $this->openEmptyNote('Hush');
        $this->page->settle();

        $this->assertView('preview', 'whitespace-only body');
        $this->assertSame('preview', $this->storedMode());
    }
}
