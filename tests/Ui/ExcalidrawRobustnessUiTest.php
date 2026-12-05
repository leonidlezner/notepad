<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/** A stored body the server accepts but Excalidraw cannot load must not break the page (point 11). */
final class ExcalidrawRobustnessUiTest extends ExcalidrawUiTestCase
{
    private const BROKEN = '{"type":"excalidraw","elements":"x"}';

    public function testBrokenSceneReportsErrorAndKeepsOpenDocument(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        Note::create(owner: $this->user, title: 'Broken', body: self::BROKEN, type: 'excalidraw');
        $this->openApp();
        $this->row('Alpha')->click();
        $this->page->waitForFunction('document.getElementById("title").value === "Alpha"');

        $this->row('Broken')->click();
        $this->page->waitForFunction('document.getElementById("status").textContent === "Could not open this drawing"');

        $this->assertTrue($this->hasClass($this->page->locator('#status'), 'error'));
        $this->assertSame('Alpha', $this->page->inputValue('#title'));
        $this->assertSame([], $this->page->pageErrors());
        $this->row('Alpha')->click();
        $this->assertTrue($this->isSelected('Alpha'));
    }

    public function testFreshLoadOfBrokenSceneReportsErrorWithoutPageErrors(): void
    {
        Note::create(owner: $this->user, title: 'Alpha', body: 'a');
        $broken = Note::create(owner: $this->user, title: 'Broken', body: self::BROKEN, type: 'excalidraw');
        $this->openApp();

        $this->page->goto(self::$baseUrl . '/notes/' . $broken->id . '/');
        $this->page->waitForFunction('document.getElementById("status").textContent === "Could not open this drawing"');

        $this->assertSame(1, $this->row('Alpha')->count());
        $this->assertSame([], $this->page->pageErrors());
    }
}
