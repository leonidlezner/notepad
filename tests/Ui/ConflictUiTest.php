<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

final class ConflictUiTest extends UiTestCase
{
    private function changeOnServer(Note $note): void
    {
        $note->refreshFromDb();
        $note->title = 'Changed elsewhere';
        $note->body = 'elsewhere';
        $note->save();
    }

    public function testConflictWarningAndOverwrite(): void
    {
        $note = Note::create(owner: $this->user, title: 'T', body: 'orig');
        $this->openApp();
        $this->row('T')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->changeOnServer($note);
        $this->page->fill('#body', 'mine');
        $this->page->click('#btn-save');
        $this->page->waitForFunction("document.getElementById('btn-save').disabled");
        $this->assertStringContainsString('changed on the server', $this->lastDialogMessage());
        $note->refreshFromDb();
        $this->assertSame('mine', $note->body);
    }

    public function testConflictCancelKeepsServerVersionAndLocalEdit(): void
    {
        $note = Note::create(owner: $this->user, title: 'T', body: 'orig');
        $this->openApp();
        $this->row('T')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->changeOnServer($note);
        $this->page->fill('#body', 'mine');
        $this->dialogAccept = false;
        $this->page->click('#btn-save');
        $this->page->waitForFunction(
            "document.getElementById('status').textContent.startsWith('Not saved')"
        );
        $note->refreshFromDb();
        $this->assertSame('elsewhere', $note->body);
        $this->assertSame('mine', $this->bodyText());
        $this->assertTrue($this->page->locator('#btn-save')->isEnabled());
    }
}
