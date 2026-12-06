<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

final class FrontendRobustnessUiTest extends UiTestCase
{
    private const BLOCK_SESSION_STORAGE = <<<'JS'
    (() => {
      const removeItem = Storage.prototype.removeItem;
      const setItem = Storage.prototype.setItem;
      Storage.prototype.removeItem = function (key) {
        if (this === window.sessionStorage) throw new DOMException('blocked', 'SecurityError');
        return removeItem.call(this, key);
      };
      Storage.prototype.setItem = function (key, value) {
        if (this === window.sessionStorage) throw new DOMException('blocked', 'SecurityError');
        return setItem.call(this, key, value);
      };
    })();
    JS;

    private function orphanKey(): string
    {
        return "notebook:{$this->user->id}:draft:" . Db::uuid();
    }

    private function setDraft(string $key, int $savedAt = 9999999999999): void
    {
        $this->page->evaluate(
            <<<'JS'
            ([key, savedAt]) => localStorage.setItem(key, JSON.stringify(
                {title: 'T', body: 'x', base: 'x', savedAt}))
            JS,
            [$key, $savedAt],
        );
    }

    public function testLogoutCompletesWhenSessionstorageIsBlocked(): void
    {
        // Fails now: clearView() calls sessionStorage.removeItem unguarded, so the logout submit
        // handler throws (pageerror). The form still submits, but the page reports an error.
        $this->context->addInitScript(self::BLOCK_SESSION_STORAGE);
        Note::create(owner: $this->user, title: 'T');
        $this->page->page->clearPageErrors();
        $this->openApp();
        $this->row('T')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->click('#logout-form button');
        $this->page->waitForURL('**/accounts/login/');
        $this->page->goto(self::$baseUrl . '/');
        $this->assertStringContainsString('/accounts/login/', $this->page->url());
        $this->assertSame([], $this->page->pageErrors(), 'logout must not throw into the page');
    }

    public function testOrphanDraftDoesNotTriggerBeforeunloadOnReload(): void
    {
        // Fails now: the beforeunload handler counts orphan drafts, so reload shows the dialog.
        Note::create(owner: $this->user, title: 'T');
        $this->openApp();
        $this->setDraft($this->orphanKey());
        $this->dialogs = [];
        $this->page->reload();
        $this->page->waitForSelector('#tree .row');
        $this->page->waitForTimeout(self::DEBOUNCE_MS);
        $this->assertNotContains('beforeunload', $this->dialogTypes());
    }

    public function testControlDirtyExistingNoteTriggersBeforeunloadOnReload(): void
    {
        Note::create(owner: $this->user, title: 'T', body: 'server');
        $this->openApp();
        $this->row('T')->click();
        $this->page->fill('#body', 'unsaved');
        $this->waitForDraft();
        $this->dialogs = [];
        $this->page->reload();
        $this->page->waitForSelector('#tree .row');
        $this->assertContains('beforeunload', $this->dialogTypes());
    }

    public function testOrphanDraftDoesNotShowLogoutConfirm(): void
    {
        // Fails now: draftIds() counts the orphan, so logout asks "You have 1 unsaved draft(s)".
        Note::create(owner: $this->user, title: 'T');
        $this->openApp();
        $this->setDraft($this->orphanKey());
        $this->dialogs = [];
        $this->page->click('#logout-form button');
        $this->page->waitForURL('**/accounts/login/');
        $this->assertNotContains('confirm', $this->dialogTypes());
    }

    public function testControlRealDraftShowsLogoutConfirm(): void
    {
        Note::create(owner: $this->user, title: 'T', body: 'server');
        $this->openApp();
        $this->row('T')->click();
        $this->page->fill('#body', 'unsaved');
        $this->waitForDraft();
        $this->dialogs = [];
        $this->dialogAccept = false;
        $this->page->click('#logout-form button');
        $this->waitForDialog();
        $this->assertContains('confirm', $this->dialogTypes());
    }
}
