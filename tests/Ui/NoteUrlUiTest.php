<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * Note URL /notes/<uuid>/ and the page title (docs/issues/note-url-and-page-title.md).
 * The URL is the open note; open, create and delete push or replace history entries.
 */
final class NoteUrlUiTest extends UiTestCase
{
    private const TITLE_SUFFIX = ' – Notebook';

    private function path(): string
    {
        return (string) parse_url($this->page->url(), PHP_URL_PATH);
    }

    private function historyLength(): int
    {
        return (int) $this->page->evaluate('() => history.length');
    }

    private function docTitle(): string
    {
        return (string) $this->page->evaluate('() => document.title');
    }

    private function waitForPath(string $path): void
    {
        $this->page->waitForFunction('location.pathname === ' . json_encode($path));
    }

    private function waitForTitleField(string $title): void
    {
        $this->page->waitForFunction('document.getElementById("title").value === ' . json_encode($title));
    }

    private function waitForConfirm(): void
    {
        for ($i = 0; $i < 50 && !in_array('confirm', $this->dialogTypes(), true); $i++) {
            $this->page->evaluate('() => 1');
            usleep(100000);
        }
    }

    private function waitForEditor(): void
    {
        $this->page->waitForSelector('#editor:not([hidden])');
    }

    private function openByClick(string $title): void
    {
        $this->row($title)->click();
        $this->waitForEditor();
        $this->waitForTitleField($title);
    }

    private function noteUrl(Note $note): string
    {
        return '/notes/' . $note->id . '/';
    }

    private function openedId(): string
    {
        $parts = explode('/', trim($this->path(), '/'));
        return $parts[1] ?? '';
    }

    private function historyBack(): void
    {
        $this->page->evaluate('() => history.back()');
    }

    private function historyForward(): void
    {
        $this->page->evaluate('() => history.forward()');
    }

    public function testClickingNotePushesItsUrl(): void
    {
        $a = Note::create(owner: $this->user, title: 'Alpha', body: 'a text');
        $this->openApp();
        $before = $this->historyLength();

        $this->openByClick('Alpha');

        $this->waitForPath($this->noteUrl($a));
        $this->assertSame($before + 1, $this->historyLength());
    }

    public function testClickingSameNoteAgainAddsNoEntry(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a text');
        $this->openApp();
        $this->openByClick('Alpha');
        $after = $this->historyLength();

        $this->openByClick('Alpha');
        $this->page->settle();

        $this->assertSame($after, $this->historyLength());
    }

    public function testBackAndForwardSwitchBetweenNotesAndRoot(): void
    {
        $a = Note::create(owner: $this->user, title: 'Alpha', body: 'alpha body');
        $b = Note::create(owner: $this->user, title: 'Beta', body: 'beta body');
        $this->openApp();
        $this->openByClick('Alpha');
        $this->openByClick('Beta');
        $this->waitForPath($this->noteUrl($b));

        $this->historyBack();
        $this->waitForPath($this->noteUrl($a));
        $this->waitForTitleField('Alpha');
        $this->assertSame('Alpha', $this->page->inputValue('#title'));
        $this->assertSame('alpha body', $this->bodyText());

        $this->historyBack();
        $this->waitForPath('/');
        $this->page->waitForSelector('#editor[hidden]', ['state' => 'attached']);
        $this->assertTrue($this->page->locator('#editor')->isHidden());

        $this->historyForward();
        $this->waitForPath($this->noteUrl($a));
        $this->waitForTitleField('Alpha');
        $this->assertSame('Alpha', $this->page->inputValue('#title'));
        $this->assertSame('alpha body', $this->bodyText());
    }

    public function testDeepLinkOpensNoteOnLoad(): void
    {
        $a = Note::create(owner: $this->user, title: 'Alpha', body: 'deep text');
        $this->login();
        $this->page->waitForSelector('#tree .row, #tree .empty-tree', ['state' => 'attached']);

        $this->page->goto(self::$baseUrl . $this->noteUrl($a));

        $this->waitForEditor();
        $this->assertSame('Alpha', $this->page->inputValue('#title'));
        $this->assertSame('deep text', $this->bodyText());
        $this->assertSame($this->noteUrl($a), $this->path());
        $this->assertTrue($this->isSelected('Alpha'));
    }

    public function testUrlWinsOverSessionStorageNote(): void
    {
        $a = Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        Note::create(owner: $this->user, title: 'Beta', body: 'b');
        $this->openApp();
        $this->openByClick('Beta');
        $this->page->settle();

        $this->page->goto(self::$baseUrl . $this->noteUrl($a));

        $this->waitForEditor();
        $this->assertSame('Alpha', $this->page->inputValue('#title'));
        $this->assertSame($this->noteUrl($a), $this->path());
    }

    public function testBadLinkShowsNotFoundAndReplacesUrlWithRoot(): void
    {
        $this->login();
        $this->page->waitForSelector('#tree .row, #tree .empty-tree', ['state' => 'attached']);
        $missing = self::uuid();

        $this->page->goto(self::$baseUrl . '/notes/' . $missing . '/');

        $this->waitForPath('/');
        $this->page->waitForFunction('document.getElementById("status").textContent.includes("Note not found")');
        $this->assertTrue($this->page->locator('#editor')->isHidden());
        $this->assertSame(self::$baseUrl . '/', $this->page->url());
    }

    public function testForeignNoteLinkShowsSameNotFound(): void
    {
        $bob = User::create('bob', 'pw');
        $foreign = Note::create(owner: $bob, title: 'Bobs', body: 'secret');
        $this->login();
        $this->page->waitForSelector('#tree .row, #tree .empty-tree', ['state' => 'attached']);

        $this->page->goto(self::$baseUrl . $this->noteUrl($foreign));

        $this->waitForPath('/');
        $this->page->waitForFunction('document.getElementById("status").textContent.includes("Note not found")');
        $this->assertTrue($this->page->locator('#editor')->isHidden());
        $this->assertStringNotContainsString('secret', (string) $this->page->evaluate('() => document.body.innerText'));
    }

    public function testTitleIsNotebookWithoutOpenNote(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->openApp();

        $this->assertSame('Notebook', $this->docTitle());
    }

    public function testTitleShowsOpenNoteTitle(): void
    {
        $a = Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->openApp();
        $this->openByClick('Alpha');

        $this->assertSame('Alpha' . self::TITLE_SUFFIX, $this->docTitle());
        $this->assertSame($this->noteUrl($a), $this->path());
    }

    public function testTitleFollowsTitleInputLive(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->openApp();
        $this->openByClick('Alpha');

        $this->page->fill('#title', 'Renamed draft');

        $this->page->waitForFunction('document.title === "Renamed draft – Notebook"');
        $this->assertSame('Renamed draft' . self::TITLE_SUFFIX, $this->docTitle());
    }

    public function testEmptyTitleShowsUntitled(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->openApp();
        $this->openByClick('Alpha');

        $this->page->fill('#title', '');

        $this->page->waitForFunction('document.title === "Untitled – Notebook"');
        $this->assertSame('Untitled' . self::TITLE_SUFFIX, $this->docTitle());
    }

    public function testCreatingNotePushesItsUrl(): void
    {
        $this->openApp();
        $before = $this->historyLength();

        $this->page->click('#btn-new-note');
        $this->waitForEditor();
        $this->page->waitForFunction('/^\/notes\/[0-9a-f-]{36}\/$/.test(location.pathname)');

        $this->assertSame($before + 1, $this->historyLength());
        $this->assertSame(1, Note::count(pk: $this->openedId()));
    }

    public function testDeletingOpenNoteReplacesUrlWithRoot(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        Note::create(owner: $this->user, title: 'Beta', body: 'b');
        $this->openApp();
        $this->openByClick('Alpha');
        $this->openByClick('Beta');
        $this->page->waitForFunction('location.pathname.startsWith("/notes/")');
        $this->row('Beta')->click();
        $before = $this->historyLength();

        $this->page->click('#btn-delete');
        $this->waitForPath('/');

        $this->assertSame($before, $this->historyLength());
        $this->assertTrue($this->page->locator('#editor')->isHidden());
    }

    public function testBackWithUnsavedEditsCancelRestoresUrlAndEdits(): void
    {
        $a = Note::create(owner: $this->user, title: 'Alpha', body: 'alpha body');
        $b = Note::create(owner: $this->user, title: 'Beta', body: 'beta body');
        $this->openApp();
        $this->openByClick('Alpha');
        $this->openByClick('Beta');
        $this->page->fill('#body', 'beta unsaved');
        $this->dialogs = [];
        $this->dialogAccept = false;
        $before = $this->historyLength();

        $this->page->page->goBack();
        $this->waitForConfirm();
        $this->page->waitForTimeout(self::DEBOUNCE_MS);

        $this->assertContains('confirm', $this->dialogTypes());
        $this->waitForPath($this->noteUrl($b));
        $this->assertSame('Beta', $this->page->inputValue('#title'));
        $this->assertSame('beta unsaved', $this->bodyText());
        $this->page->settle();
        $this->assertSame($before, $this->historyLength(), 'cancelled back must not add a history entry');

        $this->dialogs = [];
        $this->dialogAccept = true;
        $this->page->page->goBack();
        $this->waitForPath($this->noteUrl($a));
        $this->waitForTitleField('Alpha');
        $this->assertSame('alpha body', $this->bodyText());
    }

    public function testBackWithUnsavedEditsAcceptDiscardsAndNavigates(): void
    {
        $a = Note::create(owner: $this->user, title: 'Alpha', body: 'alpha body');
        $b = Note::create(owner: $this->user, title: 'Beta', body: 'beta body');
        $this->openApp();
        $this->openByClick('Alpha');
        $this->openByClick('Beta');
        $this->page->fill('#body', 'beta unsaved');
        $this->dialogs = [];
        $this->dialogAccept = true;

        $this->page->page->goBack();

        $this->waitForPath($this->noteUrl($a));
        $this->waitForTitleField('Alpha');
        $this->assertContains('confirm', $this->dialogTypes());
        $this->assertSame('alpha body', $this->bodyText());
        $this->assertSame('beta body', Note::get(pk: $b->id)->body);
    }

    public function testAnonymousDeepLinkRedirectsToLoginAndOpensNoteAfterLogin(): void
    {
        $a = Note::create(owner: $this->user, title: 'Alpha', body: 'after login');

        $this->page->goto(self::$baseUrl . $this->noteUrl($a));
        $this->page->waitForSelector('#id_username');
        $this->assertStringContainsString('/accounts/login/', $this->page->url());
        $this->assertStringContainsString('next=', $this->page->url());

        $this->page->fill('#id_username', 'alice');
        $this->page->fill('#id_password', 'pw');
        $this->page->click('button[type=submit]');

        $this->waitForEditor();
        $this->waitForPath($this->noteUrl($a));
        $this->assertSame('Alpha', $this->page->inputValue('#title'));
        $this->assertSame('after login', $this->bodyText());
    }

    public function testCompactOpenNoteClosesOverlayAndOverlayAddsNoEntry(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $this->page->page->setViewportSize(600, 800);
        $this->openApp();
        $before = $this->historyLength();

        $this->page->click('#btn-sidebar');
        $this->assertSame($before, $this->historyLength());

        $this->row('Alpha')->click();
        $this->waitForEditor();
        $this->page->waitForFunction('document.getElementById("sidebar-backdrop").hidden === true');

        $this->assertSame($before + 1, $this->historyLength());
    }

    /** Stable uuid for a note that does not exist. */
    private static function uuid(): string
    {
        return '00000000-0000-4000-8000-000000000000';
    }
}
