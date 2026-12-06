<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

use Playwright\Locator\LocatorInterface;

/**
 * Opening notes quickly must not let an older response win (documents.js openNote / openBinnedNote,
 * main.js popstate). The last requested navigation wins; a late answer for an earlier request is ignored.
 *
 * Slow responses are simulated in the page: after the tree is loaded, window.fetch is wrapped so that
 * requests to the listed API paths wait SLOW_MS before they go out. The wrapper is installed through
 * page.evaluate, so the app code is not touched.
 */
final class OpenNoteRaceUiTest extends UiTestCase
{
    private const SLOW_MS = 800;
    private const SETTLE_MS = 1500;
    private const TITLE_SUFFIX = ' – Notebook';

    private const DELAY_FETCH_JS = <<<'JS'
    (delays) => {
      const original = window.fetch.bind(window);
      window.fetch = (input, init) => {
        const url = typeof input === 'string' ? input : input.url;
        const path = new URL(url, location.href).pathname;
        const ms = delays[path];
        if (ms === undefined) return original(input, init);
        return new Promise((resolve) => setTimeout(resolve, ms)).then(() => original(input, init));
      };
    }
    JS;

    /** @param array<string, int> $delays API path => milliseconds */
    private function delayApi(array $delays): void
    {
        $this->page->evaluate(self::DELAY_FETCH_JS, $delays);
    }

    private function noteApi(Note $note): string
    {
        return '/api/notes/' . $note->id . '/';
    }

    private function binApi(Note $note): string
    {
        return '/api/bin/notes/' . $note->id . '/';
    }

    private function noteUrl(Note $note): string
    {
        return '/notes/' . $note->id . '/';
    }

    private function path(): string
    {
        return (string) parse_url($this->page->url(), PHP_URL_PATH);
    }

    private function openByClick(string $title): void
    {
        $this->row($title)->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->waitForFunction('document.getElementById("title").value === ' . json_encode($title));
    }

    private function binRow(string $title): LocatorInterface
    {
        return $this->page->locator('#bin-list .bin-row')->filter(['hasText' => $title]);
    }

    private function settle(): void
    {
        $this->page->waitForTimeout(self::SETTLE_MS);
    }

    private function assertShowsNote(Note $note, string $title, string $body): void
    {
        $this->assertFalse($this->page->locator('#editor')->isHidden(), 'editor must be visible');
        $this->assertSame($title, $this->page->inputValue('#title'), 'title field');
        $this->assertSame($body, $this->bodyText(), 'body');
        $this->assertSame($this->noteUrl($note), $this->path(), 'URL');
        $this->assertSame($title . self::TITLE_SUFFIX, (string) $this->page->evaluate('() => document.title'), 'document title');
        $this->assertTrue($this->isSelected($title), "row '{$title}' must be selected");
    }

    private function editorContentEditable(): ?string
    {
        return $this->page->evaluate('() => document.querySelector("#editor-host .cm-content")?.getAttribute("contenteditable") ?? null');
    }

    private function titleReadOnly(): bool
    {
        return (bool) $this->page->evaluate('() => document.getElementById("title").readOnly');
    }

    public function testSlowEarlierOpenDoesNotReplaceLaterOpen(): void
    {
        $a = Note::create(owner: $this->user, title: 'Alpha', body: 'alpha body');
        $b = Note::create(owner: $this->user, title: 'Beta', body: 'beta body');
        $this->openApp();
        $this->delayApi([$this->noteApi($a) => self::SLOW_MS]);

        $this->row('Alpha')->click();
        $this->row('Beta')->click();
        $this->settle();

        $this->assertShowsNote($b, 'Beta', 'beta body');
    }

    public function testSlowOpenDoesNotReplaceAlreadyOpenNote(): void
    {
        $a = Note::create(owner: $this->user, title: 'Alpha', body: 'alpha body');
        $x = Note::create(owner: $this->user, title: 'Xray', body: 'x body');
        $this->openApp();
        $this->openByClick('Xray');
        $this->delayApi([$this->noteApi($a) => self::SLOW_MS]);

        $this->row('Alpha')->click();
        $this->row('Xray')->click();
        $this->settle();

        $this->assertShowsNote($x, 'Xray', 'x body');
    }

    public function testBackThenQuickForwardShowsFinalHistoryEntry(): void
    {
        $a = Note::create(owner: $this->user, title: 'Alpha', body: 'alpha body');
        $b = Note::create(owner: $this->user, title: 'Beta', body: 'beta body');
        $this->openApp();
        $this->openByClick('Alpha');
        $this->openByClick('Beta');
        $this->delayApi([$this->noteApi($a) => self::SLOW_MS]);

        $this->page->evaluate('() => history.back()');
        $this->page->evaluate('() => history.forward()');
        $this->settle();

        $this->assertShowsNote($b, 'Beta', 'beta body');
    }

    public function testSlowBinnedReadDoesNotReplaceLaterLiveNote(): void
    {
        $gone = Note::create(owner: $this->user, title: 'Gone', body: 'old body', deletedAt: '2026-02-01 10:00:00.000000');
        $live = Note::create(owner: $this->user, title: 'Live', body: 'live body');
        $this->openApp();
        $this->delayApi([$this->binApi($gone) => self::SLOW_MS]);

        $this->binRow('Gone')->locator('.label')->click();
        $this->row('Live')->click();
        $this->settle();

        $this->assertShowsNote($live, 'Live', 'live body');
        $this->assertTrue((bool) $this->page->evaluate('() => document.getElementById("bin-banner").hidden'), 'bin banner hidden');
        $this->assertFalse($this->titleReadOnly(), '#title must be editable');
        $this->assertSame('true', $this->editorContentEditable());
    }

    public function testSlowOpenDoesNotOpenEditorAfterBackToRoot(): void
    {
        $a = Note::create(owner: $this->user, title: 'Alpha', body: 'alpha body');
        $this->openApp();
        $this->page->evaluate('() => history.pushState(null, "", "/")');
        $this->delayApi([$this->noteApi($a) => self::SLOW_MS]);

        $this->row('Alpha')->click();
        $this->page->evaluate('() => history.back()');
        $this->settle();

        $this->assertSame('/', $this->path());
        $this->assertTrue($this->page->locator('#editor')->isHidden(), 'editor must stay closed');
    }

    public function testSingleOpenStillShowsNoteAndOffersDraftRestore(): void
    {
        $a = Note::create(owner: $this->user, title: 'Alpha', body: 'server');
        $this->openApp();
        $this->openByClick('Alpha');
        $this->assertShowsNote($a, 'Alpha', 'server');

        $this->page->fill('#body', 'unsaved work');
        $this->waitForDraft();
        $this->page->reload();
        $this->page->waitForSelector('#tree .row');
        $this->row('Alpha')->click();
        $this->page->waitForSelector('#editor:not([hidden])');

        $this->assertSame('confirm', $this->dialogs[array_key_last($this->dialogs)][0]);
        $this->assertStringContainsString('newer unsaved version', $this->lastDialogMessage());
        $this->assertSame('unsaved work', $this->bodyText());
    }

}
