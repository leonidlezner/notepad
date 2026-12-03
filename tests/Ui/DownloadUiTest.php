<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

final class DownloadUiTest extends UiTestCase
{
    private function openNote(string $title = 'Old', string $body = 'old'): Note
    {
        $note = Note::create(owner: $this->user, title: $title, body: $body);
        $this->openApp();
        $this->row($title)->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        return $note;
    }

    /**
     * The library has no download API, so the init script of UiTestCase records client-side
     * downloads (anchor with a download attribute) in window.__downloads.
     *
     * @return array{0: string, 1: string} file name, content
     */
    private function downloadText(): array
    {
        $this->page->evaluate('() => { window.__downloads = []; }');
        $this->page->click('#btn-download');
        $this->page->waitForFunction('window.__downloads.length === 1');
        $download = $this->page->evaluate('() => window.__downloads[0]');
        return [$download['name'], $download['text']];
    }

    public function testDownloadButtonIsIconOnlyAfterSaveWithLabels(): void
    {
        $this->openApp();
        $button = $this->page->locator('#btn-download');
        $this->assertGreaterThanOrEqual(1, $button->locator('svg')->count());
        $this->assertSame('', trim($button->innerText()));
        $this->assertSame('Download', $button->getAttribute('aria-label'));
        $this->assertSame('Download as Markdown', $button->getAttribute('title'));
        $this->assertTrue(
            $this->page->evaluate("() => document.getElementById('btn-download').previousElementSibling.id === 'btn-save'")
        );
    }

    public function testDownloadDisabledWithoutOpenNoteAndEnabledWithOne(): void
    {
        Note::create(owner: $this->user, title: 'N', body: 'x');
        $this->openApp();
        $this->assertTrue($this->page->locator('#btn-download')->isDisabled());
        $this->row('N')->click();
        $this->page->waitForSelector('#editor:not([hidden])');
        $this->assertTrue($this->page->locator('#btn-download')->isEnabled());
    }

    public function testDownloadSavesUnsavedEditorContentAndTitle(): void
    {
        $this->openNote('Old', 'old');
        $this->page->fill('#title', 'New');
        $this->page->fill('#body', "edited **body**\n\nline two");
        [$filename, $content] = $this->downloadText();
        $this->assertSame('New.md', $filename);
        $this->assertSame("edited **body**\n\nline two", $content);
    }

    public function testDownloadDoesNotAddTitleHeadingToBody(): void
    {
        $this->openNote('Meeting notes', 'just text');
        [$filename, $content] = $this->downloadText();
        $this->assertSame('Meeting notes.md', $filename);
        $this->assertSame('just text', $content);
    }

    public function testEmptyBodyDownloadsEmptyFile(): void
    {
        $this->openNote('E', '');
        [$filename, $content] = $this->downloadText();
        $this->assertSame('E.md', $filename);
        $this->assertSame('', $content);
    }

    public function testDownloadDoesNotSaveOrClearDirtyState(): void
    {
        $note = $this->openNote('Old', 'old');
        $this->page->fill('#body', 'changed');
        $this->waitForDraft();
        $this->downloadText();
        $this->assertTrue($this->page->locator('#btn-save')->isEnabled());
        $note->refreshFromDb();
        $this->assertSame('old', $note->body);
        $this->assertSame(1, $this->row('Old')->count());
        $this->assertGreaterThanOrEqual(1, count($this->draftKeys()));
    }

    public function testFilenameRules(): void
    {
        $cases = [
            ['a/b:c*d?e"f<g>h|i\\j', 'abcdefghij.md'],
            ['  Hello   World  ', 'Hello World.md'],
            ['Note.', 'Note.md'],
            ['...', 'Untitled.md'],
            ['???', 'Untitled.md'],
            ['con', '_con.md'],
            ['Café Ünï', 'Café Ünï.md'],
            ['Meeting notes', 'Meeting notes.md'],
            ["a\tb", 'a b.md'],
            [str_repeat('x', 300), str_repeat('x', 100) . '.md'],
        ];
        $this->openNote('Start', 'body');
        foreach ($cases as [$title, $expected]) {
            $this->page->fill('#title', $title);
            [$filename] = $this->downloadText();
            $this->assertSame($expected, $filename, 'title: ' . substr($title, 0, 40));
        }
    }

    public function testFilenameKeepsExistingExtension(): void
    {
        $this->checkFilenames([
            ['report.txt', 'report.txt'],
            ['notes.md', 'notes.md'],
            ['archive.tar.gz', 'archive.tar.gz'],
            ['v1.2', 'v1.2'],
            ['Notes.MD', 'Notes.MD'],
        ]);
    }

    public function testFilenameAddsMdWhenThereIsNoExtension(): void
    {
        $this->checkFilenames([
            ['Dr. Smith', 'Dr. Smith.md'],
            ['file.', 'file.md'],
            ['.gitignore', 'gitignore.md'],
            ['file.markdown', 'file.markdown.md'],
            ['con.txt', '_con.txt'],
            ['Meeting', 'Meeting.md'],
        ]);
    }

    /** @param list<array{0: string, 1: string}> $cases */
    private function checkFilenames(array $cases): void
    {
        $this->openNote('Start', 'body');
        foreach ($cases as [$title, $expected]) {
            $body = "body for {$title}\n\n- item";
            $this->page->fill('#title', $title);
            $this->page->fill('#body', $body);
            [$filename, $content] = $this->downloadText();
            $this->assertSame($expected, $filename, "title: $title");
            $this->assertSame($body, $content, "title: $title");
        }
    }
}
