<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

use Notebook\Sessions;

/** The login form's "Keep me logged in" checkbox decides whether the session cookie survives the browser. */
final class RememberMeUiTest extends UiTestCase
{
    private function sessionCookie(): array
    {
        $cookies = array_values(array_filter(
            $this->context->cookies(),
            static fn (array $c): bool => $c['name'] === Sessions::COOKIE,
        ));
        $this->assertCount(1, $cookies, 'exactly one session cookie after login');
        return $cookies[0];
    }

    public function testCheckboxIsUncheckedByDefault(): void
    {
        $this->page->goto(self::$baseUrl . '/accounts/login/');

        $this->assertSame('Keep me logged in', trim($this->page->locator('label[for=id_remember]')->innerText()));
        $this->assertFalse($this->page->locator('#id_remember')->isChecked());
    }

    public function testCheckedLoginSetsCookieExpiringInAboutNinetyDays(): void
    {
        $this->page->goto(self::$baseUrl . '/accounts/login/');
        $this->page->fill('#id_username', 'alice');
        $this->page->fill('#id_password', 'pw');
        $this->page->locator('#id_remember')->check();
        $this->page->click('button[type=submit]');
        $this->page->waitForSelector('#tree .row, #tree .empty-tree');

        $expires = (float) $this->sessionCookie()['expires'];
        $days = ($expires - time()) / 86400;
        $this->assertGreaterThan(89, $days, 'remembered cookie must expire about 90 days ahead');
        $this->assertLessThan(91, $days);
    }

    public function testUncheckedLoginSetsSessionCookieWithoutExpiry(): void
    {
        $this->page->goto(self::$baseUrl . '/accounts/login/');
        $this->page->fill('#id_username', 'alice');
        $this->page->fill('#id_password', 'pw');
        $this->page->click('button[type=submit]');
        $this->page->waitForSelector('#tree .row, #tree .empty-tree');

        $this->assertSame(-1.0, (float) $this->sessionCookie()['expires']);
    }
}
