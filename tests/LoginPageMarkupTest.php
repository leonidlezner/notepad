<?php

declare(strict_types=1);

namespace Notebook\Tests;

/**
 * Markup contract of the redesigned login page (templates/login.php): app stylesheet, responsive
 * viewport, labels, card container, decorative logo and error markup. No inline styles or scripts (CSP).
 */
final class LoginPageMarkupTest extends AppTestCase
{
    private const LOCKED = 'Too many failed attempts';
    private const WRONG = 'Please enter a correct username and password.';

    public function testLoginPageLinksAppStylesheet(): void
    {
        $html = $this->loginPage($this->makeApp(), null)[0]->body();

        $this->assertMatchesRegularExpression(
            '/<link[^>]*rel="stylesheet"[^>]*href="\/static\/notes\/style\.css(\?v=\d+)?"[^>]*>|<link[^>]*href="\/static\/notes\/style\.css(\?v=\d+)?"[^>]*rel="stylesheet"[^>]*>/',
            $html,
        );
    }

    public function testLoginPageHasResponsiveViewportMeta(): void
    {
        $html = $this->loginPage($this->makeApp(), null)[0]->body();

        $this->assertStringContainsString('<meta name="viewport" content="width=device-width, initial-scale=1">', $html);
    }

    public function testLoginPageTitleMentionsLogInAndNotebook(): void
    {
        $html = $this->loginPage($this->makeApp(), null)[0]->body();

        $this->assertMatchesRegularExpression('/<title>[^<]*Log in[^<]*<\/title>/', $html);
        $this->assertMatchesRegularExpression('/<title>[^<]*Notebook[^<]*<\/title>/', $html);
    }

    public function testLabelsAreLinkedToInputsWithoutColon(): void
    {
        $html = $this->loginPage($this->makeApp(), null)[0]->body();

        $this->assertStringContainsString('<label for="id_username">Username</label>', $html);
        $this->assertStringContainsString('<label for="id_password">Password</label>', $html);
        $this->assertStringNotContainsString('Username:</label>', $html);
        $this->assertStringNotContainsString('Password:</label>', $html);
    }

    public function testInputsKeepIdsNamesTypesAndAttributes(): void
    {
        $html = $this->loginPage($this->makeApp(), null)[0]->body();

        $this->assertMatchesRegularExpression('/<input[^>]*id="id_username"[^>]*name="username"[^>]*type="text"[^>]*>/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*id="id_username"[^>]*autocomplete="username"[^>]*autofocus[^>]*required[^>]*>/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*id="id_password"[^>]*name="password"[^>]*type="password"[^>]*>/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*id="id_password"[^>]*autocomplete="current-password"[^>]*required[^>]*>/', $html);
    }

    public function testHeadingAndSubtitle(): void
    {
        $html = $this->loginPage($this->makeApp(), null)[0]->body();

        $this->assertStringContainsString('<h1>Notebook</h1>', $html);
        $this->assertMatchesRegularExpression('/<p[^>]*>\s*Log in to continue\s*<\/p>/', $html);
    }

    public function testDecorativeLogoIsHiddenFromAssistiveTech(): void
    {
        $html = $this->loginPage($this->makeApp(), null)[0]->body();

        $this->assertMatchesRegularExpression('/<svg[^>]*aria-hidden="true"[^>]*>/', $html);
    }

    public function testCardContainerWrapsTheForm(): void
    {
        $html = $this->loginPage($this->makeApp(), null)[0]->body();

        $this->assertMatchesRegularExpression('/<main[^>]*class="[^"]*\blogin\b[^"]*"/', $html);
        $card = $this->between($html, '<main', '</main>');
        $this->assertStringContainsString('<form method="post"', $card);
        $this->assertStringContainsString('<h1>Notebook</h1>', $card);
    }

    public function testSubmitButtonIsPrimaryInsideForm(): void
    {
        $html = $this->loginPage($this->makeApp(), null)[0]->body();

        $form = $this->between($html, '<form', '</form>');
        $this->assertMatchesRegularExpression('/<button[^>]*type="submit"[^>]*>Log in<\/button>/', $form);
    }

    public function testHiddenCsrfAndNextFieldsAreKept(): void
    {
        $html = $this->loginPage($this->makeApp(), null)[0]->body();

        $form = $this->between($html, '<form', '</form>');
        $this->assertMatchesRegularExpression('/<input[^>]*type="hidden"[^>]*name="csrf_token"[^>]*>/', $form);
        $this->assertMatchesRegularExpression('/<input[^>]*type="hidden"[^>]*name="next"[^>]*>/', $form);
    }

    public function testNoInlineStylesOrScripts(): void
    {
        $html = $this->loginPage($this->makeApp(), null)[0]->body();

        $this->assertStringNotContainsString('style=', $html);
        $this->assertStringNotContainsString('<script', $html);
    }

    public function testFailedLoginRendersErrorAlertInsideForm(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');

        $html = $this->attemptLogin($app, null, 'alice', 'wrong-pass')->body();

        $form = $this->between($html, '<form', '</form>');
        $this->assertStringContainsString('<p class="error" role="alert">' . self::WRONG . '</p>', $form);
        $this->assertLessThan(
            strpos($form, 'name="username"'),
            strpos($form, 'class="error"'),
            'error must render above the fields',
        );
    }

    public function testLockedPageRendersErrorAlertInsideForm(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        [, $cookie] = $this->loginPage($app, null);
        for ($i = 0; $i < 5; $i++) {
            $this->attemptLogin($app, $cookie, 'alice', 'wrong-pass');
        }

        $response = $this->attemptLogin($app, $cookie, 'alice', 'wrong-pass');

        $this->assertSame(429, $response->status());
        $form = $this->between($response->body(), '<form', '</form>');
        $this->assertMatchesRegularExpression(
            '/<p class="error" role="alert">[^<]*' . preg_quote(self::LOCKED, '/') . '[^<]*<\/p>/',
            $form,
        );
    }

    public function testNextParameterIsEscapedInHiddenField(): void
    {
        $response = $this->makeApp()->handle($this->get('/accounts/login/', null, ['next' => '"><svg onload=x>']));

        $this->assertStringNotContainsString('<svg onload=x>', $response->body());
        $this->assertStringContainsString('&quot;&gt;&lt;svg onload=x&gt;', $response->body());
    }

    private function between(string $html, string $start, string $end): string
    {
        $from = strpos($html, $start);
        $this->assertNotFalse($from, "missing $start");
        $to = strpos($html, $end, $from);
        $this->assertNotFalse($to, "missing $end");
        return substr($html, $from, $to - $from + strlen($end));
    }
}
