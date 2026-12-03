<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Sessions;

/** A logged-in session expires 30 days after creation, however recently it was used. Anonymous sessions are unchanged. */
final class SessionAbsoluteLifetimeTest extends AppTestCase
{
    private function ageCreatedAt(string $cookie, string $interval): void
    {
        $this->pdo->prepare("UPDATE sessions SET created_at = NOW(6) - INTERVAL $interval WHERE id = ?")
            ->execute([hash('sha256', $cookie)]);
    }

    public function testAbsoluteLifetimeConstant(): void
    {
        $this->assertSame(30, Sessions::ABSOLUTE_DAYS);
    }

    public function testLoggedInSessionCreatedOver30DaysAgoIsExpiredEvenIfRecentlyUsed(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->login($app, 'alice', 'secret-pass');
        $this->ageCreatedAt($cookie, '31 DAY');
        $this->expireSession($cookie, '0 SECOND');

        $this->assertNull((new Sessions($this->pdo))->find($cookie));
        $this->assertSame(401, $app->handle($this->get('/api/tree/', $cookie))->status());
        $this->assertSame(302, $app->handle($this->get('/', $cookie))->status());
    }

    public function testLoggedInSessionCreated29DaysAgoIsStillValid(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->login($app, 'alice', 'secret-pass');
        $this->ageCreatedAt($cookie, '29 DAY');

        $this->assertSame(200, $app->handle($this->get('/api/tree/', $cookie))->status());
    }

    public function testAnonymousSessionCreatedLongAgoIsUnaffected(): void
    {
        $app = $this->makeApp();
        [, $cookie] = $this->loginPage($app, null);
        $this->ageCreatedAt($cookie, '40 DAY');

        $this->assertNotNull((new Sessions($this->pdo))->find($cookie));
    }

    public function testCreatePurgesLoggedInSessionOlderThan30Days(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->login($app, 'alice', 'secret-pass');
        $this->ageCreatedAt($cookie, '31 DAY');

        (new Sessions($this->pdo))->create(null);

        $this->assertNull($this->sessionRow($cookie), 'session past its absolute lifetime must be deleted by create()');
    }

    public function testCreateKeepsLoggedInSessionYoungerThan30Days(): void
    {
        $app = $this->makeApp();
        $this->createUser('alice', 'secret-pass');
        $cookie = $this->login($app, 'alice', 'secret-pass');
        $this->ageCreatedAt($cookie, '29 DAY');

        (new Sessions($this->pdo))->create(null);

        $this->assertNotNull($this->sessionRow($cookie));
    }
}
