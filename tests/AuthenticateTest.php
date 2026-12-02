<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\App;
use Notebook\Request;
use Notebook\Response;

final class AuthenticateTest extends AppTestCase
{
    private const PROBE = '/api/_probe/';

    private function probeApp(): App
    {
        $app = $this->makeApp();
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $app->router()->add($method, self::PROBE, function (Request $r) use ($app) {
                $auth = $app->authenticate($r);
                if ($auth instanceof Response) {
                    return $auth;
                }
                return Response::json(['ok' => true, 'user' => $auth['user']['username'], 'session' => $auth['session']['id'] !== null]);
            });
        }
        return $app;
    }

    private function loggedIn(App $app): string
    {
        $this->createUser('alice', 'secret-pass');
        return $this->login($app, 'alice', 'secret-pass');
    }

    public function testNoSessionReturns401JsonWithoutLookingAtCsrf(): void
    {
        $app = $this->probeApp();

        $response = $app->handle($this->jsonRequest('POST', self::PROBE, ['a' => 1], null, null));

        $this->assertSame(401, $response->status());
        $this->assertSame('application/json', $response->header('Content-Type'));
        $this->assertSame(['error' => 'authentication required'], $response->decoded());
    }

    public function testUnknownCookieReturns401(): void
    {
        $app = $this->probeApp();

        $response = $app->handle($this->jsonRequest('POST', self::PROBE, [], str_repeat('e', 64), str_repeat('e', 64)));

        $this->assertSame(401, $response->status());
    }

    public function testWrongTokenWithoutSessionIs401NotCsrfError(): void
    {
        $app = $this->probeApp();

        $response = $app->handle($this->jsonRequest('POST', self::PROBE, [], null, str_repeat('0', 64)));

        $this->assertSame(401, $response->status(), 'auth is checked before CSRF');
    }

    public function testPostWithoutTokenIs403(): void
    {
        $app = $this->probeApp();
        $cookie = $this->loggedIn($app);

        $response = $app->handle($this->jsonRequest('POST', self::PROBE, [], $cookie, null));

        $this->assertSame(403, $response->status());
        $this->assertSame(['error' => 'CSRF verification failed'], $response->decoded());
    }

    public function testPostWithWrongHeaderTokenIs403(): void
    {
        $app = $this->probeApp();
        $cookie = $this->loggedIn($app);

        $response = $app->handle($this->jsonRequest('POST', self::PROBE, [], $cookie, str_repeat('0', 64)));

        $this->assertSame(403, $response->status());
    }

    public function testPostWithCorrectHeaderTokenPasses(): void
    {
        $app = $this->probeApp();
        $cookie = $this->loggedIn($app);

        $response = $app->handle($this->jsonRequest('POST', self::PROBE, [], $cookie, $this->csrfFor($cookie)));

        $this->assertSame(200, $response->status());
        $this->assertSame('alice', $response->decoded()['user']);
    }

    public function testPostWithCorrectFormTokenPasses(): void
    {
        $app = $this->probeApp();
        $cookie = $this->loggedIn($app);

        $response = $app->handle($this->postForm(self::PROBE, ['csrf_token' => $this->csrfFor($cookie)], $cookie));

        $this->assertSame(200, $response->status());
    }

    public function testPostWithWrongFormTokenIs403(): void
    {
        $app = $this->probeApp();
        $cookie = $this->loggedIn($app);

        $response = $app->handle($this->postForm(self::PROBE, ['csrf_token' => str_repeat('0', 64)], $cookie));

        $this->assertSame(403, $response->status());
    }

    public function testPutPatchAndDeleteRequireCsrf(): void
    {
        $app = $this->probeApp();
        $cookie = $this->loggedIn($app);

        foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
            $missing = $app->handle($this->jsonRequest($method, self::PROBE, [], $cookie, null));
            $this->assertSame(403, $missing->status(), "$method without token");

            $valid = $app->handle($this->jsonRequest($method, self::PROBE, [], $cookie, $this->csrfFor($cookie)));
            $this->assertSame(200, $valid->status(), "$method with token");
        }
    }

    public function testGetIsExemptFromCsrf(): void
    {
        $app = $this->probeApp();
        $cookie = $this->loggedIn($app);

        $response = $app->handle($this->get(self::PROBE, $cookie));

        $this->assertSame(200, $response->status());
    }

    public function testExpiredSessionIs401EvenWithToken(): void
    {
        $app = $this->probeApp();
        $cookie = $this->loggedIn($app);
        $token = $this->csrfFor($cookie);
        $this->expireSession($cookie, '15 DAY');

        $response = $app->handle($this->jsonRequest('POST', self::PROBE, [], $cookie, $token));

        $this->assertSame(401, $response->status());
        $this->assertSame(['error' => 'authentication required'], $response->decoded());
    }
}
