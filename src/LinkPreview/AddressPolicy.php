<?php

declare(strict_types=1);

namespace Notebook\LinkPreview;

/** Which IP addresses a server-side fetch may reach: public ones only. */
final class AddressPolicy
{
    /** @var list<array{string, int}> */
    private const BLOCKED_V4 = [
        ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16],
        ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.168.0.0', 16], ['198.18.0.0', 15],
        ['192.88.99.0', 24], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
    ];

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $packed = inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        return strlen($packed) === 4 ? self::publicV4($packed) : self::publicV6($packed);
    }

    private static function publicV4(string $packed): bool
    {
        $unpacked = unpack('N', $packed);
        if ($unpacked === false) {
            return false;
        }
        $long = $unpacked[1];
        foreach (self::BLOCKED_V4 as [$base, $bits]) {
            $mask = (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
            if (($long & $mask) === (ip2long($base) & $mask)) {
                return false;
            }
        }
        return true;
    }

    private static function publicV6(string $packed): bool
    {
        $unpacked = unpack('C*', $packed);
        if ($unpacked === false) {
            return false;
        }
        $bytes = array_values($unpacked);
        $zeroPrefix = array_sum(array_slice($bytes, 0, 10)) === 0;
        if ($zeroPrefix && $bytes[10] === 0xFF && $bytes[11] === 0xFF) {
            return self::publicV4(substr($packed, 12));
        }
        if ($zeroPrefix && $bytes[10] === 0 && $bytes[11] === 0) {
            return false;
        }
        $first = $bytes[0];
        if ($first === 0xFF || ($first & 0xFE) === 0xFC || ($first === 0xFE && ($bytes[1] & 0xC0) !== 0)) {
            return false;
        }
        if ($first === 0x20 && $bytes[1] === 0x01 && $bytes[2] === 0x0D && $bytes[3] === 0xB8) {
            return false;
        }
        if ($first === 0x20 && $bytes[1] === 0x01 && $bytes[2] === 0x00 && $bytes[3] === 0x00) {
            return false;
        }
        if ($first === 0x00 && $bytes[1] === 0x64 && $bytes[2] === 0xFF && $bytes[3] === 0x9B) {
            return false;
        }
        if ($first === 0x20 && $bytes[1] === 0x02) {
            return self::publicV4(substr($packed, 2, 4));
        }
        return true;
    }
}
