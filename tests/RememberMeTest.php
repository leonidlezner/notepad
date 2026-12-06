<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\App;
use PHPUnit\Framework\Attributes\DataProvider;
use Notebook\Response;
use Notebook\Sessions;

/**
 * "Keep me logged in": a remembered login sets Max-Age (90 days) on the cookie and lives 30 days idle and
 * 90 days absolute. Without the checkbox the cookie is a browser-session cookie and the 14/30-day limits apply.
 */
final class RememberMeTest extends AppTestCase
{
    private const MAX_AGE = 'Max-Age=7776000';

    private function ageCreatedAt(string $cookie, string $interval): void
    {
        $this->pdo->prepare("UPDATE sessions SET created_at = NOW(6) - INTERVAL $interval WHERE id = ?")
            ->execute([hash('sha256', $cookie)]);
    }

    /** Logs alice in with the remember field set to the given raw value (null = field absent). */
    private function loginWithRememberValue(App $app, ?string $value, array $server = []): Response
    {
        $page = $app->handle($this->buildRequest('GET', '/accounts/login/', [], '', [], $server));
        preg_match('/^([^=]+)=/', (string) $page->header('Set-Cookie'), $m);
        $csrf = $this->csrfFromHtml($page->body());
        $fields = ['username' => 'alice', 'password' => 'secret-pass', 'csrf_token' => $csrf];
        if ($value !== null) {
            $fields['remember'] = $value;
        }
        $body = http_build_query($fields);
        return $app->handle($this->buildRequest(
            'POST',
            '/accounts/login/',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            $body,
            [$m[1] => $this->cookieFrom($page)],
            $server,
        ));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->createUser('alice', 'secret-pass');
    }

    public function testLimitConstants(): void
    {
        $this->assertSame(30, Sessions::REMEMBER_IDLE_DAYS);
        $this->assertSame(90, Sessions::REMEMBER_ABSOLUTE_DAYS);
    }

    public function testLoginPageRendersUncheckedKeepMeLoggedInCheckbox(): void
    {
        $html = $this->makeApp()->handle($this->get('/accounts/login/'))->body();

        $this->assertMatchesRegularExpression('/<input[^>]*type="checkbox"[^>]*>/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*name="remember"[^>]*value="1"[^>]*>/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*id="id_remember"[^>]*>/', $html);
        $this->assertMatchesRegularExpression('/<input(?![^>]*\bchecked\b)[^>]*name="remember"[^>]*>/', $html, 'checkbox must be unchecked by default');
        $this->assertStringContainsString('Keep me logged in', $html);
    }

    public function testRememberedLoginSetsNinetyDayMaxAge(): void
    {
        $response = $this->loginWithRememberValue($this->makeApp(), '1');

        $this->assertSame(302, $response->status());
        $this->assertMatchesRegularExpression(
            '/^session=[0-9a-f]{64}; Path=\/; HttpOnly; SameSite=Lax; ' . self::MAX_AGE . '$/',
            (string) $response->header('Set-Cookie'),
        );
    }

    public function testRememberedLoginIsStoredAsRemembered(): void
    {
        $app = $this->makeApp();
        $cookie = $this->login($app, 'alice', 'secret-pass', true);

        $this->assertSame(1, (int) $this->sessionRow($cookie)['remember']);
    }

    public function testLoginWithoutRememberSetsNoMaxAgeAndIsNotRemembered(): void
    {
        $app = $this->makeApp();
        $response = $this->loginWithRememberValue($app, null);

        $this->assertSame(302, $response->status());
        $this->assertStringNotContainsString('Max-Age', (string) $response->header('Set-Cookie'));
        $this->assertSame(0, (int) $this->sessionRow($this->cookieFrom($response))['remember']);
    }

    #[DataProvider('nonRememberValues')]
    public function testAnyValueOtherThanOneDoesNotRemember(string $value): void
    {
        $response = $this->loginWithRememberValue($this->makeApp(), $value);

        $this->assertSame(302, $response->status());
        $this->assertStringNotContainsString('Max-Age', (string) $response->header('Set-Cookie'));
    }

    /** @return array<string, array{0: string}> */
    public static function nonRememberValues(): array
    {
        return ['zero' => ['0'], 'yes' => ['yes'], 'empty' => ['']];
    }

    public function testRememberedLoginOverHttpsKeepsSecureLastAfterMaxAge(): void
    {
        $response = $this->loginWithRememberValue($this->makeApp(), '1', ['HTTPS' => 'on']);

        $this->assertMatchesRegularExpression(
            '/^__Host-session=[0-9a-f]{64}; Path=\/; HttpOnly; SameSite=Lax; ' . self::MAX_AGE . '; Secure$/',
            (string) $response->header('Set-Cookie'),
        );
    }

    public function testFailedLoginWithRememberSetsNoRememberedSession(): void
    {
        $app = $this->makeApp();
        [, $cookie, $csrf] = $this->loginPage($app, null);
        $response = $app->handle($this->postForm('/accounts/login/', [
            'username' => 'alice',
            'password' => 'wrong-pass',
            'remember' => '1',
            'csrf_token' => $csrf,
        ], $cookie));

        $this->assertStringNotContainsString('Max-Age', (string) $response->header('Set-Cookie'));
        $this->assertSame(0, (int) $this->sessionRow($cookie)['remember']);
        $this->assertNull($this->sessionRow($this->cookieFrom($response) ?? ''), 'no logged-in session row may be created');
    }

    public function testRememberedSessionIdleTwentyDaysIsValid(): void
    {
        $app = $this->makeApp();
        $cookie = $this->login($app, 'alice', 'secret-pass', true);
        $this->expireSession($cookie, '20 DAY');

        $this->assertNotNull((new Sessions($this->pdo))->find($cookie));
        $this->assertSame(200, $app->handle($this->get('/api/tree/', $cookie))->status());
    }

    public function testPlainSessionIdleTwentyDaysIsExpired(): void
    {
        $app = $this->makeApp();
        $cookie = $this->login($app, 'alice', 'secret-pass');
        $this->expireSession($cookie, '20 DAY');

        $this->assertNull((new Sessions($this->pdo))->find($cookie));
        $this->assertSame(401, $app->handle($this->get('/api/tree/', $cookie))->status());
    }

    public function testRememberedSessionIdleThirtyOneDaysIsExpired(): void
    {
        $app = $this->makeApp();
        $cookie = $this->login($app, 'alice', 'secret-pass', true);
        $this->expireSession($cookie, '31 DAY');

        $this->assertNull((new Sessions($this->pdo))->find($cookie));
        $this->assertSame(401, $app->handle($this->get('/api/tree/', $cookie))->status());
    }

    public function testRememberedSessionCreatedEightyNineDaysAgoWithRecentUseIsValid(): void
    {
        $app = $this->makeApp();
        $cookie = $this->login($app, 'alice', 'secret-pass', true);
        $this->ageCreatedAt($cookie, '89 DAY');

        $this->assertSame(200, $app->handle($this->get('/api/tree/', $cookie))->status());
    }

    public function testRememberedSessionCreatedNinetyOneDaysAgoIsExpiredEvenIfRecentlyUsed(): void
    {
        $app = $this->makeApp();
        $cookie = $this->login($app, 'alice', 'secret-pass', true);
        $this->ageCreatedAt($cookie, '91 DAY');

        $this->assertNull((new Sessions($this->pdo))->find($cookie));
        $this->assertSame(401, $app->handle($this->get('/api/tree/', $cookie))->status());
    }

    public function testCreatePurgesRememberedSessionOlderThanNinetyDays(): void
    {
        $app = $this->makeApp();
        $cookie = $this->login($app, 'alice', 'secret-pass', true);
        $this->ageCreatedAt($cookie, '91 DAY');

        (new Sessions($this->pdo))->create(null);

        $this->assertNull($this->sessionRow($cookie));
    }

    public function testCreateKeepsRememberedSessionYoungerThanNinetyDays(): void
    {
        $app = $this->makeApp();
        $cookie = $this->login($app, 'alice', 'secret-pass', true);
        $this->ageCreatedAt($cookie, '89 DAY');

        (new Sessions($this->pdo))->create(null);

        $this->assertNotNull($this->sessionRow($cookie));
    }

    public function testCreateWithRememberFlagStoresRememberedSession(): void
    {
        $userId = (int) $this->createUser('bob', 'secret-pass')['id'];
        [$cookie] = (new Sessions($this->pdo))->create($userId, true);

        $this->assertSame(1, (int) $this->sessionRow($cookie)['remember']);
    }

    public function testAnonymousSessionIsNeverRemembered(): void
    {
        [$cookie] = (new Sessions($this->pdo))->create(null, true);

        $this->assertSame(0, (int) $this->sessionRow($cookie)['remember']);
    }
}
