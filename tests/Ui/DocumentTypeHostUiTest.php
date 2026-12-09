<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * Document host (docs/issues/document-types-and-excalidraw.md): the toolbar has a creation slot (#toolbar-create)
 * and a per-type slot (#toolbar-type, hidden without an open document), Markdown content is mounted lazily by
 * its type module, and a note whose type has no module is reported instead of opened.
 */
final class DocumentTypeHostUiTest extends BinUiTestCase
{
    private const MARKDOWN_MODULE = '/static/notes/js/types/markdown.js';

    private const TYPE_SLOT_CHILDREN = <<<'JS'
    () => [...document.getElementById('toolbar-type').children].map(
      (e) => e.id || (e.classList.contains('toolbar-separator') ? 'sep' : e.tagName)
    )
    JS;

    private function openNoteByTitle(string $title): void
    {
        $this->row($title)->click();
        $this->page->waitForFunction('document.getElementById("title").value === ' . json_encode($title));
        $this->page->waitForSelector('#editor:not([hidden])');
    }

    private function elementCount(string $selector): int
    {
        return (int) $this->page->evaluate('(sel) => document.querySelectorAll(sel).length', $selector);
    }

    private function markdownModuleRequests(): int
    {
        return (int) $this->page->evaluate(
            '(suffix) => performance.getEntriesByType("resource").filter((e) => e.name.includes(suffix)).length',
            self::MARKDOWN_MODULE,
        );
    }

    public function testCreationSlotHoldsNewNoteButtonBeforeNewFolder(): void
    {
        $this->openApp();

        $this->assertSame(1, $this->elementCount('#toolbar-create #create-menu #btn-new-note'));
        $this->assertSame(1, $this->elementCount('#toolbar-create #create-menu #btn-new-folder'));
        $order = (int) $this->page->evaluate(
            '() => document.getElementById("btn-new-note").compareDocumentPosition(document.getElementById("btn-new-folder")) & Node.DOCUMENT_POSITION_FOLLOWING'
        );
        $this->assertNotSame(0, $order, '#btn-new-note must come before #btn-new-folder');
        $this->assertSame('New note', trim($this->page->locator('#btn-new-note')->textContent()));
    }

    public function testTypeSlotIsHiddenWithoutOpenDocument(): void
    {
        Note::create(owner: $this->user, title: 'N', body: 'x');
        $this->openApp();

        $this->assertTrue($this->page->locator('#toolbar-type')->getAttribute('hidden') !== null, 'hidden attribute');
        $this->assertFalse($this->visible('#toolbar-type'));
    }

    public function testMarkdownTypeSlotHoldsSyncAndViewButtonsInOrder(): void
    {
        Note::create(owner: $this->user, title: 'N', body: 'x');
        $this->openApp();
        $this->openNoteByTitle('N');

        $this->assertTrue($this->visible('#toolbar-type'));
        $this->assertSame(
            ['sep', 'btn-scroll-sync', 'sep', 'btn-view-editor', 'btn-view-split', 'btn-view-preview'],
            $this->page->evaluate(self::TYPE_SLOT_CHILDREN),
        );
        $order = (int) $this->page->evaluate(
            '() => document.getElementById("btn-delete").compareDocumentPosition(document.getElementById("toolbar-type")) & Node.DOCUMENT_POSITION_FOLLOWING'
        );
        $this->assertNotSame(0, $order, '#toolbar-type must come after #btn-delete');
    }

    public function testTypeSlotHiddenAfterDeletingOpenNote(): void
    {
        Note::create(owner: $this->user, title: 'N', body: 'x');
        $this->openApp();
        $this->openNoteByTitle('N');

        $this->page->click('#btn-delete');
        $this->page->waitForFunction('document.getElementById("toolbar-type").hidden === true');

        $this->assertFalse($this->visible('#toolbar-type'));
    }

    public function testTypeSlotShownForOpenBinnedNote(): void
    {
        Note::create(owner: $this->user, title: 'Gone', body: 'Old body', deletedAt: self::T_NEW);
        $this->openApp();
        $this->openBinNote('Gone');

        $this->assertTrue($this->visible('#toolbar-type'), 'the slot follows the open document, binned or not');
        $this->assertSame(
            ['sep', 'btn-scroll-sync', 'sep', 'btn-view-editor', 'btn-view-split', 'btn-view-preview'],
            $this->page->evaluate(self::TYPE_SLOT_CHILDREN),
        );
    }

    public function testMarkdownModuleIsNotRequestedOnFreshLoad(): void
    {
        Note::create(owner: $this->user, title: 'A', body: 'a');
        $this->openApp();

        $this->assertSame(0, $this->markdownModuleRequests());
        $this->assertSame(0, $this->elementCount('#panes'), '#panes is not in the DOM before a document opens');
    }

    public function testMarkdownModuleIsRequestedOnceWhenFirstDocumentOpens(): void
    {
        Note::create(owner: $this->user, title: 'A', body: 'a');
        Note::create(owner: $this->user, title: 'B', body: 'b');
        $this->openApp();

        $this->openNoteByTitle('A');
        $this->assertSame(1, $this->markdownModuleRequests(), 'exactly one request after the first open');
        $this->assertSame(1, $this->elementCount('#panes'));

        $this->openNoteByTitle('B');
        $this->assertSame(1, $this->markdownModuleRequests(), 'a second open requests nothing new');
    }

    public function testPanesAreMountedInsideTypeContentBelowTitle(): void
    {
        Note::create(owner: $this->user, title: 'N', body: 'x');
        $this->openApp();
        $this->openNoteByTitle('N');

        $this->assertSame(1, $this->elementCount('#editor #document-content .type-content[data-type="markdown"] #panes'));
        $this->assertSame(1, $this->elementCount('#panes #editor-host'));
        $this->assertSame(1, $this->elementCount('#panes #preview'));
        $order = (int) $this->page->evaluate(
            '() => document.getElementById("title").compareDocumentPosition(document.getElementById("document-content")) & Node.DOCUMENT_POSITION_FOLLOWING'
        );
        $this->assertNotSame(0, $order, '#document-content must come after #title');
    }

    public function testUnsupportedTypeRowShowsGenericDocumentIcon(): void
    {
        Note::create(owner: $this->user, title: 'Board', body: '', type: 'whiteboard');
        $this->openApp();

        $row = $this->row('Board');
        $this->assertSame(1, $row->locator('svg.icon-document')->count());
        $this->assertSame(0, $row->locator('svg.icon-note')->count());
    }

    public function testOpeningUnsupportedNoteReportsStatusAndKeepsOpenNote(): void
    {
        $alpha = Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        Note::create(owner: $this->user, title: 'Board', body: '', type: 'whiteboard');
        $this->openApp();
        $this->openNoteByTitle('Alpha');
        $this->page->click('#body');
        $this->page->keyboard()->type(' edited');
        $this->waitForDraft();

        $this->row('Board')->click();
        $this->page->waitForFunction('document.getElementById("status").textContent === "Unsupported document type"');

        $this->assertTrue($this->hasClass($this->page->locator('#status'), 'error'), 'status must be an error');
        $this->assertSame('Alpha', $this->page->inputValue('#title'));
        $this->assertStringContainsString('edited', $this->bodyText());
        $this->assertFalse($this->page->locator('#btn-save')->isDisabled(), 'the dirty state survives');
        $this->assertContains($this->path(), ['/notes/' . $alpha->id . '/', '/']);
        $this->assertSame([], $this->page->pageErrors(), 'opening an unsupported type must not throw');
    }

    public function testFreshLoadOfUnsupportedNoteOpensNothing(): void
    {
        $board = Note::create(owner: $this->user, title: 'Board', body: '', type: 'whiteboard');
        $this->openApp();

        $this->page->goto(self::$baseUrl . '/notes/' . $board->id . '/');
        $this->page->waitForFunction('document.getElementById("status").textContent === "Unsupported document type"');

        $this->assertFalse($this->visible('#editor'));
        $this->assertFalse($this->visible('#toolbar-type'));
        $this->assertSame([], $this->page->pageErrors());
    }
}
