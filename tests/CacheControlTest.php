<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Request;
use Notebook\Response;

/** Every response produced by App::handle must say Cache-Control: no-store (session-bound pages and JSON). */
final class CacheControlTest extends ApiTestCase
{
    private function expect(Response $response, int $status, string $what): void
    {
        $this->assertSame($status, $response->status(), "$what status: " . $response->body());
        $this->assertSame('no-store', $response->header('Cache-Control'), "$what must send Cache-Control: no-store");
    }

    public function testApiSuccessResponsesAreNoStore(): void
    {
        $this->expect($this->api('GET', '/api/tree/'), 200, 'GET /api/tree/');
        $this->expect($this->api('POST', '/api/notes/'), 201, 'POST /api/notes/');
        $note = $this->insertNote('Gone');
        $this->expect($this->api('DELETE', "/api/notes/$note/"), 204, 'DELETE /api/notes/{id}/');
    }

    public function testApiErrorResponsesAreNoStore(): void
    {
        $csrf = $this->csrfOf('alice');
        $note = $this->insertNote('Conflict');

        $this->expect($this->rawApi('POST', '/api/notes/', '{not json', 'alice', $csrf), 400, 'malformed JSON');
        $this->expect($this->api('GET', '/api/tree/', null, null), 401, 'anonymous API call');
        $this->expect($this->rawApi('POST', '/api/notes/', '{}', 'alice', null), 403, 'missing CSRF token');
        $this->expect($this->api('GET', '/api/notes/' . $this->uuid4() . '/'), 404, 'unknown note');
        $this->expect($this->api('PUT', '/api/tree/', []), 405, 'PUT on a GET-only route');
        $this->expect($this->api('PUT', "/api/notes/$note/", [
            'title' => 'Changed',
            'body' => '',
            'updated_at' => '1999-01-01T00:00:00.000000+00:00',
        ]), 409, 'stale updated_at');
    }

    public function testOversizedBodyIsNoStore(): void
    {
        $cookie = $this->cookieOf('alice');
        $request = $this->buildRequest(
            'POST',
            '/api/notes/',
            ['Content-Type' => 'application/json', 'Content-Length' => '3000000', 'X-CSRF-Token' => $this->csrfOf('alice')],
            '{}',
            ['session' => $cookie],
        );

        $this->expect($this->app->handle($request), 413, 'oversized body');
    }

    public function testServerErrorIsNoStore(): void
    {
        $this->app->router()->add('GET', '/api/boom/', fn () => throw new \RuntimeException('boom'));

        $this->expect($this->api('GET', '/api/boom/'), 500, 'uncaught exception on API route');
    }

    public function testLoginPageResponsesAreNoStore(): void
    {
        $app = $this->makeApp();
        $page = $app->handle($this->get('/accounts/login/'));
        $this->expect($page, 200, 'GET login page');
        $cookie = $this->cookieFrom($page);

        $this->expect($this->attemptLoginResponse($app, $cookie, 'alice', 'wrong-pass'), 200, 'wrong password');
        $this->expect($this->attemptLoginResponse($app, $cookie, 'alice', self::PASSWORD), 302, 'successful login');

        $csrfMissing = $app->handle($this->postForm('/accounts/login/', ['username' => 'alice', 'password' => 'x'], null));
        $this->expect($csrfMissing, 403, 'login without CSRF');

        $locking = $this->makeApp();
        $lockCookie = null;
        for ($i = 0; $i < 5; $i++) {
            $lockCookie = $this->cookieFrom($this->attemptLoginResponse($locking, $lockCookie, 'carol', 'wrong-pass')) ?? $lockCookie;
        }
        $this->expect($this->attemptLoginResponse($locking, $lockCookie, 'carol', 'wrong-pass'), 429, 'locked-out login');
    }

    public function testLogoutRedirectIsNoStore(): void
    {
        $cookie = $this->cookieOf('alice');

        $this->expect($this->app->handle($this->postForm('/accounts/logout/', [
            'csrf_token' => $this->csrfOf('alice'),
        ], $cookie)), 302, 'logout redirect');
    }

    public function testNotebookPageIsNoStore(): void
    {
        $this->expect($this->app->handle($this->get('/', $this->cookieOf('alice'))), 200, 'GET /');
    }

    public function testPlainTextNotFoundIsNoStore(): void
    {
        $this->expect($this->app->handle($this->get('/no-such-page/')), 404, 'plain-text 404');
    }

    /** Submits the login form, fetching a csrf token for $cookie first when needed. */
    private function attemptLoginResponse(\Notebook\App $app, ?string $cookie, string $user, string $password): Response
    {
        return $this->attemptLogin($app, $cookie, $user, $password);
    }
}
