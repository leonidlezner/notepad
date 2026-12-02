<?php

declare(strict_types=1);

namespace Notebook\Tests;

use PHPUnit\Framework\Attributes\DataProvider;

final class LoginTest extends AppTestCase
{
    public function testLoginPageRendersForm(): void
    {
        $app = $this->makeApp();

        [$response, $cookie, $csrf] = $this->loginPage($app, null);

        $html = $response->body();
        $this->assertSame(200, $response->status());
        $this->assertStringContainsString('<form method="post"', $html);
        $this->assertStringContainsString('id="id_username" name="username"', $html);
        $this->assertStringContainsString('id="id_password" name="password" type="password"', $html);
        $this->assertStringContainsString('<button type="submit"', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*name="csrf_token"[^>]*>/', $html);
        $this->assertSame($this->csrfFor($cookie), $csrf);
    }

    public function testLoginPageEscapesNextParameter(): void
    {
        $app = $this->makeApp();

        $response = $app->handle($this->get('/accounts/login/', null, ['next' => '"><script>alert(1)</script>']));

        $this->assertStringNotContainsString('<script>alert(1)</script>', $response->body());
        $this->assertStringContainsString('&lt;script&gt;', $response->body());
    }

    public function testPostWithoutCsrfIsForbidden(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        [, $cookie] = $this->loginPage($app, null);

        $response = $app->handle($this->postForm('/accounts/login/', [
            'username' => 'alice',
            'password' => 'secret-pass',
        ], $cookie));

        $this->assertSame(403, $response->status());
        $this->assertNull($this->sessionRow($cookie)['user_id']);
    }

    public function testPostWithWrongCsrfIsForbidden(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        [, $cookie] = $this->loginPage($app, null);

        $response = $app->handle($this->postForm('/accounts/login/', [
            'username' => 'alice',
            'password' => 'secret-pass',
            'csrf_token' => str_repeat('0', 64),
        ], $cookie));

        $this->assertSame(403, $response->status());
        $this->assertNull($this->sessionRow($cookie)['user_id']);
    }

    public function testWrongPasswordRerendersWithErrorAndDoesNotLogIn(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');

        $response = $this->attemptLogin($app, null, 'alice', 'wrong-pass');

        $this->assertSame(200, $response->status());
        $this->assertStringContainsString('Please enter a correct username and password.', $response->body());
        $this->assertNull($response->header('Location'));
    }

    public function testUnknownUserShowsSameError(): void
    {
        $app = $this->makeApp();

        $response = $this->attemptLogin($app, null, 'nobody', 'secret-pass');

        $this->assertSame(200, $response->status());
        $this->assertStringContainsString('Please enter a correct username and password.', $response->body());
    }

    public function testSuccessfulLoginRedirectsToRoot(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');

        $response = $this->attemptLogin($app, null, 'alice', 'secret-pass');

        $this->assertSame(302, $response->status());
        $this->assertSame('/', $response->header('Location'));
    }

    public function testSuccessfulLoginRedirectsToSafeNext(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');

        $response = $this->attemptLogin($app, null, 'alice', 'secret-pass', '/folder/page?x=1');

        $this->assertSame(302, $response->status());
        $this->assertSame('/folder/page?x=1', $response->header('Location'));
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeNextProvider(): iterable
    {
        yield 'absolute url' => ['https://evil.example/'];
        yield 'protocol relative' => ['//evil.example/'];
        yield 'backslash' => ['/\\evil.example'];
        yield 'javascript scheme' => ['javascript:alert(1)'];
        yield 'relative without slash' => ['evil'];
        yield 'empty' => [''];
    }

    #[DataProvider('unsafeNextProvider')]
    public function testUnsafeNextFallsBackToRoot(string $next): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');

        $response = $this->attemptLogin($app, null, 'alice', 'secret-pass', $next);

        $this->assertSame(302, $response->status());
        $this->assertSame('/', $response->header('Location'));
    }

    public function testSuccessfulLoginRegeneratesSessionId(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        [, $oldCookie, $csrf] = $this->loginPage($app, null);

        $response = $app->handle($this->postForm('/accounts/login/', [
            'username' => 'alice',
            'password' => 'secret-pass',
            'csrf_token' => $csrf,
        ], $oldCookie));

        $newCookie = $this->cookieFrom($response);
        $this->assertNotNull($newCookie);
        $this->assertNotSame($oldCookie, $newCookie);
        $this->assertNull($this->sessionRow($oldCookie), 'old session row must be gone');
        $row = $this->sessionRow($newCookie);
        $this->assertNotNull($row);
        $this->assertSame($this->createdUserId('alice'), (int) $row['user_id']);
    }

    public function testUsernameMatchIsCaseInsensitive(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');

        $response = $this->attemptLogin($app, null, 'ALICE', 'secret-pass');

        $this->assertSame(302, $response->status());
        $cookie = $this->cookieFrom($response);
        $this->assertNotNull($cookie);
        $this->assertSame($this->createdUserId('alice'), (int) $this->sessionRow($cookie)['user_id']);
    }

    private function createdUserId(string $username): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM users WHERE username = ?');
        $stmt->execute([$username]);
        return (int) $stmt->fetchColumn();
    }
}
