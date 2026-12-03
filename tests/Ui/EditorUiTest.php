<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

final class EditorUiTest extends UiTestCase
{
    public function testNewNoteIsCreatedOnServerAndOpened(): void
    {
        $this->openApp();
        $this->page->click('#btn-new-note');
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->assertSame('Untitled', $this->page->inputValue('#title'));
        $this->assertSame(1, Note::count());
        $this->assertSame(1, $this->row('Untitled')->count());
    }

    public function testOpenNoteFromTree(): void
    {
        Note::create(owner: $this->user, title: 'Hello', body: "# Heading\n\ntext");
        $this->openApp();
        $this->row('Hello')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->assertSame('Hello', $this->page->inputValue('#title'));
        $this->assertSame("# Heading\n\ntext", $this->bodyText());
        $this->assertSame('Heading', $this->page->locator('#preview h1')->innerText());
    }

    public function testLivePreviewUpdatesWhileTyping(): void
    {
        Note::create(owner: $this->user, title: 'N');
        $this->openApp();
        $this->row('N')->click();
        $this->page->fill('#body', '**bold** text');
        $this->assertSame('bold', $this->page->locator('#preview strong')->innerText());
    }

    public function testPreviewSanitizesHtml(): void
    {
        Note::create(owner: $this->user, title: 'N');
        $this->openApp();
        $this->page->evaluate('() => { window.xss = false; }');
        $this->row('N')->click();
        $this->page->fill(
            '#body',
            '<img src=x onerror="window.xss=true"><script>window.xss=true</script>'
            . '<a href="javascript:window.xss=true">link</a>',
        );
        $this->page->waitForTimeout(300);
        $this->assertFalse($this->page->evaluate('() => window.xss'));
        $this->assertSame(0, $this->page->locator('#preview script')->count());
        $this->assertSame(0, $this->page->locator('#preview [onerror]')->count());
        $href = $this->page->locator('#preview a')->first()->getAttribute('href');
        $this->assertFalse($href && str_starts_with($href, 'javascript:'));
    }

    public function testTreeDoesNotRenderHtmlInTitles(): void
    {
        Note::create(owner: $this->user, title: '<b>bold</b>');
        $this->openApp();
        $this->assertSame(0, $this->page->locator('#tree b')->count());
        $this->assertSame(1, $this->row('<b>bold</b>')->count());
    }

    public function testSaveButtonEnabledOnlyWhenDirtyAndSavesTitleAndBody(): void
    {
        $note = Note::create(owner: $this->user, title: 'Old', body: 'old');
        $this->openApp();
        $this->row('Old')->click();
        $this->assertTrue($this->page->locator('#btn-save')->isDisabled());
        $this->page->fill('#title', 'New title');
        $this->page->fill('#body', 'new body');
        $this->assertTrue($this->page->locator('#btn-save')->isEnabled());
        $this->page->click('#btn-save');
        $this->page->waitForFunction("document.getElementById('btn-save').disabled");
        $note->refreshFromDb();
        $this->assertSame(['New title', 'new body'], [$note->title, $note->body]);
        $this->assertSame('Saved', $this->statusText());
        $this->assertSame(1, $this->row('New title')->count());
        $this->assertSame([], $this->draftKeys());
    }

    public function testCtrlSSaves(): void
    {
        $note = Note::create(owner: $this->user, title: 'T', body: '');
        $this->openApp();
        $this->row('T')->click();
        $this->page->fill('#body', 'via shortcut');
        $this->page->locator('#body')->press('Control+s');
        $this->page->waitForFunction("document.getElementById('btn-save').disabled");
        $note->refreshFromDb();
        $this->assertSame('via shortcut', $note->body);
    }

    public function testBlankTitleSavedAsUntitled(): void
    {
        $note = Note::create(owner: $this->user, title: 'T');
        $this->openApp();
        $this->row('T')->click();
        $this->page->fill('#title', '   ');
        $this->page->click('#btn-save');
        $this->page->waitForFunction("document.getElementById('title').value === 'Untitled'");
        $note->refreshFromDb();
        $this->assertSame('Untitled', $note->title);
    }
}
