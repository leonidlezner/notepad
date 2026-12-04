<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

final class DraftUiTest extends UiTestCase
{
    private const NO_DRAFT_KEYS = "Object.keys(localStorage).filter(k => k.includes(':draft:')).length === 0";

    private function setDraft(string $key, int $savedAt = 9999999999999): void
    {
        $this->page->evaluate(
            <<<'JS'
            ([key, savedAt]) => localStorage.setItem(key, JSON.stringify(
                {title: 'T', body: 'draft', base: 'x', savedAt}))
            JS,
            [$key, $savedAt],
        );
    }

    public function testEditsAreAutosavedToBrowserNotServer(): void
    {
        $note = Note::create(owner: $this->user, title: 'T', body: 'server');
        $this->openApp();
        $this->row('T')->click();
        $this->page->fill('#body', 'local edit');
        $this->waitForDraft();
        $key = $this->draftKeys()[0];
        $this->assertStringContainsString(":{$this->user->id}:", $key);
        $this->assertStringContainsString($note->id, $key);
        $note->refreshFromDb();
        $this->assertSame('server', $note->body);
    }

    public function testDirtyDotShownInTree(): void
    {
        Note::create(owner: $this->user, title: 'T');
        $this->openApp();
        $this->row('T')->click();
        $this->assertSame(0, $this->page->locator('#tree .dot')->count());
        $this->page->fill('#body', 'x');
        $this->page->waitForSelector('#tree .dot');
    }

    public function testDotClearsWhenBodyIsRevertedToSaved(): void
    {
        Note::create(owner: $this->user, title: 'T', body: '');
        $this->openApp();
        $this->row('T')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->fill('#body', 'typed then removed');
        $this->page->waitForSelector('#tree .dot');
        $this->waitForDraft();
        $this->assertTrue($this->page->locator('#btn-save')->isEnabled());
        $this->page->fill('#body', '');
        $this->page->waitForFunction("!document.querySelector('#tree .dot')", null, 1500);
        $this->assertTrue($this->page->locator('#btn-save')->isDisabled());
        $this->page->waitForFunction(self::NO_DRAFT_KEYS, null, 1500);
        $this->assertSame([], $this->draftKeys());
    }

    public function testDotClearsWhenTitleIsRevertedToSaved(): void
    {
        Note::create(owner: $this->user, title: 'T', body: '');
        $this->openApp();
        $this->row('T')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->fill('#title', 'changed');
        $this->page->waitForSelector('#tree .dot');
        $this->waitForDraft();
        $this->assertTrue($this->page->locator('#btn-save')->isEnabled());
        $this->page->fill('#title', 'T');
        $this->page->waitForFunction("!document.querySelector('#tree .dot')", null, 1500);
        $this->assertTrue($this->page->locator('#btn-save')->isDisabled());
        $this->page->waitForFunction(self::NO_DRAFT_KEYS, null, 1500);
        $this->assertSame([], $this->draftKeys());
    }

    public function testRevertedNoteCausesNoPrompts(): void
    {
        Note::create(owner: $this->user, title: 'A', body: '');
        Note::create(owner: $this->user, title: 'B', body: 'b');
        $this->openApp();
        $this->row('A')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->fill('#body', 'temporary');
        $this->page->waitForSelector('#tree .dot');
        $this->waitForDraft();
        $this->page->fill('#body', '');
        $this->page->waitForFunction("!document.querySelector('#tree .dot')", null, 1500);
        $this->dialogs = [];
        $this->row('B')->click();
        $this->page->waitForFunction('document.getElementById("body").innerText === "b"');
        $this->assertSame([], $this->dialogs);
        $this->page->click('#logout-form button');
        $this->page->waitForURL('**/accounts/login/');
        $this->assertSame([], $this->dialogs);
    }

    public function testDifferentTextAfterRevertIsDirtyAndSaves(): void
    {
        $note = Note::create(owner: $this->user, title: 'T', body: '');
        $this->openApp();
        $this->row('T')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->fill('#body', 'first');
        $this->page->waitForSelector('#tree .dot');
        $this->waitForDraft();
        $this->page->fill('#body', '');
        $this->page->waitForFunction(self::NO_DRAFT_KEYS, null, 1500);
        $this->page->fill('#body', 'second');
        $this->page->waitForSelector('#tree .dot');
        $this->assertTrue($this->page->locator('#btn-save')->isEnabled());
        $this->page->click('#btn-save');
        $this->page->waitForFunction("document.getElementById('btn-save').disabled");
        $note->refreshFromDb();
        $this->assertSame('second', $note->body);
    }

    public function testNewerDraftIsOfferedAndCanBeRestored(): void
    {
        Note::create(owner: $this->user, title: 'T', body: 'server');
        $this->openApp();
        $this->row('T')->click();
        $this->page->fill('#body', 'unsaved work');
        $this->waitForDraft();
        $this->page->reload();
        $this->page->waitForSelector('#tree .row');
        $this->row('T')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->assertSame('confirm', $this->dialogs[array_key_last($this->dialogs)][0]);
        $this->assertStringContainsString('newer unsaved version', $this->lastDialogMessage());
        $this->assertSame('unsaved work', $this->bodyText());
        $this->assertTrue($this->page->locator('#btn-save')->isEnabled());
    }

    public function testDraftCanBeDeclined(): void
    {
        Note::create(owner: $this->user, title: 'T', body: 'server');
        $this->openApp();
        $this->row('T')->click();
        $this->page->fill('#body', 'unsaved work');
        $this->waitForDraft();
        $this->dialogAccept = false;
        $this->page->reload();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->assertSame('server', $this->bodyText());
        $this->assertSame([], $this->draftKeys());
    }

    public function testOlderDraftIsNotOffered(): void
    {
        $note = Note::create(owner: $this->user, title: 'T', body: 'server');
        $this->openApp();
        $this->page->evaluate(
            <<<'JS'
            ([key]) => localStorage.setItem(key, JSON.stringify(
                {title: 'T', body: 'stale', base: 'old', savedAt: 1000}))
            JS,
            ["notebook:{$this->user->id}:draft:{$note->id}"],
        );
        $this->row('T')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->assertSame([], $this->dialogs);
        $this->assertSame('server', $this->bodyText());
        $this->assertSame([], $this->draftKeys());
    }

    public function testSwitchingFromDirtyNoteAsksAndDiscardsDraftOnConfirm(): void
    {
        $a = Note::create(owner: $this->user, title: 'A', body: 'a');
        Note::create(owner: $this->user, title: 'B', body: 'b');
        $this->openApp();
        $this->row('A')->click();
        $this->page->fill('#body', 'changed');
        $this->waitForDraft();
        $this->row('B')->click();
        $this->page->waitForFunction('document.getElementById("body").innerText === "b"');
        $this->assertSame('confirm', $this->dialogs[array_key_last($this->dialogs)][0]);
        $this->assertStringContainsString('unsaved', $this->lastDialogMessage());
        $this->assertSame([], $this->draftKeys());
        $a->refreshFromDb();
        $this->assertSame('a', $a->body);
        $this->assertSame(0, $this->page->locator('#tree .dot')->count());
    }

    public function testSwitchingFromDirtyNoteCanBeCancelled(): void
    {
        Note::create(owner: $this->user, title: 'A', body: 'a');
        Note::create(owner: $this->user, title: 'B', body: 'b');
        $this->openApp();
        $this->row('A')->click();
        $this->page->fill('#body', 'changed');
        $this->waitForDraft();
        $this->dialogAccept = false;
        $this->row('B')->click();
        $this->page->waitForTimeout(300);
        $this->assertCount(1, $this->dialogs);
        $this->assertSame('changed', $this->bodyText());
        $this->assertCount(1, $this->draftKeys());
        $this->assertStringContainsString('selected', $this->row('A')->getAttribute('class'));
        $this->assertStringNotContainsString('selected', $this->row('B')->getAttribute('class'));
    }

    public function testCreatingNoteFromDirtyNoteAsksFirst(): void
    {
        Note::create(owner: $this->user, title: 'A', body: 'a');
        $this->openApp();
        $this->row('A')->click();
        $this->page->fill('#body', 'changed');
        $this->waitForDraft();
        $this->dialogAccept = false;
        $this->page->click('#btn-new-note');
        $this->page->waitForTimeout(300);
        $this->assertSame(1, Note::count());
        $this->assertSame('changed', $this->bodyText());
        $this->assertCount(1, $this->draftKeys());

        $this->dialogAccept = true;
        $this->page->click('#btn-new-note');
        $this->page->waitForFunction('document.getElementById("title").value === "Untitled"');
        $this->assertSame(2, Note::count());
        $this->assertSame([], $this->draftKeys());
    }

    public function testCleanNoteSwitchHasNoPrompt(): void
    {
        Note::create(owner: $this->user, title: 'A', body: 'a');
        Note::create(owner: $this->user, title: 'B', body: 'b');
        $this->openApp();
        $this->row('A')->click();
        $this->row('B')->click();
        $this->page->waitForFunction('document.getElementById("body").innerText === "b"');
        $this->page->click('#btn-new-note');
        $this->page->waitForFunction('document.getElementById("title").value === "Untitled"');
        $this->assertSame([], $this->dialogs);
    }

    public function testClickingTheOpenDirtyNoteDoesNotPrompt(): void
    {
        Note::create(owner: $this->user, title: 'A', body: 'a');
        $this->openApp();
        $this->row('A')->click();
        $this->page->fill('#body', 'changed');
        $this->row('A')->click();
        $this->page->waitForTimeout(200);
        $this->assertSame([], $this->dialogs);
        $this->assertSame('changed', $this->bodyText());
    }

    public function testLogoutDeletesDraftsAfterConfirmation(): void
    {
        Note::create(owner: $this->user, title: 'T');
        $this->openApp();
        $this->row('T')->click();
        $this->page->fill('#body', 'unsaved');
        $this->waitForDraft();
        $this->page->click('#logout-form button');
        $this->page->waitForURL('**/accounts/login/');
        $this->assertStringContainsString('unsaved draft', $this->lastDialogMessage());
        $this->assertSame([], $this->draftKeys());
    }

    public function testLogoutCanBeCancelledWhenDraftsExist(): void
    {
        Note::create(owner: $this->user, title: 'T');
        $this->openApp();
        $this->row('T')->click();
        $this->page->fill('#body', 'unsaved');
        $this->waitForDraft();
        $this->dialogAccept = false;
        $this->page->click('#logout-form button');
        $this->page->waitForTimeout(300);
        $this->assertStringStartsWith(self::$baseUrl . '/notes/', $this->page->url());
        $this->assertCount(1, $this->draftKeys());
    }

    public function testLogoutWithoutDraftsHasNoPrompt(): void
    {
        $this->openApp();
        $this->page->click('#logout-form button');
        $this->page->waitForURL('**/accounts/login/');
        $this->assertSame([], $this->dialogs);
    }

    public function testDraftsOfOtherUsersAreNotUsed(): void
    {
        $note = Note::create(owner: $this->user, title: 'T', body: 'server');
        $this->openApp();
        $this->page->evaluate(
            <<<'JS'
            ([key, savedAt]) => localStorage.setItem(key, JSON.stringify(
                {title: 'T', body: 'foreign', base: 'x', savedAt}))
            JS,
            ['notebook:' . ($this->user->id + 99) . ":draft:{$note->id}", 9999999999999],
        );
        $this->row('T')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->assertSame([], $this->dialogs);
        $this->assertSame('server', $this->bodyText());
    }

    public function testOrphanDraftIsRemovedOnLoad(): void
    {
        Note::create(owner: $this->user, title: 'T');
        $this->openApp();
        $orphan = "notebook:{$this->user->id}:draft:" . Db::uuid();
        $this->setDraft($orphan);
        $this->page->reload();
        $this->page->waitForSelector('#tree .row');
        $this->page->waitForFunction('key => localStorage.getItem(key) === null', $orphan);
        $this->assertNotContains($orphan, $this->draftKeys());
    }

    public function testOrphanDraftDoesNotTriggerLogoutWarning(): void
    {
        Note::create(owner: $this->user, title: 'T');
        $this->openApp();
        $this->setDraft("notebook:{$this->user->id}:draft:" . Db::uuid());
        $this->page->reload();
        $this->page->waitForSelector('#tree .row');
        $this->dialogs = []; // ignore beforeunload fired by the reload itself
        $this->page->click('#logout-form button');
        $this->page->waitForURL('**/accounts/login/');
        $this->assertSame([], $this->dialogs);
    }

    public function testValidAndForeignDraftsSurviveCleanup(): void
    {
        $note = Note::create(owner: $this->user, title: 'T', body: 'server');
        $this->openApp();
        $valid = "notebook:{$this->user->id}:draft:{$note->id}";
        $foreign = 'notebook:' . ($this->user->id + 99) . ":draft:{$note->id}";
        $this->setDraft($valid);
        $this->setDraft($foreign);
        $this->page->reload();
        $this->page->waitForSelector('#tree .row');
        $this->assertContains($valid, $this->draftKeys());
        $this->assertContains($foreign, $this->draftKeys());
    }
}
