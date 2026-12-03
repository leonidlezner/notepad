<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/** After a failed login the username stays filled, the password is empty and focused, and a retry logs in. */
final class LoginKeepUsernameUiTest extends UiTestCase
{
    public function testFailedLoginKeepsUsernameAndFocusesEmptyPassword(): void
    {
        $this->page->goto(self::$baseUrl . '/accounts/login/');
        $this->page->fill('#id_username', 'alice');
        $this->page->fill('#id_password', 'wrong-pass');
        $this->page->click('button[type=submit]');
        $this->page->waitForSelector('p.error');

        $this->assertSame('alice', $this->page->locator('#id_username')->inputValue());
        $this->assertSame('', $this->page->locator('#id_password')->inputValue());
        $this->assertSame('id_password', $this->page->evaluate('() => document.activeElement.id'));
    }

    public function testRetryWithEnterInPasswordLogsIn(): void
    {
        $this->page->goto(self::$baseUrl . '/accounts/login/');
        $this->page->fill('#id_username', 'alice');
        $this->page->fill('#id_password', 'wrong-pass');
        $this->page->click('button[type=submit]');
        $this->page->waitForSelector('p.error');

        $this->assertSame('alice', $this->page->locator('#id_username')->inputValue(), 'username must be kept for the retry');
        $this->page->fill('#id_password', 'pw');
        $this->page->locator('#id_password')->press('Enter');

        $this->page->waitForSelector('#tree .row, #tree .empty-tree');
        $this->assertSame(self::$baseUrl . '/', $this->page->url());
    }
}
