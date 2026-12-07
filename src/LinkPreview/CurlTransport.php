<?php

declare(strict_types=1);

namespace Notebook\LinkPreview;

/** One HTTP GET with curl: no redirects, no cookies, a size limit, and the connection pinned to the checked address. */
final class CurlTransport
{
    /**
     * @param array<string, mixed> $options timeout, maxBytes, headers, address
     * @return array{status: int, headers: array<string, string>, body: string}|null
     */
    public function __invoke(string $url, array $options): ?array
    {
        $parts = LinkUrl::parse($url);
        $curl = curl_init($url);
        if ($parts === null || $curl === false) {
            return null;
        }
        $maxBytes = (int) $options['maxBytes'];
        $body = '';
        $headers = [];
        $address = (string) ($options['address'] ?? '');
        $sendHeaders = [];
        foreach ((array) ($options['headers'] ?? []) as $name => $value) {
            $sendHeaders[] = "$name: $value";
        }
        curl_setopt_array($curl, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT_MS => (int) ((float) $options['timeout'] * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) ((float) $options['timeout'] * 1000),
            CURLOPT_HTTPHEADER => $sendHeaders,
            CURLOPT_ENCODING => '',
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
                $pair = explode(':', $line, 2);
                if (count($pair) === 2) {
                    $headers[strtolower(trim($pair[0]))] = trim($pair[1]);
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, $maxBytes): int {
                $body .= $chunk;
                return strlen($body) > $maxBytes ? 0 : strlen($chunk);
            },
        ]);
        curl_setopt_array($curl, [CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*']);
        if ($address !== '') {
            $ip = str_contains($address, ':') ? "[$address]" : $address;
            // Connect to the checked address whatever name curl derives from the URL; the Host header and TLS still use the URL's name.
            curl_setopt($curl, CURLOPT_CONNECT_TO, ["::$ip:"]);
            curl_setopt($curl, CURLOPT_PREREQFUNCTION, static fn ($handle, string $primaryIp): int => inet_pton($primaryIp) === inet_pton($address) && AddressPolicy::isPublic($primaryIp) ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT);
        }
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $tooBig = strlen($body) > $maxBytes;
        curl_close($curl);
        if ($ok === false && !$tooBig) {
            return null;
        }
        return ['status' => $status, 'headers' => $headers, 'body' => substr($body, 0, $maxBytes)];
    }
}
