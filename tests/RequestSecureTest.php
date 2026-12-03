<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Auth;
use Notebook\Request;
use Notebook\Sessions;
use Notebook\UserRepository;

/** Request::isSecure and Request::clientIp, with and without a trusted proxy. */
final class RequestSecureTest extends DatabaseTestCase
{
    public function testHttpsServerVarIsSecureCaseInsensitively(): void
    {
        $this->assertTrue((new Request('GET', '/', [], '', [], [], ['HTTPS' => 'on']))->isSecure());
        $this->assertTrue((new Request('GET', '/', [], '', [], [], ['HTTPS' => 'ON']))->isSecure());
        $this->assertFalse((new Request('GET', '/', [], '', [], [], ['HTTPS' => 'off']))->isSecure());
        $this->assertFalse((new Request('GET', '/', [], '', [], [], []))->isSecure());
    }

    public function testForwardedProtoIgnoredWithoutTrustedProxy(): void
    {
        $request = new Request('GET', '/', ['X-Forwarded-Proto' => 'https'], '', [], [], []);

        $this->assertFalse($request->isSecure(false));
        $this->assertFalse($request->isSecure());
    }

    public function testForwardedProtoHttpsIsSecureWhenTrusted(): void
    {
        $this->assertTrue((new Request('GET', '/', ['X-Forwarded-Proto' => 'https'], '', [], [], []))->isSecure(true));
        $this->assertTrue((new Request('GET', '/', ['X-Forwarded-Proto' => 'HTTPS'], '', [], [], []))->isSecure(true));
    }

    public function testLastForwardedProtoValueDecidesWhenTrusted(): void
    {
        $this->assertTrue((new Request('GET', '/', ['X-Forwarded-Proto' => 'http, https'], '', [], [], []))->isSecure(true));
        $this->assertFalse((new Request('GET', '/', ['X-Forwarded-Proto' => 'https, http'], '', [], [], []))->isSecure(true));
        $this->assertFalse((new Request('GET', '/', ['X-Forwarded-Proto' => 'http'], '', [], [], []))->isSecure(true));
    }

    public function testHttpsServerVarIsSecureEvenWhenProxyIsNotTrusted(): void
    {
        $request = new Request('GET', '/', ['X-Forwarded-Proto' => 'http'], '', [], [], ['HTTPS' => 'on']);

        $this->assertTrue($request->isSecure(false));
    }

    public function testClientIpIsRemoteAddrWithoutTrustedProxy(): void
    {
        $request = new Request('GET', '/', ['X-Forwarded-For' => '1.2.3.4, 5.6.7.8'], '', [], [], ['REMOTE_ADDR' => '10.0.0.5']);

        $this->assertSame('10.0.0.5', $request->clientIp(false));
        $this->assertSame('10.0.0.5', $request->clientIp());
    }

    public function testClientIpIsLastForwardedForEntryWhenTrusted(): void
    {
        $request = new Request('GET', '/', ['X-Forwarded-For' => '1.2.3.4,  5.6.7.8 '], '', [], [], ['REMOTE_ADDR' => '10.0.0.5']);

        $this->assertSame('5.6.7.8', $request->clientIp(true));
    }

    public function testClientIpAcceptsIpv6(): void
    {
        $request = new Request('GET', '/', ['X-Forwarded-For' => '1.2.3.4, 2001:db8::1'], '', [], [], ['REMOTE_ADDR' => '10.0.0.5']);

        $this->assertSame('2001:db8::1', $request->clientIp(true));
    }

    public function testClientIpFallsBackToRemoteAddrWhenLastEntryIsNotAnIp(): void
    {
        $garbage = new Request('GET', '/', ['X-Forwarded-For' => '1.2.3.4, not-an-ip'], '', [], [], ['REMOTE_ADDR' => '10.0.0.5']);
        $none = new Request('GET', '/', [], '', [], [], ['REMOTE_ADDR' => '10.0.0.5']);

        $this->assertSame('10.0.0.5', $garbage->clientIp(true));
        $this->assertSame('10.0.0.5', $none->clientIp(true));
    }

    public function testAuthAcceptsTrustFlagAndUsesItForIsSecure(): void
    {
        $sessions = new Sessions($this->pdo);
        $users = new UserRepository($this->pdo);
        $request = new Request('GET', '/', ['X-Forwarded-Proto' => 'https'], '', [], [], []);

        $this->assertFalse((new Auth($sessions, $users))->isSecure($request));
        $this->assertTrue((new Auth($sessions, $users, true))->isSecure($request));
    }
}
