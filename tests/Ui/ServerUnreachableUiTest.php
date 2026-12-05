<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/**
 * When the API cannot be reached (network error, simulated with the browser context offline), every
 * action shows "Server not reachable" in #status as an error and throws nothing into the page.
 * Once the server is reachable again the next action works normally.
 */
final class ServerUnreachableUiTest extends UiTestCase
{
    private const UNREACHABLE = 'Server not reachable';

    private function goOffline(): void
    {
        $this->context->setOffline(true);
    }

    private function goOnline(): void
    {
        $this->context->setOffline(false);
    }

    private function waitForStatus(string $text, bool $error): void
    {
        $this->page->waitForFunction(
            "(() => { const s = document.getElementById('status');"
            . " return s.textContent === '{$text}' && s.classList.contains('error') === " . ($error ? 'true' : 'false') . '; })()'
        );
    }

    private function assertNoPageErrors(): void
    {
        $this->assertSame([], $this->page->pageErrors(), 'an unreachable server must not throw into the page');
    }

    private function openNoteWithBody(string $title, string $body): Note
    {
        $note = Note::create(owner: $this->user, title: $title, body: $body);
        $this->openApp();
        $this->row($title)->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        return $note;
    }

    public function testSaveOfDirtyNoteShowsServerNotReachable(): void
    {
        $note = $this->openNoteWithBody('T', 'server');
        $this->page->fill('#body', 'mine');
        $this->page->page->clearPageErrors();
        $this->goOffline();
        $this->page->click('#btn-save');
        $this->waitForStatus(self::UNREACHABLE, true);
        $this->assertNoPageErrors();
        $note->refreshFromDb();
        $this->assertSame('server', $note->body);
    }

    public function testSaveWorksAgainOnceServerIsReachable(): void
    {
        $note = $this->openNoteWithBody('T', 'server');
        $this->page->fill('#body', 'mine');
        $this->goOffline();
        $this->page->click('#btn-save');
        $this->waitForStatus(self::UNREACHABLE, true);
        $this->goOnline();
        $this->page->click('#btn-save');
        $this->waitForStatus('Saved', false);
        $note->refreshFromDb();
        $this->assertSame('mine', $note->body);
    }

    public function testNewNoteShowsServerNotReachable(): void
    {
        $this->openApp();
        $this->page->page->clearPageErrors();
        $this->goOffline();
        $this->page->click('#btn-new-note');
        $this->waitForStatus(self::UNREACHABLE, true);
        $this->assertNoPageErrors();
        $this->assertSame(0, Note::count());
    }

    public function testNewNoteWorksAgainOnceServerIsReachable(): void
    {
        $this->openApp();
        $this->goOffline();
        $this->page->click('#btn-new-note');
        $this->waitForStatus(self::UNREACHABLE, true);
        $this->goOnline();
        $this->page->click('#btn-new-note');
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->assertSame(1, Note::count());
        $this->assertSame(1, $this->row('Untitled')->count());
    }

    public function testNewFolderShowsServerNotReachable(): void
    {
        $this->openApp();
        $this->page->page->clearPageErrors();
        $this->promptAnswer = 'Docs';
        $this->goOffline();
        $this->page->click('#btn-new-folder');
        $this->waitForStatus(self::UNREACHABLE, true);
        $this->assertNoPageErrors();
        $this->assertSame(0, Folder::count());
    }

    public function testNewFolderWorksAgainOnceServerIsReachable(): void
    {
        $this->openApp();
        $this->promptAnswer = 'Docs';
        $this->goOffline();
        $this->page->click('#btn-new-folder');
        $this->waitForStatus(self::UNREACHABLE, true);
        $this->goOnline();
        $this->page->click('#btn-new-folder');
        $this->row('Docs')->waitFor();
        $this->assertSame(1, Folder::count());
    }

    public function testOpeningNoteShowsServerNotReachable(): void
    {
        Note::create(owner: $this->user, title: 'T', body: 'server');
        $this->openApp();
        $this->page->page->clearPageErrors();
        $this->goOffline();
        $this->row('T')->click();
        $this->waitForStatus(self::UNREACHABLE, true);
        $this->assertNoPageErrors();
        $this->assertSame(0, $this->page->locator('#editor:not([hidden])')->count());
    }

    public function testDeleteNoteShowsServerNotReachable(): void
    {
        $note = Note::create(owner: $this->user, title: 'T', body: 'server');
        $this->openApp();
        $this->row('T')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->page->page->clearPageErrors();
        $this->goOffline();
        $this->page->click('#btn-delete');
        $this->waitForStatus(self::UNREACHABLE, true);
        $this->assertNoPageErrors();
        $note->refreshFromDb();
        $this->assertSame('server', $note->body);
    }

    public function testDeleteWorksAgainOnceServerIsReachable(): void
    {
        Note::create(owner: $this->user, title: 'T', body: 'server');
        $this->openApp();
        $this->row('T')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->goOffline();
        $this->page->click('#btn-delete');
        $this->waitForStatus(self::UNREACHABLE, true);
        $this->goOnline();
        $this->page->click('#btn-delete');
        $this->page->waitForFunction('document.querySelectorAll("#tree .row").length === 0');
        $this->assertSame(0, Note::count(deleted_at: null));
        $this->assertSame(1, Note::count(binned: true));
    }
}
