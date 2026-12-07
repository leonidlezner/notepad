<?php

declare(strict_types=1);

namespace Notebook\LinkPreview;

/** The URLs a link preview may fetch: absolute http(s), no credentials, port 80 or 443 only. */
final class LinkUrl
{
    public const MAX_LENGTH = 2048;

    /** @return array{scheme: string, host: string, port: int}|null */
    public static function parse(string $url): ?array
    {
        if ($url === '' || strlen($url) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if ($port !== 80 && $port !== 443) {
            return null;
        }
        $host = strtolower(trim($parts['host'], '[]'));
        if (!self::plainHost($host)) {
            return null;
        }
        return ['scheme' => $scheme, 'host' => $host, 'port' => $port];
    }

    /** An IP address or ASCII letters, digits and hyphens in dot-separated labels: no percent escapes, no Unicode. */
    private static function plainHost(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        return strlen($host) <= 253 && preg_match("/^(?:$label\\.)*$label\\.?$/", $host) === 1;
    }

    /** Resolves a redirect target against the URL it came from; null when it is not a usable URL. */
    public static function resolve(string $base, string $location): ?string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location) === 1) {
            return $location;
        }
        $parts = parse_url($base);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($location, '//')) {
            return $parts['scheme'] . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $path = $parts['path'] ?? '/';
        $dir = substr($path, 0, (int) strrpos($path, '/') + 1);
        return $origin . $dir . $location;
    }
}
