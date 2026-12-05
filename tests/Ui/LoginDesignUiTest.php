<?php

declare(strict_types=1);

namespace Notebook\Tests\Ui;

/** Visual contract of the redesigned login page: dark app design, card layout, focus, labels, mobile. */
final class LoginDesignUiTest extends UiTestCase
{
    private function openLogin(): void
    {
        $this->page->goto(self::$baseUrl . '/accounts/login/');
    }

    /** Computed style property of the first element matching $selector. */
    private function style(string $selector, string $prop): string
    {
        return (string) $this->page->evaluate(
            "([sel, prop]) => getComputedStyle(document.querySelector(sel))[prop]",
            [$selector, $prop],
        );
    }

    /** @return array{x: float, y: float, width: float, height: float} */
    private function rect(string $selector): array
    {
        return $this->page->evaluate(
            "(sel) => { const r = document.querySelector(sel).getBoundingClientRect(); return {x: r.x, y: r.y, width: r.width, height: r.height}; }",
            $selector,
        );
    }

    private function viewport(): array
    {
        return $this->page->evaluate('() => ({w: window.innerWidth, h: window.innerHeight})');
    }

    public function testBodyUsesAppBackground(): void
    {
        $this->openLogin();

        $this->assertSame('rgb(30, 30, 30)', $this->style('body', 'backgroundColor'));
    }

    public function testLoginCardIsDarkCenteredAndAtMost400Wide(): void
    {
        $this->page->page->setViewportSize(1280, 720);
        $this->openLogin();

        $this->assertSame('rgb(37, 37, 38)', $this->style('.login', 'backgroundColor'));
        $card = $this->rect('.login');
        $vp = $this->viewport();
        $this->assertLessThanOrEqual(400.5, $card['width']);
        $leftMargin = $card['x'];
        $rightMargin = $vp['w'] - ($card['x'] + $card['width']);
        $this->assertEqualsWithDelta($leftMargin, $rightMargin, 2.0, 'card must be horizontally centered');
        $topGap = $card['y'];
        $bottomGap = $vp['h'] - ($card['y'] + $card['height']);
        $this->assertEqualsWithDelta($topGap, $bottomGap, $vp['h'] * 0.25, 'card must be roughly vertically centered');
    }

    public function testInputsAreDarkWithLightTextAndNonDefaultBorder(): void
    {
        $this->openLogin();

        foreach (['#id_username', '#id_password'] as $input) {
            $this->assertSame('rgb(30, 30, 30)', $this->style($input, 'backgroundColor'), $input);
            $this->assertNotSame('rgb(0, 0, 0)', $this->style($input, 'color'), $input . ' text must not be black');
            $this->assertNotSame('inset', $this->style($input, 'borderTopStyle'), $input . ' must not use the default border');
        }
    }

    public function testFocusedInputShowsVisibleOutline(): void
    {
        $this->openLogin();

        $this->page->locator('#id_password')->focus();

        $this->assertNotSame('none', $this->style('#id_password', 'outlineStyle'));
        $this->assertNotSame('0px', $this->style('#id_password', 'outlineWidth'));
    }

    public function testSubmitButtonIsPrimaryAndFullWidthOfForm(): void
    {
        $this->openLogin();

        $this->assertSame('rgb(14, 99, 156)', $this->style('button[type=submit]', 'backgroundColor'));
        $button = $this->rect('button[type=submit]');
        $form = $this->rect('form');
        $this->assertEqualsWithDelta($form['width'], $button['width'], 1.0, 'button must span the form width');
    }

    public function testErrorTextIsRedOnDarkBackground(): void
    {
        $this->openLogin();
        $this->page->fill('#id_username', 'alice');
        $this->page->fill('#id_password', 'wrong-pass');
        $this->page->click('button[type=submit]');
        $this->page->waitForSelector('p.error');

        $this->assertSame('rgb(244, 135, 113)', $this->style('p.error', 'color'));
        $this->assertSame('alert', $this->page->locator('p.error')->getAttribute('role'));
        $this->assertSame(1, $this->page->locator('form p.error')->count());
    }

    public function testUsernameIsFocusedOnLoad(): void
    {
        $this->openLogin();

        $this->assertSame('id_username', $this->page->evaluate('() => document.activeElement.id'));
    }

    public function testClickingPasswordLabelFocusesPasswordInput(): void
    {
        $this->openLogin();

        $this->page->click('label[for=id_password]');

        $this->assertSame('id_password', $this->page->evaluate('() => document.activeElement.id'));
    }

    public function testEnterInPasswordLogsIn(): void
    {
        $this->openLogin();
        $this->page->fill('#id_username', 'alice');
        $this->page->fill('#id_password', 'pw');
        $this->page->locator('#id_password')->press('Enter');

        $this->page->waitForSelector('#tree .row, #tree .empty-tree');
        $this->assertSame(self::$baseUrl . '/', $this->page->url());
    }

    public function testLoginPageHasNoHorizontalOverflowOnPhoneViewport(): void
    {
        $this->page->page->setViewportSize(375, 667);
        $this->openLogin();

        $overflow = $this->page->evaluate(
            '() => document.documentElement.scrollWidth - window.innerWidth'
        );
        $this->assertLessThanOrEqual(0, $overflow);
        $card = $this->rect('.login');
        $this->assertGreaterThanOrEqual(0, $card['x']);
        $this->assertLessThanOrEqual(375, $card['x'] + $card['width']);
        $this->assertGreaterThanOrEqual(
            280,
            $this->rect('#id_password')['width'],
            'inputs stay usable on a phone',
        );
    }

    public function testStylesheetLoadsAndNoCspViolations(): void
    {
        $this->openLogin();
        $this->page->fill('#id_username', 'alice');
        $this->page->fill('#id_password', 'wrong-pass');
        $this->page->click('button[type=submit]');
        $this->page->waitForSelector('p.error');

        $loaded = $this->page->evaluate(
            "() => [...document.styleSheets].some(s => s.href && new URL(s.href).pathname.endsWith('/static/notes/style.css') && s.cssRules.length > 0)"
        );
        $this->assertTrue($loaded, 'style.css must be linked and parsed');

        $csp = array_filter(
            $this->page->page->consoleMessages(['filter' => 'all']),
            static fn ($m) => $m->type() === 'error' && str_contains($m->text(), 'Content Security Policy'),
        );
        $this->assertSame([], array_map(static fn ($m) => $m->text(), $csp));
    }
}
