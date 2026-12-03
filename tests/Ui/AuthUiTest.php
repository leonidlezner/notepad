<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

final class AuthUiTest extends UiTestCase
{
    public function testAnonymousUserIsSentToLogin(): void
    {
        $this->page->goto(self::$baseUrl . '/');
        $this->assertStringContainsString('/accounts/login/', $this->page->url());
    }

    public function testLoginShowsNotebook(): void
    {
        $this->openApp();
        $this->assertSame(self::$baseUrl . '/', $this->page->url());
        $this->assertTrue($this->page->locator('#btn-save')->isVisible());
        $this->assertSame('alice', $this->page->locator('#username')->innerText());
    }

    public function testEmptyNotebookShowsHint(): void
    {
        $this->openApp();
        $this->assertTrue($this->page->locator('#empty')->isVisible());
        $this->assertTrue($this->page->locator('#editor')->isHidden());
        $this->assertTrue($this->page->locator('#btn-save')->isDisabled());
    }

    public function testTreeShowsOnlyOwnNotes(): void
    {
        Note::create(owner: $this->user, title: 'Mine');
        $bob = User::create('bob', 'pw');
        Note::create(owner: $bob, title: 'Bobs');
        $this->openApp();
        $this->row('Mine')->waitFor();
        $this->assertSame(1, $this->row('Mine')->count());
        $this->assertSame(0, $this->row('Bobs')->count());
    }
}
