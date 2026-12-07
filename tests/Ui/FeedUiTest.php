<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * The feed document type (docs/issues/feed-document.md, ADR 0014): creation button, composer, entries list,
 * posting and deleting as edits saved with Save, drafts, the read-only bin view, restore and download.
 */
final class FeedUiTest extends BinUiTestCase
{
    private const FEED_JSON = '{"type":"feed","version":1,"entries":[{"id":"e2","text":"Second","created_at":"2026-01-02T09:00:00Z"},{"id":"e1","text":"First","created_at":"2026-01-01T10:00:00Z"}]}';

    private function feedTexts(): array
    {
        return $this->page->evaluate("() => [...document.querySelectorAll('#feed-list .feed-entry .feed-text')].map(e => e.textContent)");
    }

    private function openFeed(string $title): void
    {
        $this->row($title)->click();
        $this->page->waitForFunction('document.getElementById("title").value === ' . json_encode($title));
        $this->page->waitForSelector('#feed-text');
    }

    private function post(string $text): void
    {
        $this->page->fill('#feed-text', $text);
        $this->page->click('#feed-post');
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

    public function testNewFeedButtonSitsInCreateSlot(): void
    {
        $this->openApp();

        $this->assertSame(1, $this->page->locator('#toolbar-create #btn-new-feed')->count());
        $this->assertSame('New feed', $this->page->locator('#btn-new-feed')->getAttribute('aria-label'));
    }

    public function testNewFeedIsUntitledEmptyAndOpened(): void
    {
        $this->openApp();

        $this->page->click('#btn-new-feed');
        $this->page->waitForFunction('document.getElementById("title").value === "Untitled"');
        $this->page->waitForSelector('#feed-text');

        $feed = Note::get(title: 'Untitled');
        $this->assertSame('feed', $feed->type);
        $this->assertSame('', $feed->body);
        $this->assertSame('/notes/' . $feed->id . '/', $this->path());
        $this->assertSame(0, $this->page->locator('#tree .dot')->count(), 'a new feed is not dirty');
        $this->assertFalse($this->saveEnabled());
    }

    public function testComposerHasLabelsPlaceholderAndLimit(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed('Ideas');

        $this->assertSame('New entry', $this->page->locator('#feed-text')->getAttribute('aria-label'));
        $this->assertSame("What's on your mind?", $this->page->locator('#feed-text')->getAttribute('placeholder'));
        $this->assertSame('2000', $this->page->locator('#feed-text')->getAttribute('maxlength'));
        $this->assertSame('Post', trim($this->page->locator('#feed-post')->innerText()));
    }

    public function testPostButtonDisabledForEmptyOrBlankText(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed('Ideas');

        $this->assertTrue($this->page->locator('#feed-post')->isDisabled());
        $this->page->fill('#feed-text', "  \n\t ");
        $this->assertTrue($this->page->locator('#feed-post')->isDisabled(), 'whitespace only cannot be posted');
        $this->page->fill('#feed-text', 'x');
        $this->assertTrue($this->page->locator('#feed-post')->isEnabled());
    }

    public function testCounterShowsOnlyWhenTwoHundredOrFewerLeft(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed('Ideas');

        $this->page->fill('#feed-text', str_repeat('a', 1799));
        $this->assertFalse($this->visible('#feed-count'), '201 left: hidden');

        $this->page->fill('#feed-text', str_repeat('a', 1800));
        $this->page->waitForSelector('#feed-count');
        $this->assertTrue($this->visible('#feed-count'), '200 left: shown');
        $this->assertStringContainsString('200', $this->page->locator('#feed-count')->innerText());
    }

    public function testPostPrependsEntryClearsAndFocusesComposer(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed('Ideas');

        $this->post('First');
        $this->post('Second');

        $this->assertSame(['Second', 'First'], $this->feedTexts(), 'newest first');
        $this->assertSame('', $this->page->inputValue('#feed-text'));
        $this->page->waitForFunction('document.activeElement && document.activeElement.id === "feed-text"');
        $this->assertTrue($this->saveEnabled());
        $this->page->waitForSelector('#tree .dot');
    }

    public function testCtrlEnterPostsEntry(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed('Ideas');

        $this->page->fill('#feed-text', 'from keyboard');
        $this->page->locator('#feed-text')->press(self::mod() . '+Enter');

        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-entry').length === 1");
        $this->assertSame(['from keyboard'], $this->feedTexts());
    }

    public function testSaveThenReloadKeepsEntriesInOrder(): void
    {
        $feed = Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed('Ideas');
        $this->post('First');
        $this->post('Second');

        $this->page->click('#btn-save');
        $this->page->waitForFunction("document.getElementById('btn-save').disabled");

        $stored = json_decode($this->storedBody($feed), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['Second', 'First'], array_column($stored['entries'], 'text'));
        $this->assertSame('feed', $stored['type']);

        $this->reloadApp();
        $this->openFeed('Ideas');
        $this->assertSame(['Second', 'First'], $this->feedTexts());
    }

    public function testEntryHtmlIsSanitizedAndNeverExecuted(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed('Ideas');

        $this->post("<img src=x onerror=\"window.__pwned=1\"><b>bold</b>\nline two");

        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-entry').length === 1");
        $this->assertSame(0, $this->page->locator('#feed-list .feed-text [onerror]')->count(), 'event handler removed');
        $this->assertSame('bold', trim($this->page->locator('#feed-list .feed-text b')->innerText()), 'allowed markup is rendered');
        $this->assertStringContainsString('line two', $this->feedTexts()[0]);
        $this->assertStringNotContainsString('onerror', $this->feedTexts()[0]);
        $this->assertNull($this->page->evaluate('() => window.__pwned ?? null'));
        $this->assertSame([], $this->dialogs);
    }

    public function testEmptyHintOnlyWhenNoEntries(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed('Ideas');

        $this->assertTrue($this->visible('#feed-empty'));
        $this->assertSame('No entries yet.', trim($this->page->locator('#feed-empty')->innerText()));

        $this->post('First');

        $this->assertFalse($this->visible('#feed-empty'));
    }

    public function testComposerIsFocusedWhenTheFeedOpens(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: self::FEED_JSON, type: 'feed');
        $this->openApp();
        $this->openFeed('Ideas');

        $this->assertSame('feed-text', $this->page->evaluate('() => document.activeElement.id'));
        $this->page->keyboard()->type('typed at once');
        $this->assertSame('typed at once', $this->page->inputValue('#feed-text'));
    }

    public function testDateIsBelowTheText(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: self::FEED_JSON, type: 'feed');
        $this->openApp();
        $this->openFeed('Ideas');

        $below = $this->page->evaluate(<<<'JS'
        () => {
          const entry = document.querySelector('#feed-list .feed-entry');
          const text = entry.querySelector('.feed-text').getBoundingClientRect();
          const time = entry.querySelector('.feed-time').getBoundingClientRect();
          const del = entry.querySelector('.feed-delete').getBoundingClientRect();
          return time.top >= text.bottom && del.top >= text.bottom;
        }
        JS);
        $this->assertTrue((bool) $below, 'date and delete button are below the entry text');
    }

    public function testEntryShowsTimeAndText(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: self::FEED_JSON, type: 'feed');
        $this->openApp();
        $this->openFeed('Ideas');

        $entries = $this->page->locator('#feed-list .feed-entry');
        $this->assertSame(2, $entries->count());
        $this->assertSame(['Second', 'First'], $this->feedTexts());
        $this->assertSame(2, $this->page->locator('#feed-list .feed-entry .feed-time')->count());
        $this->assertSame(2, $this->page->locator('#feed-list .feed-entry .feed-delete')->count());
        $this->assertSame('Delete entry', $this->page->locator('#feed-list .feed-delete')->first()->getAttribute('aria-label'));
    }

    public function testDeleteAsksConfirmAndMarksFeedDirty(): void
    {
        $feed = Note::create(owner: $this->user, title: 'Ideas', body: self::FEED_JSON, type: 'feed');
        $this->openApp();
        $this->openFeed('Ideas');

        $this->page->click('#feed-list .feed-entry:first-child .feed-delete');
        $this->waitForDialog();

        $this->assertSame('confirm', $this->dialogTypes()[0]);
        $this->page->waitForFunction("document.querySelectorAll('#feed-list .feed-entry').length === 1");
        $this->assertSame(['First'], $this->feedTexts());
        $this->page->waitForSelector('#tree .dot');
        $this->assertTrue($this->saveEnabled());
        $this->assertSame(self::FEED_JSON, $this->storedBody($feed), 'deleting does not save by itself');
    }

    public function testDismissedDeleteKeepsEntry(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: self::FEED_JSON, type: 'feed');
        $this->openApp();
        $this->openFeed('Ideas');

        $this->dialogAccept = false;
        $this->page->click('#feed-list .feed-entry:first-child .feed-delete');
        $this->waitForDialog();

        $this->assertSame(['Second', 'First'], $this->feedTexts());
        $this->assertFalse($this->saveEnabled());
    }

    public function testDraftOfUnsavedPostIsOfferedAfterReload(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: '', type: 'feed');
        $this->openApp();
        $this->openFeed('Ideas');
        $this->post('unsaved thought');
        $this->waitForDraft();

        $this->reloadApp();
        $this->row('Ideas')->click();
        $this->page->waitForSelector('#feed-text');

        $this->assertSame('confirm', $this->dialogTypes()[array_key_last($this->dialogTypes())]);
        $this->assertStringContainsString('newer unsaved version', $this->lastDialogMessage());
        $this->assertSame(['unsaved thought'], $this->feedTexts());
        $this->assertTrue($this->saveEnabled());
    }

    public function testBinnedFeedOpensReadOnlyWithoutComposer(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: self::FEED_JSON, type: 'feed', deletedAt: self::T_NEW);
        $this->openApp();

        $this->binRow('Ideas')->locator('.label')->click();
        $this->page->waitForSelector('#feed-list .feed-entry');

        $this->assertTrue((bool) $this->page->evaluate(self::BANNER_SHOWN), 'Restore banner shown');
        $this->assertFalse($this->visible('#feed-text'), 'no composer');
        $this->assertFalse($this->visible('#feed-post'));
        $this->assertSame(0, $this->page->locator('#feed .feed-delete')->count(), 'no delete buttons');
        $this->assertSame(['Second', 'First'], $this->feedTexts());
    }

    public function testRestoredFeedIsEditableAgain(): void
    {
        Note::create(owner: $this->user, title: 'Ideas', body: self::FEED_JSON, type: 'feed', deletedAt: self::T_NEW);
        $this->openApp();
        $this->binRow('Ideas')->locator('.btn-restore')->click();
        $this->row('Ideas')->waitFor();

        $this->openFeed('Ideas');
        $this->post('back again');

        $this->assertSame(['back again', 'Second', 'First'], $this->feedTexts());
        $this->assertTrue($this->visible('#feed-text'));
    }

    public function testDownloadGivesFeedJsonFile(): void
    {
        $feed = Note::create(owner: $this->user, title: 'Ideas', body: self::FEED_JSON, type: 'feed');
        $this->openApp();
        $this->openFeed('Ideas');
        $this->page->evaluate(<<<'JS'
        () => {
          window.__downloads = [];
          window.__mime = null;
          const createObjectURL = URL.createObjectURL.bind(URL);
          URL.createObjectURL = (blob) => { window.__mime = blob.type; return createObjectURL(blob); };
        }
        JS);

        $this->page->click('#btn-download');
        $this->page->waitForFunction('window.__downloads.length === 1');
        $download = $this->page->evaluate('() => window.__downloads[0]');

        $this->assertSame('Ideas.json', $download['name']);
        $this->assertSame('application/json', $this->page->evaluate('() => window.__mime'));
        $this->assertSame(json_decode(self::FEED_JSON, true), json_decode($download['text'], true));
        $this->assertSame(self::FEED_JSON, $this->storedBody($feed));
    }
}
