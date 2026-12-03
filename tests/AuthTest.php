<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Auth;
use Notebook\Request;
use Notebook\Response;
use Notebook\Sessions;
use Notebook\UserRepository;

final class AuthTest extends AppTestCase
{
    private Auth $auth;
    private Sessions $sessions;
    private int $aliceId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sessions = new Sessions($this->pdo);
        $this->auth = new Auth($this->sessions, new UserRepository($this->pdo));
        $this->aliceId = (new UserRepository($this->pdo))->create('alice', 'secret-pass')['id'];
    }

    /** @return array{0: string, 1: array<string, mixed>} cookie and csrf-carrying session row for alice */
    private function loggedInSession(): array
    {
        [$cookie, $row] = $this->sessions->create($this->aliceId);
        return [$cookie, $this->sessionRow($cookie)];
    }

    private function request(string $method, string $path, ?string $cookie, ?string $csrf = null, string $body = '{}'): Request
    {
        $headers = ['Content-Type' => 'application/json'];
        if ($csrf !== null) {
            $headers['X-CSRF-Token'] = $csrf;
        }
        return new Request($method, $path, $headers, $body, [], $this->cookieArray($cookie), $this->server([]));
    }

    public function testAuthenticateWithoutSessionIs401Json(): void
    {
        $response = $this->auth->authenticate($this->request('GET', '/api/tree/', null));

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(401, $response->status());
        $this->assertSame(['error' => 'authentication required'], $response->decoded());
    }

    public function testAuthenticateWithUnknownCookieIs401(): void
    {
        $response = $this->auth->authenticate($this->request('GET', '/api/tree/', str_repeat('e', 64)));

        $this->assertSame(401, $response->status());
    }

    public function testAuthenticateWithAnonymousSessionIs401(): void
    {
        [$cookie] = $this->sessions->create(null);

        $response = $this->auth->authenticate($this->request('GET', '/api/tree/', $cookie));

        $this->assertSame(401, $response->status());
    }

    public function testAuthenticateWithExpiredSessionIs401(): void
    {
        [$cookie] = $this->sessions->create($this->aliceId);
        $this->expireSession($cookie, '15 DAY');

        $response = $this->auth->authenticate($this->request('GET', '/api/tree/', $cookie));

        $this->assertSame(401, $response->status());
    }

    public function testAuthenticateReturnsUserAndSessionForSafeMethodWithoutCsrf(): void
    {
        [$cookie] = $this->loggedInSession();

        $result = $this->auth->authenticate($this->request('GET', '/api/tree/', $cookie));

        $this->assertIsArray($result);
        $this->assertSame($this->aliceId, $result['user']['id']);
        $this->assertSame('alice', $result['user']['username']);
        $this->assertSame($this->csrfFor($cookie), $result['session']['csrf_token']);
    }

    public function testAuthenticateAcceptsCorrectCsrfHeaderForUnsafeMethod(): void
    {
        [$cookie, $row] = $this->loggedInSession();

        $result = $this->auth->authenticate($this->request('POST', '/api/folders/', $cookie, $row['csrf_token']));

        $this->assertIsArray($result);
        $this->assertSame('alice', $result['user']['username']);
    }

    public function testAuthenticateWrongCsrfOnApiPathIs403Json(): void
    {
        [$cookie] = $this->loggedInSession();

        $response = $this->auth->authenticate($this->request('POST', '/api/folders/', $cookie, str_repeat('0', 64)));

        $this->assertSame(403, $response->status());
        $this->assertSame('application/json', $response->header('Content-Type'));
        $this->assertSame(['error' => 'CSRF verification failed'], $response->decoded());
    }

    public function testAuthenticateWrongCsrfOnPlainPathIsPlainText403(): void
    {
        [$cookie] = $this->loggedInSession();

        $response = $this->auth->authenticate($this->request('POST', '/accounts/logout/', $cookie, str_repeat('0', 64), ''));

        $this->assertSame(403, $response->status());
        $this->assertSame('CSRF verification failed', $response->body());
        $this->assertSame('text/plain; charset=utf-8', $response->header('Content-Type'));
    }

    public function testAuthenticateMissingCsrfOnUnsafeMethodIs403(): void
    {
        [$cookie] = $this->loggedInSession();

        $response = $this->auth->authenticate($this->request('PUT', '/api/notes/x/', $cookie, null));

        $this->assertSame(403, $response->status());
    }

    public function testCheckCsrfNullForSafeMethods(): void
    {
        [, $row] = $this->loggedInSession();

        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            $this->assertNull($this->auth->checkCsrf($this->request($method, '/api/tree/', null), $row), $method);
        }
    }

    public function testCheckCsrfAcceptsFormTokenWhenNoHeader(): void
    {
        [, $row] = $this->loggedInSession();
        $request = new Request('POST', '/accounts/logout/', ['Content-Type' => 'application/x-www-form-urlencoded'], http_build_query(['csrf_token' => $row['csrf_token']]));

        $this->assertNull($this->auth->checkCsrf($request, $row));
    }

    public function testCheckCsrfHeaderTakesPrecedenceOverForm(): void
    {
        [, $row] = $this->loggedInSession();
        $request = new Request('POST', '/accounts/logout/', ['X-CSRF-Token' => str_repeat('0', 64)], http_build_query(['csrf_token' => $row['csrf_token']]));

        $this->assertSame(403, $this->auth->checkCsrf($request, $row)?->status());
    }

    public function testIsSecureReadsHttpsServerVariableCaseInsensitively(): void
    {
        $this->assertTrue($this->auth->isSecure(new Request('GET', '/', [], '', [], [], ['HTTPS' => 'on'])));
        $this->assertTrue($this->auth->isSecure(new Request('GET', '/', [], '', [], [], ['HTTPS' => 'ON'])));
    }

    public function testIsSecureFalseWhenHttpsMissingOrOff(): void
    {
        $this->assertFalse($this->auth->isSecure(new Request('GET', '/')));
        $this->assertFalse($this->auth->isSecure(new Request('GET', '/', [], '', [], [], ['HTTPS' => 'off'])));
    }
}
