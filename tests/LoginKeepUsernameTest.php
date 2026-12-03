<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * After a failed or locked login the username input keeps the submitted name (trimmed, escaped,
 * only if it satisfies the username rule), the password input is never prefilled, and autofocus
 * moves from the username input to the password input when the username is prefilled.
 */
final class LoginKeepUsernameTest extends AppTestCase
{
    private const WRONG = 'Please enter a correct username and password.';
    private const LOCKED = 'Too many failed attempts';
    private const WRONG_PASSWORD = 'wrong-pass-xyz';

    public function testUsernameIsKeptAfterWrongPassword(): void
    {
        $this->createUser('alice', 'secret-pass');

        $response = $this->attemptLogin($this->makeApp(), null, 'alice', self::WRONG_PASSWORD);

        $this->assertSame(200, $response->status());
        $this->assertStringContainsString(self::WRONG, $response->body());
        $this->assertSame('alice', $this->inputValue($response->body(), 'id_username'));
    }

    public function testUsernameIsKeptAfterLockout(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        [, $cookie] = $this->loginPage($app, null);
        for ($i = 0; $i < 5; $i++) {
            $this->attemptLogin($app, $cookie, 'alice', self::WRONG_PASSWORD);
        }

        $response = $this->attemptLogin($app, $cookie, 'alice', self::WRONG_PASSWORD);

        $this->assertSame(429, $response->status());
        $this->assertStringContainsString(self::LOCKED, $response->body());
        $this->assertSame('alice', $this->inputValue($response->body(), 'id_username'));
    }

    public function testCaseIsPreservedAsTyped(): void
    {
        $this->createUser('alice', 'secret-pass');

        $response = $this->attemptLogin($this->makeApp(), null, 'Alice', self::WRONG_PASSWORD);

        $this->assertSame('Alice', $this->inputValue($response->body(), 'id_username'));
    }

    public function testSubmittedNameIsTrimmed(): void
    {
        $this->createUser('alice', 'secret-pass');

        $response = $this->attemptLogin($this->makeApp(), null, "  alice \t", self::WRONG_PASSWORD);

        $this->assertSame('alice', $this->inputValue($response->body(), 'id_username'));
    }

    public function testXssUsernameIsEscapedNotEchoedRaw(): void
    {
        $name = '"><script>alert(1)</script>';

        $response = $this->attemptLogin($this->makeApp(), null, $name, self::WRONG_PASSWORD);
        $body = $response->body();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $body);
        $this->assertStringNotContainsString('"><script>', $body);
        $this->assertSame(
            '&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;',
            $this->inputValue($body, 'id_username'),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function ruleBreakingNames(): iterable
    {
        yield 'control character' => ["al\x01ice"];
        yield 'zero-width space' => ["ali\u{200B}ce"];
        yield 'over 150 characters' => [str_repeat('a', 151)];
        yield 'invalid UTF-8' => ["alice\xff"];
    }

    #[DataProvider('ruleBreakingNames')]
    public function testRuleBreakingNameIsNotEchoed(string $name): void
    {
        $response = $this->attemptLogin($this->makeApp(), null, $name, self::WRONG_PASSWORD);
        $body = $response->body();

        $this->assertStringContainsString(self::WRONG, $body);
        $value = $this->inputValue($body, 'id_username');
        $this->assertSame('', $value, 'a name breaking the username rule must not be echoed');
        $this->assertStringNotContainsString($name, $body);
    }

    public function testPasswordInputNeverHasValueAfterFailure(): void
    {
        $this->createUser('alice', 'secret-pass');

        $body = $this->attemptLogin($this->makeApp(), null, 'alice', self::WRONG_PASSWORD)->body();

        $this->assertStringNotContainsString('value="' . self::WRONG_PASSWORD . '"', $body);
        $this->assertStringNotContainsString(self::WRONG_PASSWORD, $body);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*id="id_password"[^>]*\bvalue=/', $body);
    }

    public function testPasswordInputNeverHasValueOnFirstVisit(): void
    {
        $body = $this->loginPage($this->makeApp(), null)[0]->body();

        $this->assertDoesNotMatchRegularExpression('/<input[^>]*id="id_password"[^>]*\bvalue=/', $body);
    }

    public function testFirstVisitAutofocusesUsernameOnly(): void
    {
        $body = $this->loginPage($this->makeApp(), null)[0]->body();

        $this->assertSame(1, substr_count($body, 'autofocus'));
        $this->assertMatchesRegularExpression('/<input[^>]*id="id_username"[^>]*\bautofocus\b/', $body);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*id="id_password"[^>]*\bautofocus\b/', $body);
    }

    public function testAfterFailureAutofocusMovesToPasswordOnly(): void
    {
        $this->createUser('alice', 'secret-pass');

        $body = $this->attemptLogin($this->makeApp(), null, 'alice', self::WRONG_PASSWORD)->body();

        $this->assertSame(1, substr_count($body, 'autofocus'), 'exactly one autofocus attribute');
        $this->assertMatchesRegularExpression('/<input[^>]*id="id_password"[^>]*\bautofocus\b/', $body);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*id="id_username"[^>]*\bautofocus\b/', $body);
    }

    public function testAfterLockoutAutofocusMovesToPasswordOnly(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        [, $cookie] = $this->loginPage($app, null);
        for ($i = 0; $i < 5; $i++) {
            $this->attemptLogin($app, $cookie, 'alice', self::WRONG_PASSWORD);
        }

        $body = $this->attemptLogin($app, $cookie, 'alice', self::WRONG_PASSWORD)->body();

        $this->assertSame(1, substr_count($body, 'autofocus'), 'exactly one autofocus attribute');
        $this->assertMatchesRegularExpression('/<input[^>]*id="id_password"[^>]*\bautofocus\b/', $body);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*id="id_username"[^>]*\bautofocus\b/', $body);
    }

    public function testPlainGetNeverPrefillsUsername(): void
    {
        $response = $this->makeApp()->handle($this->get('/accounts/login/', null, ['username' => 'alice']));

        $this->assertSame(200, $response->status());
        $this->assertSame('', $this->inputValue($response->body(), 'id_username'));
        $this->assertMatchesRegularExpression('/<input[^>]*id="id_username"[^>]*\bautofocus\b/', $response->body());
    }

    public function testNextHiddenFieldStillWorksAfterFailure(): void
    {
        $this->createUser('alice', 'secret-pass');

        $body = $this->attemptLogin($this->makeApp(), null, 'alice', self::WRONG_PASSWORD, '/notes/1')->body();

        $form = $this->between($body, '<form', '</form>');
        $this->assertMatchesRegularExpression('/<input[^>]*type="hidden"[^>]*name="next"[^>]*value="\/notes\/1"[^>]*>/', $form);
    }

    /** Value attribute of the input with the given id ('' when absent). */
    private function inputValue(string $html, string $id): string
    {
        $found = preg_match('/<input[^>]*id="' . preg_quote($id, '/') . '"[^>]*>/', $html, $tag);
        $this->assertSame(1, $found, "missing input #$id");
        return preg_match('/\svalue="([^"]*)"/', $tag[0], $m) ? $m[1] : '';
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
