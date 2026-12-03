<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

final class IconUiTest extends UiTestCase
{
    private const TOOLBAR = [
        ['#btn-save', 'Save'],
        ['#btn-new-note', 'New note'],
        ['#btn-new-folder', 'New folder'],
        ['#btn-rename', 'Rename'],
        ['#btn-delete', 'Delete'],
    ];

    public function testToolbarButtonsAreIconOnlyWithAriaLabels(): void
    {
        $this->openApp();
        foreach (self::TOOLBAR as [$selector, $label]) {
            $button = $this->page->locator($selector);
            $this->assertGreaterThanOrEqual(1, $button->locator('svg')->count(), $selector);
            $this->assertSame('', trim($button->innerText()), $selector);
            $this->assertSame($label, $button->getAttribute('aria-label'), $selector);
            $this->assertNotEmpty($button->getAttribute('title'), $selector);
        }
    }

    public function testLogoutButtonKeepsText(): void
    {
        $this->openApp();
        $this->assertSame('Log out', trim($this->page->locator('#logout-form button')->innerText()));
    }

    public function testFolderRowHasChevronAndFolderIcon(): void
    {
        Folder::create(owner: $this->user, name: 'F');
        $this->openApp();
        $row = $this->row('F');
        $this->assertSame(1, $row->locator('svg.icon-chevron')->count());
        $this->assertSame(1, $row->locator('svg.icon-folder')->count());
    }

    public function testFolderIconAndChevronChangeWhenExpanded(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        $row = $this->row('F');
        $this->assertSame(1, $row->locator('.icon-folder')->count());
        $this->assertSame(0, $row->locator('.icon-folder-open')->count());
        $this->assertSame(0, $row->locator('.icon-chevron.expanded')->count());
        $row->locator('.icon-chevron')->click();
        $this->page->waitForSelector('#tree .row:has-text("Inside")');
        $row = $this->row('F');
        $this->assertSame(1, $row->locator('.icon-folder-open')->count());
        $this->assertSame(0, $row->locator('.icon-folder')->count());
        $this->assertSame(1, $row->locator('.icon-chevron.expanded')->count());
    }

    public function testNoteRowHasNoteIcon(): void
    {
        Note::create(owner: $this->user, title: 'N');
        $this->openApp();
        $this->assertSame(1, $this->row('N')->locator('svg.icon-note')->count());
    }

    public function testRowTextHasNoEmojiOrArrows(): void
    {
        Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'N');
        $this->openApp();
        foreach (['F', 'N'] as $name) {
            $text = $this->row($name)->innerText();
            foreach (['▸', '▾', '📁', '📄'] as $char) {
                $this->assertStringNotContainsString($char, $text, $name);
            }
            $this->assertSame($name, trim($text));
        }
    }
}
