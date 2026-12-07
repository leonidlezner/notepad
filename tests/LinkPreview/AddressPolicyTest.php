<?php

declare(strict_types=1);

namespace Notebook\Tests\LinkPreview;

use Notebook\LinkPreview\AddressPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** AddressPolicy::isPublic(ip) refuses every address a server-side fetch must not reach, and accepts public ones. */
final class AddressPolicyTest extends TestCase
{
    /** @return iterable<string, array{0: string}> */
    public static function nonPublicAddresses(): iterable
    {
        yield 'loopback v4' => ['127.0.0.1'];
        yield 'loopback v4 other' => ['127.200.1.9'];
        yield 'private 10/8' => ['10.0.0.1'];
        yield 'private 172.16/12 low' => ['172.16.0.1'];
        yield 'private 172.16/12 high' => ['172.31.255.255'];
        yield 'private 192.168/16' => ['192.168.1.1'];
        yield 'link-local v4' => ['169.254.169.254'];
        yield 'unspecified v4' => ['0.0.0.0'];
        yield 'CGNAT low' => ['100.64.0.1'];
        yield 'CGNAT high' => ['100.127.255.255'];
        yield 'multicast v4' => ['224.0.0.1'];
        yield 'multicast v4 high' => ['239.255.255.255'];
        yield 'broadcast v4' => ['255.255.255.255'];
        yield 'loopback v6' => ['::1'];
        yield 'unspecified v6' => ['::'];
        yield 'link-local v6' => ['fe80::1'];
        yield 'link-local v6 febf' => ['febf::1'];
        yield 'unique-local v6 fc' => ['fc00::1'];
        yield 'unique-local v6 fd' => ['fd12:3456:789a::1'];
        yield 'multicast v6' => ['ff02::1'];
        yield 'site-local v6' => ['fec0::1'];
        yield 'teredo' => ['2001:0:4136:e378:8000:63bf:3fff:fdd2'];
        yield 'old 6to4 relay' => ['192.88.99.1'];
        yield 'mapped loopback' => ['::ffff:127.0.0.1'];
        yield 'mapped private 10' => ['::ffff:10.0.0.1'];
        yield 'mapped private 192.168' => ['::ffff:192.168.0.1'];
        yield 'mapped link-local' => ['::ffff:169.254.169.254'];
        yield 'mapped CGNAT' => ['::ffff:100.64.0.1'];
    }

    /** @return iterable<string, array{0: string}> */
    public static function publicAddresses(): iterable
    {
        yield 'example v4' => ['93.184.216.34'];
        yield 'dns v4' => ['8.8.8.8'];
        yield 'just below 172.16' => ['172.15.0.1'];
        yield 'just above 172.31' => ['172.32.0.1'];
        yield 'just below CGNAT' => ['100.63.255.255'];
        yield 'just above 100.127' => ['100.128.0.1'];
        yield 'public v6' => ['2606:4700:4700::1111'];
        yield 'public v6 google' => ['2001:4860:4860::8888'];
        yield 'mapped public v4' => ['::ffff:93.184.216.34'];
    }

    #[DataProvider('nonPublicAddresses')]
    public function testNonPublicAddressIsRefused(string $ip): void
    {
        $this->assertFalse(AddressPolicy::isPublic($ip), $ip);
    }

    #[DataProvider('publicAddresses')]
    public function testPublicAddressIsAccepted(string $ip): void
    {
        $this->assertTrue(AddressPolicy::isPublic($ip), $ip);
    }

    public function testStringsThatAreNotAddressesAreRefused(): void
    {
        $this->assertFalse(AddressPolicy::isPublic(''));
        $this->assertFalse(AddressPolicy::isPublic('not-an-ip'));
        $this->assertFalse(AddressPolicy::isPublic('999.1.1.1'));
    }
}
