<?php

declare(strict_types=1);

namespace Notebook\LinkPreview;

use Throwable;

/**
 * Fetches one HTML page for a link preview (ADR 0015). Every hop (the URL and each redirect) is checked: http(s) only,
 * port 80 or 443, and every address of the host must be public. The transport makes ONE request and never follows redirects.
 */
final class PageFetcher
{
    public const TIMEOUT = 6.0;
    public const MAX_BYTES = 512 * 1024;
    public const MAX_IMAGE_BYTES = 2 * 1024 * 1024;
    private const MAX_REDIRECTS = 3;
    private const PAGE_TYPES = ['text/html', 'application/xhtml+xml'];
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /**
     * @param callable(string): list<string> $resolver
     * @param callable(string, array<string, mixed>): ?array{status: int, headers: array<string, string>, body: string} $transport
     */
    public function __construct(private $resolver, private $transport)
    {
    }

    public static function live(): self
    {
        return new self(self::resolveHost(...), new CurlTransport());
    }

    /**
     * An HTML page. $deadline is a microtime(true) value shared with other fetches of the same request.
     *
     * @return array{url: string, html: string}|null
     */
    public function fetch(string $url, ?float $deadline = null): ?array
    {
        $result = $this->get($url, $deadline, self::PAGE_TYPES, self::MAX_BYTES);
        return $result === null ? null : ['url' => $result['url'], 'html' => substr($result['body'], 0, self::MAX_BYTES)];
    }

    /** The raw bytes of a JPEG, PNG, GIF or WebP picture (larger than 2 MB counts as a failure). */
    public function fetchImage(string $url, ?float $deadline = null): ?string
    {
        $result = $this->get($url, $deadline, self::IMAGE_TYPES, self::MAX_IMAGE_BYTES);
        return $result === null || strlen($result['body']) > self::MAX_IMAGE_BYTES ? null : $result['body'];
    }

    /**
     * @param list<string> $types
     * @return array{url: string, body: string}|null
     */
    private function get(string $url, ?float $deadline, array $types, int $maxBytes): ?array
    {
        $fresh = $deadline === null;
        $deadline ??= microtime(true) + self::TIMEOUT;
        try {
            for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
                $parts = LinkUrl::parse($url);
                $address = $parts === null ? null : $this->publicAddress($parts['host']);
                if ($address === null) {
                    return null;
                }
                $timeout = $fresh && $hop === 0 ? self::TIMEOUT : $deadline - microtime(true);
                if ($timeout <= 0.05) {
                    return null;
                }
                $response = ($this->transport)($url, [
                    'timeout' => $timeout,
                    'maxBytes' => $maxBytes,
                    'headers' => ['Accept' => implode(',', $types), 'User-Agent' => 'NotebookLinkPreview/1.0'],
                    'address' => $address,
                ]);
                if ($response === null) {
                    return null;
                }
                $status = $response['status'];
                if ($status >= 300 && $status < 400) {
                    $location = $response['headers']['location'] ?? '';
                    $next = $location === '' ? null : LinkUrl::resolve($url, $location);
                    if ($next === null) {
                        return null;
                    }
                    $url = $next;
                    continue;
                }
                $type = strtolower(trim(explode(';', $response['headers']['content-type'] ?? '')[0]));
                return $status >= 200 && $status < 300 && in_array($type, $types, true) ? ['url' => $url, 'body' => $response['body']] : null;
            }
        } catch (Throwable) {
            return null;
        }
        return null;
    }

    /** The address to connect to (all addresses of the host must be public), or null. */
    private function publicAddress(string $host): ?string
    {
        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->resolver)($host);
        if ($addresses === []) {
            return null;
        }
        foreach ($addresses as $address) {
            if (!AddressPolicy::isPublic($address)) {
                return null;
            }
        }
        return $addresses[0];
    }

    /** @return list<string> */
    private static function resolveHost(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        $addresses = [];
        foreach (is_array($records) ? $records : [] as $record) {
            $addresses[] = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
        }
        return array_values(array_filter($addresses, static fn (string $a): bool => $a !== ''));
    }
}
