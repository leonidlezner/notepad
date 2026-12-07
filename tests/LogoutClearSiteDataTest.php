<?php

declare(strict_types=1);

namespace Notebook\Tests;

final class LogoutClearSiteDataTest extends AppTestCase
{
    public function testSuccessfulLogoutSendsClearSiteDataStorage(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->login($app, 'alice', 'secret-pass');

        $response = $app->handle($this->postForm('/accounts/logout/', [
            'csrf_token' => $this->csrfFor($cookie),
        ], $cookie));

        $this->assertSame(302, $response->status());
        $this->assertSame('"cache", "storage"', $response->header('Clear-Site-Data'));
    }

    public function testRejectedLogoutDoesNotSendClearSiteData(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->login($app, 'alice', 'secret-pass');

        $response = $app->handle($this->postForm('/accounts/logout/', [], $cookie));

        $this->assertSame(403, $response->status());
        $this->assertNull($response->header('Clear-Site-Data'));
    }
}
