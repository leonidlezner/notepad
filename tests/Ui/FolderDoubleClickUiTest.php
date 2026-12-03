<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

class FolderDoubleClickUiTest extends UiTestCase
{
    // Real mouse events: two clicks in quick succession, like a user double-clicking.
    private function doubleClickName(string $text): void
    {
        [$x, $y] = $this->center($this->row($text)->locator('.label')->boundingBox());
        $this->page->mouse()->click($x, $y, ['clickCount' => 2, 'delay' => 80]);
    }

    public function testDoubleClickFolderNameTogglesOnceAndSelects(): void
    {
        $folder = Folder::create(owner: $this->user, name: 'F');
        Note::create(owner: $this->user, title: 'Inside', folder: $folder);
        $this->openApp();
        $this->assertSame(0, $this->row('Inside')->count());

        $this->doubleClickName('F');
        $this->row('Inside')->waitFor();
        $this->page->waitForTimeout(300);
        $this->assertSame(1, $this->row('Inside')->count());
        $this->assertTrue($this->isSelected('F'));

        $this->doubleClickName('F');
        $this->page->waitForFunction('document.querySelectorAll("#tree .row").length === 1');
        $this->page->waitForTimeout(300);
        $this->assertSame(0, $this->row('Inside')->count());
        $this->assertTrue($this->isSelected('F'));
    }
}
