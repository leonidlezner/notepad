<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * Editing feed entries in place (docs/issues/feed-document.md "Editing entries", ADR 0014): the pencil on each
 * card, the Update and Cancel buttons, one editor at a time, "· edited" and the dirty state.
 */
final class FeedEditUiTest extends BinUiTestCase
{
    private const FEED_JSON = '{"type":"feed","version":1,"entries":[{"id":"e2","text":"Second","created_at":"2026-01-02T09:00:00Z"},{"id":"e1","text":"First","created_at":"2026-01-01T10:00:00Z"}]}';

    private function feedTexts(): array
    {
        return $this->page->evaluate("() => [...document.querySelectorAll('#feed-list .feed-entry .feed-text')].map(e => e.textContent)");
    }

    private function times(): array
    {
        return $this->page->evaluate("() => [...document.querySelectorAll('#feed-list .feed-entry .feed-time')].map(e => e.textContent)");
    }

    private function openFeed(string $title): void
    {
        $this->row($title)->click();
        $this->page->waitForFunction('document.getElementById("title").value === ' . json_encode($title));
        $this->page->waitForSelector('#feed-text');
    }

    private function storedBody(Note $note): string
    {
        $note->refreshFromDb();
        return $note->body;
    }

    private function saveEnabled(): bool
    {
        return !$this->page->locator('#btn-save')->isDisabled();
    }

    /** Clicks the pencil of the entry at $index (0 = newest, top of the list). */
    private function startEdit(int $index = 0): void
    {
        $this->page->locator('#feed-list .feed-entry:nth-child(' . ($index + 1) . ') .feed-edit')->click();
        $this->page->waitForSelector('#feed-list .feed-edit-text');
    }

    private function editor(): \Playwright\Locator\LocatorInterface
    {
        return $this->page->locator('#feed-list .feed-edit-text');
    }

    private function activeClass(): string
    {
        return (string) $this->page->evaluate('() => document.activeElement.className');
    }

    private function setupFeed(): Note
    {
        $feed = Note::create(owner: $this->user, title: 'Ideas', body: self::FEED_JSON, type: 'feed');
        $this->openApp();
        $this->openFeed('Ideas');
        return $feed;
    }

    public function testEveryEntryHasAnEditButtonNextToDelete(): void
    {
        $this->setupFeed();

        $this->assertSame(2, $this->page->locator('#feed-list .feed-entry .feed-edit')->count());
        $this->assertSame('Edit entry', $this->page->locator('#feed-list .feed-edit')->first()->getAttribute('aria-label'));
        $this->assertSame('Edit entry', $this->page->locator('#feed-list .feed-edit')->first()->getAttribute('title'));
        $this->assertSame(
            2,
            $this->page->evaluate("() => [...document.querySelectorAll('#feed-list .feed-foot')].filter(f => f.querySelector('.feed-edit') && f.querySelector('.feed-delete')).length"),
            'pencil sits in the same footer as delete'
        );
    }

    public function testEditButtonIsVisibleInCompactLayout(): void
    {
        $this->setupFeed();
        $this->page->page->setViewportSize(390, 800);
        $this->page->reload();
        $this->page->waitForSelector('#feed-list .feed-entry');

        $this->assertTrue($this->visible('#feed-list .feed-entry .feed-edit'), 'no hover needed on a phone');
    }

    public function testNoEditButtonInBinnedFeed(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: self::FEED_JSON, type: 'feed', deletedAt: self::T_NEW);
        $this->openApp();

        $this->binRow('Ideas')->locator('.label')->click();
        $this->page->waitForSelector('#feed-list .feed-entry');

        $this->assertSame(0, $this->page->locator('#feed .feed-edit')->count());
    }

    public function testEditReplacesTextWithPrefilledFocusedTextareaAtEnd(): void
    {
        $this->setupFeed();

        $this->startEdit(1);

        $this->assertSame(1, $this->page->locator('#feed-list .feed-edit-text')->count());
        $this->assertSame('Edit entry text', $this->editor()->getAttribute('aria-label'));
        $this->assertSame('2000', $this->editor()->getAttribute('maxlength'));
        $this->assertSame('First', $this->editor()->inputValue());
        $this->assertSame('feed-edit-text', $this->page->evaluate('() => document.activeElement.className'));
        $this->assertSame(5, $this->page->evaluate('() => document.activeElement.selectionStart'), 'cursor at the end');
        $this->assertSame(5, $this->page->evaluate('() => document.activeElement.selectionEnd'));
        $this->assertSame(0, $this->page->locator('#feed-list .feed-entry:nth-child(2) .feed-text')->count(), 'plain text replaced');
    }

    public function testEditKeepsLineBreaksExactly(): void
    {
        $body = json_encode(['type' => 'feed', 'version' => 1, 'entries' => [
            ['id' => 'a', 'text' => "one\n\ntwo  spaced", 'created_at' => '2026-01-01T10:00:00Z'],
        ]], JSON_THROW_ON_ERROR);
        Note::create(owner: $this->user, title: 'Ideas', body: $body, type: 'feed');
        $this->openApp();
        $this->openFeed('Ideas');

        $this->startEdit();

        $this->assertSame("one\n\ntwo  spaced", $this->editor()->inputValue());
    }

    public function testControlsWhileEditing(): void
    {
        $this->setupFeed();

        $this->startEdit(0);

        $card = $this->page->locator('#feed-list .feed-entry')->first();
        $this->assertSame(0, $card->locator('.feed-edit')->count(), 'pencil hidden for the card in edit mode');
        $this->assertSame(0, $card->locator('.feed-delete')->count(), 'delete hidden for the card in edit mode');
        $this->assertSame('Update', trim($card->locator('.feed-update')->innerText()));
        $this->assertSame('Cancel', trim($card->locator('.feed-cancel')->innerText()));
        $this->assertSame(1, $this->page->locator('#feed-list .feed-entry:nth-child(2) .feed-edit')->count(), 'other cards unchanged');
    }

    public function testEditCounterShowsOnlyWhenTwoHundredOrFewerLeft(): void
    {
        $this->setupFeed();
        $this->startEdit(0);

        $this->editor()->fill(str_repeat('a', 1799));
        $this->assertFalse($this->visible('#feed-list .feed-edit-count'), '201 left: hidden');

        $this->editor()->fill(str_repeat('a', 1800));
        $this->page->waitForSelector('#feed-list .feed-edit-count');
        $this->assertTrue($this->visible('#feed-list .feed-edit-count'), '200 left: shown');
        $this->assertStringContainsString('200', $this->page->locator('#feed-list .feed-edit-count')->innerText());
    }

    public function testUpdateIsDisabledForBlankText(): void
    {
        $this->setupFeed();
        $this->startEdit(0);

        $this->editor()->fill("  \n\t ");
        $this->assertTrue($this->page->locator('#feed-list .feed-update')->isDisabled());
        $this->editor()->fill('x');
        $this->assertTrue($this->page->locator('#feed-list .feed-update')->isEnabled());
    }

    public function testUpdateChangesTextInPlaceKeepsOrderAndMarksEdited(): void
    {
        $feed = $this->setupFeed();
        $this->startEdit(1);

        $this->editor()->fill('  First, revised  ');
        $this->page->click('#feed-list .feed-entry:nth-child(2) .feed-update');

        $this->page->waitForSelector('#feed-list .feed-entry:nth-child(2) .feed-text');
        $this->assertSame(0, $this->page->locator('#feed-list .feed-edit-text')->count());
        $this->assertSame(['Second', 'First, revised'], $this->feedTexts(), 'trimmed, same position');
        $this->assertStringEndsWith(' · edited', $this->times()[1]);
        $this->assertFalse(str_contains($this->times()[0], 'edited'), 'other entries untouched');
        $this->page->waitForSelector('#tree .dot');
        $this->assertTrue($this->saveEnabled());
        $this->assertSame(self::FEED_JSON, $this->storedBody($feed), 'update does not save by itself');
    }

    public function testUpdateByCtrlEnterOrCmdEnter(): void
    {
        $this->setupFeed();
        $this->startEdit(0);

        $this->editor()->fill('by keyboard');
        $this->editor()->press(self::mod() . '+Enter');

        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-edit-text').length === 0");
        $this->assertSame(['by keyboard', 'First'], $this->feedTexts());
    }

    public function testSaveThenReloadKeepsEditedTextAndEditedMarker(): void
    {
        $feed = $this->setupFeed();
        $this->startEdit(1);
        $this->editor()->fill('First, revised');
        $this->page->click('#feed-list .feed-entry:nth-child(2) .feed-update');

        $this->page->click('#btn-save');
        $this->page->waitForFunction("document.getElementById('btn-save').disabled");

        $stored = json_decode($this->storedBody($feed), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['Second', 'First, revised'], array_column($stored['entries'], 'text'));
        $this->assertSame(['e2', 'e1'], array_column($stored['entries'], 'id'), 'ids and order kept');
        $this->assertSame('2026-01-01T10:00:00Z', $stored['entries'][1]['created_at'], 'created_at kept');
        $this->assertArrayHasKey('updated_at', $stored['entries'][1]);
        $this->assertIsString($stored['entries'][1]['updated_at']);
        $this->assertArrayNotHasKey('updated_at', $stored['entries'][0], 'untouched entry gets no updated_at');

        $this->reloadApp();
        $this->openFeed('Ideas');
        $this->assertSame(['Second', 'First, revised'], $this->feedTexts());
        $this->assertStringEndsWith(' · edited', $this->times()[1]);
        $this->assertFalse(str_contains($this->times()[0], 'edited'));
    }

    public function testUpdateWithUnchangedTextJustClosesTheEditor(): void
    {
        $feed = $this->setupFeed();
        $this->startEdit(1);

        $this->editor()->fill("  First \n");
        $this->page->click('#feed-list .feed-entry:nth-child(2) .feed-update');

        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-edit-text').length === 0");
        $this->assertSame(['Second', 'First'], $this->feedTexts());
        $this->assertFalse(str_contains($this->times()[1], 'edited'));
        $this->assertFalse($this->saveEnabled(), 'not dirty');
        $this->assertSame(self::FEED_JSON, $this->storedBody($feed));
    }

    public function testCancelButtonClosesEditorWithoutChange(): void
    {
        $this->setupFeed();
        $this->startEdit(1);

        $this->editor()->fill('thrown away');
        $this->page->click('#feed-list .feed-entry:nth-child(2) .feed-cancel');

        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-edit-text').length === 0");
        $this->assertSame(['Second', 'First'], $this->feedTexts());
        $this->assertFalse(str_contains($this->times()[1], 'edited'));
        $this->assertFalse($this->saveEnabled(), 'not dirty');
        $this->assertSame(1, $this->page->locator('#feed-list .feed-entry:nth-child(2) .feed-edit')->count());
        $this->assertTrue((bool) $this->page->evaluate('() => document.activeElement.classList.contains("feed-edit")'), 'focus returns to the pencil');
    }

    public function testEscapeCancelsEditor(): void
    {
        $this->setupFeed();
        $this->startEdit(0);

        $this->editor()->fill('thrown away');
        $this->editor()->press('Escape');

        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-edit-text').length === 0");
        $this->assertSame(['Second', 'First'], $this->feedTexts());
        $this->assertFalse($this->saveEnabled(), 'not dirty');
    }

    public function testOnlyOneEditorAtATimeAndOtherEditDropsUnsentText(): void
    {
        $feed = $this->setupFeed();
        $this->startEdit(0);
        $this->editor()->fill('unsent first');

        $this->startEdit(1);

        $this->assertSame(1, $this->page->locator('#feed-list .feed-edit-text')->count());
        $this->assertSame('First', $this->editor()->inputValue());
        $this->assertSame(['Second'], $this->feedTexts(), 'first editor closed without applying; the second entry is being edited');
        $this->assertFalse($this->saveEnabled());
        $this->assertSame(self::FEED_JSON, $this->storedBody($feed));
    }

    public function testPostingWhileEditingKeepsEditorOpen(): void
    {
        $this->setupFeed();
        $this->startEdit(1);

        $this->page->fill('#feed-text', 'new post');
        $this->page->click('#feed-post');

        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-entry').length === 3");
        $this->assertSame(['new post', 'Second'], $this->feedTexts(), 'the entry being edited shows its editor, not its text');
        $this->assertSame(1, $this->page->locator('#feed-list .feed-edit-text')->count(), 'editor still open');
        $this->assertSame('First', $this->editor()->inputValue());
    }

    public function testOpeningAnotherDocumentDropsEditorAndUnsentText(): void
    {
        Note::create(owner: $this->user, title: 'Other', body: 'plain', type: 'markdown');
        $this->setupFeed();
        $this->startEdit(0);
        $this->editor()->fill('never sent');

        $this->row('Other')->click();
        $this->page->waitForFunction('document.getElementById("title").value === "Other"');
        $this->openFeed('Ideas');

        $this->assertSame(0, $this->page->locator('#feed-list .feed-edit-text')->count());
        $this->assertSame(['Second', 'First'], $this->feedTexts());
        $this->assertFalse($this->saveEnabled());
    }

    public function testUnsentEditIsNotStoredAsDraft(): void
    {
        $this->setupFeed();
        $this->startEdit(0);
        $this->editor()->fill('unsent edit text');

        $this->page->evaluate('() => new Promise(r => setTimeout(r, 1500))');

        $this->assertSame([], $this->draftKeys());
        $this->assertFalse(str_contains((string) $this->page->evaluate('() => JSON.stringify(Object.entries(localStorage))'), 'unsent edit text'));
    }

    public function testReloadDropsOpenEditor(): void
    {
        $this->setupFeed();
        $this->startEdit(0);
        $this->editor()->fill('lost on reload');

        $this->reloadApp();
        $this->openFeed('Ideas');

        $this->assertSame(0, $this->page->locator('#feed-list .feed-edit-text')->count());
        $this->assertSame(['Second', 'First'], $this->feedTexts());
    }

    public function testEditedEntryHtmlIsSanitizedAndNeverExecuted(): void
    {
        $this->setupFeed();
        $this->startEdit(0);

        $this->editor()->fill("<img src=x onerror=\"window.__pwned=1\"><b>bold</b>");
        $this->page->click('#feed-list .feed-entry:first-child .feed-update');

        $this->page->waitForSelector('#feed-list .feed-entry:first-child .feed-text');
        $this->assertSame(0, $this->page->locator('#feed-list .feed-text [onerror]')->count(), 'event handler removed');
        $this->assertSame('bold', trim($this->page->locator('#feed-list .feed-text b')->innerText()));
        $this->assertNull($this->page->evaluate('() => window.__pwned ?? null'));
        $this->assertSame([], $this->dialogs);
    }

    public function testOldEntriesWithoutUpdatedAtShowNoEditedMarker(): void
    {
        $this->setupFeed();

        foreach ($this->times() as $time) {
            $this->assertFalse(str_contains($time, 'edited'), $time);
        }
    }
}
